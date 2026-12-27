import '../../core/api_client.dart';
import '../../core/session.dart';
import '../appointments/appointment_repository.dart';

/// Whether this person may look at the wards. The server has the same rule.
bool seesWards(Session s) => s.has('admissions') && const ['admissions.manage', 'encounters.manage', 'nursing.manage', 'facilities.manage'].any(s.can);

const wardTypes = <(String, String)>[('general', 'General'), ('maternity', 'Maternity'), ('paediatric', 'Children'), ('surgical', 'Surgical'), ('icu', 'Intensive care'), ('isolation', 'Isolation'), ('other', 'Other')];

/// How someone came to be admitted. Emergency patients are admitted from the emergency department, so that is not a choice here.
const admissionSources = <(String, String)>[('direct', 'Came straight here'), ('appointment', 'From an appointment'), ('referral', 'Sent by another hospital')];

const dischargeTypes = <(String, String)>[('discharged', 'Went home'), ('referred', 'Sent to another hospital'), ('lama', 'Left against medical advice'), ('absconded', 'Left without telling anyone'), ('deceased', 'Died')];

String sourceText(String s) => s == 'emergency' ? 'From the emergency department' : _word(admissionSources, s);
String dischargeText(String s) => _word(dischargeTypes, s);
String _word(List<(String, String)> list, String key) => list.where((t) => t.$1 == key).map((t) => t.$2).firstOrNull ?? key;

int _int(Object? v) => v is num ? v.toInt() : int.tryParse('$v') ?? 0;
String _text(Object? v) => v == null ? '' : '$v';
DateTime? _time(Object? v) => v == null ? null : DateTime.tryParse('$v')?.toLocal();
DateTime _day(DateTime t) => DateTime.utc(t.year, t.month, t.day);

/// The names of the facilities, for someone who works at more than one.
Future<Map<String, String>> facilityNames(ApiClient api) async => {for (final f in await AppointmentRepository(api).facilities()) f.id: f.name};

/// Puts "B2" before "B10", the way the beds stand in the ward.
int byLabel(String a, String b) {
  final piece = RegExp(r'\d+|\D+');
  final x = [for (final m in piece.allMatches(a)) m[0]!], y = [for (final m in piece.allMatches(b)) m[0]!];
  for (var i = 0; i < x.length && i < y.length; i++) {
    final n = int.tryParse(x[i]), k = int.tryParse(y[i]);
    final c = n != null && k != null ? n.compareTo(k) : x[i].toLowerCase().compareTo(y[i].toLowerCase());
    if (c != 0) return c;
  }
  return x.length - y.length;
}

/// An age in the unit staff use for it: days for a newborn, months for a baby, then years.
String? ageText(String born, DateTime now) {
  final d = DateTime.tryParse(born);
  if (d == null || d.isAfter(now)) return null;
  final months = (now.year - d.year) * 12 + now.month - d.month - (now.day < d.day ? 1 : 0);
  String say(int n, String unit) => '$n $unit${n == 1 ? '' : 's'}';
  return months >= 24 ? say(months ~/ 12, 'year') : months >= 1 ? say(months, 'month') : say(_day(now).difference(_day(d)).inDays, 'day');
}

class Ward {
  Ward({required this.id, required this.facilityId, required this.name, required this.type, required this.isActive, this.rateMinor = 0, this.counts = const {}, this.beds = const []});

  factory Ward.fromJson(Map<String, dynamic> j, {Map<String, int> counts = const {}}) {
    final beds = [for (final b in (j['beds'] as List? ?? const [])) Bed.fromJson(Map<String, dynamic>.from(b as Map))]..sort((a, b) => byLabel(a.label, b.label));
    return Ward(id: _text(j['id']), facilityId: _text(j['facility_id']), name: _text(j['name']), type: _text(j['type']), isActive: j['is_active'] != false, rateMinor: _int(j['daily_rate_minor']), beds: beds, counts: beds.isEmpty ? counts : {for (final s in {for (final b in beds) b.status}) s: beds.where((b) => b.status == s).length});
  }

  final String id, facilityId, name, type;
  final bool isActive;

  /// What a day in this ward costs; 0 when no price is set.
  final int rateMinor;

  /// How many beds are in each state.
  final Map<String, int> counts;
  final List<Bed> beds;

  int get occupied => counts['occupied'] ?? 0;
  int get free => counts['available'] ?? 0;
  int get total => counts.values.fold(0, (a, b) => a + b);
  int get other => total - occupied - free;
}

class Bed {
  Bed({required this.id, required this.label, required this.status, this.wardId = '', this.note = '', this.since, this.stay});

  factory Bed.fromJson(Map<String, dynamic> j) =>
      Bed(id: _text(j['id']), wardId: _text(j['ward_id']), label: _text(j['label']), status: _text(j['status']), note: _text(j['status_note']), since: _time(j['updated_at']), stay: j['admission'] is Map ? Stay.fromJson(Map<String, dynamic>.from(j['admission'] as Map)) : null);

  final String id, wardId, label, status, note;

  /// When it came into this state.
  final DateTime? since;
  final Stay? stay;
}

typedef BedMove = ({String ward, String bed, DateTime? from, DateTime? to});

/// One patient's time in the hospital, from the bed they were given to the day they left.
class Stay {
  Stay({required this.id, required this.number, required this.status, required this.facilityId, required this.wardId, required this.wardName, required this.bedLabel, required this.source, this.patientId = '', this.patientName, this.mrn = '', this.born = '', this.sex = '', this.doctor = '', this.reason = '', this.summary = '', this.dischargeType = '', this.admittedAt, this.dischargedAt, this.admittedBy = '', this.dischargedBy = '', this.beds = const []});

  factory Stay.fromJson(Map<String, dynamic> j) {
    final p = j['patient'] is Map ? j['patient'] as Map : const {};
    // Someone is given a bed, and later leaves it. Each pair is one line: where, from when, until when.
    final beds = <BedMove>[];
    for (final e in (j['bed_history'] as List? ?? const []).cast<Map>()) {
      final ward = _text(e['ward_name']), bed = _text(e['bed_label']), at = _time(e['occurred_at']);
      if (e['event'] == 'assigned') {
        beds.add((ward: ward, bed: bed, from: at, to: null));
      } else if (beds.isNotEmpty) {
        final last = beds.removeLast();
        beds.add((ward: last.ward, bed: last.bed, from: last.from, to: at));
      }
    }
    return Stay(
      id: _text(j['id']), number: _text(j['number']), status: _text(j['status']), facilityId: _text(j['facility_id']), wardId: _text(j['ward_id']), wardName: _text(j['ward_name']), bedLabel: _text(j['bed_label']), source: _text(j['source']),
      patientId: _text(p['id'] ?? j['patient_id']), patientName: p['name'] as String?, mrn: _text(p['mrn']), born: _text(p['date_of_birth']), sex: _text(p['sex']),
      doctor: _text(j['attending_name']), reason: _text(j['reason']), summary: _text(j['discharge_summary']), dischargeType: _text(j['discharge_type']), admittedAt: _time(j['admitted_at']), dischargedAt: _time(j['discharged_at']),
      admittedBy: _text(j['admitted_by_name']), dischargedBy: _text(j['discharged_by_name']), beds: beds,
    );
  }

  final String id, number, status, facilityId, wardId, wardName, bedLabel, source, patientId, mrn, born, sex, doctor, reason, summary, dischargeType, admittedBy, dischargedBy;

  /// Null for someone who may not look at patients.
  final String? patientName;
  final DateTime? admittedAt, dischargedAt;
  final List<BedMove> beds;

  bool get open => status == 'admitted';
  String get place => '$wardName, bed $bedLabel';

  /// The first day in hospital is day 1.
  int? day(DateTime now) => admittedAt == null ? null : _day(dischargedAt ?? now).difference(_day(admittedAt!)).inDays + 1;

  /// Number, age and sex: what a name is checked against at the bedside.
  String who(DateTime now) => [mrn, ageText(born, now) ?? '', sex].where((w) => w.isNotEmpty).join(' · ');
}

typedef Doctor = ({String id, String name, bool isYou});
typedef BedCharges = ({int days, int total, int unbilledDays, int unbilled, int unpriced});

class WardRepository {
  WardRepository(this.api);

  final ApiClient api;

  static List<Map<String, dynamic>> _rows(Map<String, dynamic> r) => [for (final x in (r['data'] as List? ?? const [])) Map<String, dynamic>.from(x as Map)];
  static Map<String, dynamic> _one(Map<String, dynamic> r) => Map<String, dynamic>.from(r['data'] as Map);

  /// Every ward with how many of its beds are taken, by name.
  Future<List<Ward>> wards() async {
    final answers = await Future.wait([api.get('wards'), api.get('admissions/occupancy')]);
    final by = answers[1]['data'] is Map ? answers[1]['data'] as Map : const {};       // no beds at all comes as an empty list
    return [for (final w in _rows(answers[0])) Ward.fromJson(w, counts: {if (by[w['id']] is Map) for (final e in (by[w['id']] as Map).entries) '${e.key}': _int(e.value)})]..sort((a, b) => byLabel(a.name, b.name));
  }

  /// One ward with every bed and who is in it.
  Future<Ward> ward(String id) async => Ward.fromJson(_one(await api.get('wards/$id')));

  /// The open wards that have a free bed, each with those beds.
  Future<List<Ward>> freeBeds({String? facilityId}) async {
    final answers = await Future.wait([api.get('wards'), api.get('beds', query: {'status': 'available', if (facilityId != null) 'facility_id': facilityId})]);
    final beds = _rows(answers[1]);
    return [
      for (final w in _rows(answers[0]))
        if (w['is_active'] != false && beds.any((b) => b['ward_id'] == w['id'])) Ward.fromJson({...w, 'beds': [for (final b in beds) if (b['ward_id'] == w['id']) b]}),
    ]..sort((a, b) => byLabel(a.name, b.name));
  }

  Future<void> setBed(String id, String status, {String? note}) async => api.post('beds/$id/status', body: {'status': status, if (note != null) 'note': note});

  Future<Stay> stay(String id) async => Stay.fromJson(_one(await api.get('admissions/$id')));

  /// A patient's stays, newest first; [now] only the one that is still going on.
  Future<List<Stay>> staysOf(String patientId, {bool now = false}) async => [for (final a in _rows(await api.get('admissions', query: {'patient_id': patientId, if (now) 'status': 'admitted'}))) Stay.fromJson(a)];

  Future<List<Doctor>> doctors(String facilityId) async => [for (final d in _rows(await api.get('admissions/attending', query: {'facility_id': facilityId}))) (id: _text(d['membership_id']), name: _text(d['name']), isYou: d['is_you'] == true)];

  Future<String> admit({required String patientId, required String bedId, required String source, required String reason, String? doctorId, String? encounterId}) async =>
      _text(_one(await api.post('admissions', body: {'patient_id': patientId, 'bed_id': bedId, 'source': source, 'reason': reason, if (doctorId != null) 'attending_membership_id': doctorId, if (encounterId != null) 'encounter_id': encounterId}))['id']);

  Future<void> move(String stayId, String bedId) async => api.post('admissions/$stayId/transfer', body: {'bed_id': bedId});

  Future<void> discharge(String stayId, String type, {String summary = '', DateTime? diedAt, String cause = ''}) async => api.post('admissions/$stayId/discharge', body: {
        'type': type,
        if (summary.trim().isNotEmpty) 'summary': summary.trim(),
        if (diedAt != null) 'died_at': diedAt.toUtc().toIso8601String(),
        if (diedAt != null && cause.trim().isNotEmpty) 'cause_of_death': cause.trim(),
      });

  Future<BedCharges> charges(String stayId) async {
    final d = _one(await api.get('admissions/$stayId/bed-days'));
    return (days: _int(d['days']), total: _int(d['total_minor']), unbilledDays: _int(d['unbilled_days']), unbilled: _int(d['unbilled_minor']), unpriced: _int(d['unpriced_days']));
  }

  // ---------------------------------------------------------------- setting up

  Future<String> addWard({required String facilityId, required String name, required String type, int? rateMinor}) async => _text(_one(await api.post('wards', body: {'facility_id': facilityId, 'name': name, 'type': type, if (rateMinor != null) 'daily_rate_minor': rateMinor}))['id']);
  Future<void> changeWard(String id, Map<String, Object?> to) async => api.patch('wards/$id', body: to);
  Future<void> addBeds(String wardId, List<String> labels) async => api.post('wards/$wardId/beds', body: {'labels': labels});
}

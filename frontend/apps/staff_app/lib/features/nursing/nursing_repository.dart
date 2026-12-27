import '../../core/api_client.dart';
import '../../core/session.dart';
import '../vitals/vitals_screen.dart' show stamp;
import '../wards/ward_repository.dart' show ageText, byLabel;

/// Who may look at what on a ward. The server has the same rules.
bool seesMedicines(Session s) => s.can('clinical-notes.view') && s.can('prescriptions.view');
bool seesRounds(Session s) => s.can('encounters.manage');
bool recordsNursing(Session s) => s.can('nursing.manage');

const medicineRoutes = {
  'oral': 'by mouth', 'iv': 'into a vein (IV)', 'im': 'into a muscle (IM)', 'sc': 'under the skin (SC)', 'topical': 'on the skin', 'inhaled': 'breathed in', 'rectal': 'into the rectum',
  'sublingual': 'under the tongue', 'ophthalmic': 'into the eye', 'otic': 'into the ear', 'nasal': 'into the nose', 'other': 'see the instructions',
};
String routeText(String r) => medicineRoutes[r] ?? r;

/// What can have happened to a dose. Everything except "given" needs a reason.
const doseStates = <(String, String)>[('given', 'Given'), ('refused', 'Refused'), ('held', 'Held back'), ('missed', 'Missed')];
String doseState(String s) => doseStates.where((d) => d.$1 == s).map((d) => d.$2).firstOrNull ?? s;

const shifts = <(String, String)>[('morning', 'Morning'), ('afternoon', 'Afternoon'), ('night', 'Night'), ('other', 'Other')];
String shiftText(String s) => s == 'other' ? 'Handover' : '${shifts.where((x) => x.$1 == s).map((x) => x.$2).firstOrNull ?? s} shift';

int _int(Object? v) => v is num ? v.toInt() : int.tryParse('$v') ?? 0;
String _text(Object? v) => v == null ? '' : '$v';
DateTime? _time(Object? v) => v == null ? null : DateTime.tryParse('$v')?.toLocal();
Map<String, dynamic> _map(Object? v) => v is Map ? Map<String, dynamic>.from(v) : const {};
List<Map<String, dynamic>> _list(Object? v) => [for (final x in (v as List? ?? const [])) Map<String, dynamic>.from(x as Map)];

/// "today 08:55", "yesterday 22:10", then the full date: on a ward the day matters as much as the hour.
String dayAndTime(DateTime t, DateTime now) {
  final days = DateTime.utc(now.year, now.month, now.day).difference(DateTime.utc(t.year, t.month, t.day)).inDays, clock = stamp(t).substring(11);
  return days == 0 ? 'today $clock' : days == 1 ? 'yesterday $clock' : stamp(t);
}

/// How long ago, as a nurse would say it.
String ago(DateTime t, DateTime now) {
  final m = now.difference(t).inMinutes;
  if (m < 1) return 'just now';
  if (m < 60) return '$m min ago';
  if (m < 48 * 60) return m % 60 == 0 ? '${m ~/ 60} h ago' : '${m ~/ 60} h ${m % 60} min ago';
  return '${m ~/ (24 * 60)} days ago';
}

/// Whose bed it is. The name alone is not enough to be sure who somebody is, so number, age and sex always go with it.
class OnWard {
  OnWard({required this.stayId, required this.bed, required this.name, this.patientId = '', this.mrn = '', this.born = '', this.sex = ''});

  factory OnWard.fromJson(Map<String, dynamic> j) {
    final p = _map(j['patient']);
    return OnWard(stayId: _text(j['admission_id']), bed: _text(j['bed']), patientId: _text(p['id']), name: _text(p['name']).isEmpty ? 'Patient' : _text(p['name']), mrn: _text(p['mrn']), born: _text(p['date_of_birth']), sex: _text(p['sex']));
  }

  final String stayId, bed, patientId, name, mrn, born, sex;

  String who(DateTime now) => [mrn, ageText(born, now) ?? '', sex].where((w) => w.isNotEmpty).join(' · ');
  String get at => bed.isEmpty ? name : '$bed, $name';
}

int byBed(OnWard a, OnWard b) => byLabel(a.bed, b.bed);

// ---------------------------------------------------------------- medicines

/// One entry on the chart: what happened, when, who did it. Nothing on the chart is ever changed; a wrong entry is replaced by another one.
class Dose {
  Dose({required this.status, this.id = '', this.itemId = '', this.name = '', this.amount = '', this.at, this.recordedAt, this.by = '', this.witness = '', this.reason = '', this.replaced = false, this.isCorrection = false});

  factory Dose.fromJson(Map<String, dynamic> j) => Dose(
        id: _text(j['id']), itemId: _text(j['item_id']), name: _text(j['name']), status: _text(j['status']), amount: _text(j['dose_given']), at: _time(j['administered_at']), recordedAt: _time(j['recorded_at']), by: _text(j['by']), witness: _text(j['witness']),
        reason: _text(j['reason']), replaced: j['superseded'] == true, isCorrection: j['corrects_id'] != null,
      );

  final String id, itemId, name, status, amount, by, witness, reason;
  final DateTime? at, recordedAt;
  final bool replaced, isCorrection;

  bool get given => status == 'given';
}

/// A medicine as it was ordered, and what was last recorded about it. How often it is given is the prescriber's own words, so the app never works out
/// when a dose is due.
class OrderedMedicine {
  OrderedMedicine({required this.id, required this.name, required this.dose, required this.route, required this.frequency, this.product = '', this.instructions = '', this.days, this.orderedAt, this.orderedBy = '', this.stopped = false, this.stoppedBecause = '', this.stoppedAt, this.stoppedBy = '', this.status = '', this.controlled = false, this.entries = 0, this.last, this.lastGiven});

  factory OrderedMedicine.fromJson(Map<String, dynamic> j) => OrderedMedicine(
        id: _text(j['id']), name: _text(j['name']), product: _text(j['product']), dose: _text(j['dose']), route: _text(j['route']), frequency: _text(j['frequency']), instructions: _text(j['instructions']), days: j['duration_days'] == null ? null : _int(j['duration_days']),
        orderedAt: _time(j['prescribed_at']), orderedBy: _text(j['prescribed_by']), stopped: j['state'] == 'stopped', stoppedBecause: _text(j['stopped_because']), stoppedAt: _time(j['stopped_at']), stoppedBy: _text(j['stopped_by']), status: _text(j['prescription_status']), controlled: j['is_controlled'] == true, entries: _int(j['entries_count']),
        last: j['last'] is Map ? Dose.fromJson(_map(j['last'])) : null, lastGiven: j['last_given'] is Map ? Dose.fromJson(_map(j['last_given'])) : null,
      );

  final String id, name, product, dose, route, frequency, instructions, orderedBy, stoppedBecause, stoppedBy, status;

  /// When a doctor ended this one medicine. A prescription that was cancelled or refused as a whole has no such time.
  final DateTime? stoppedAt;
  final int? days;
  final int entries;
  final DateTime? orderedAt;
  final bool stopped, controlled;
  final Dose? last, lastGiven;

  /// Dose, way and how often, as written.
  String get order => [dose, if (route.isNotEmpty) routeText(route), frequency].where((w) => w.isNotEmpty).join(' · ');

  /// Nobody in the pharmacy has looked at the prescription yet.
  bool get unchecked => status == 'issued';
}

typedef AllergyLine = ({String allergen, String severity});

class PatientMedicines {
  PatientMedicines({required this.who, required this.allergies, required this.medicines});

  factory PatientMedicines.fromJson(Map<String, dynamic> j) => PatientMedicines(
        who: OnWard.fromJson(j),
        allergies: j['allergies'] == null ? null : [for (final a in _list(j['allergies'])) (allergen: _text(a['allergen']), severity: _text(a['severity']).replaceAll('_', ' '))],
        medicines: [for (final m in _list(j['medicines'])) OrderedMedicine.fromJson(m)],
      );

  final OnWard who;

  /// Null for someone who may not read them, which must not look like "none".
  final List<AllergyLine>? allergies;
  final List<OrderedMedicine> medicines;

  List<OrderedMedicine> get current => [for (final m in medicines) if (!m.stopped) m];
}

class MedicineChart extends PatientMedicines {
  MedicineChart({required super.who, required super.allergies, required super.medicines, required this.open, required this.facilityId, required this.wardName, required this.entries, required this.before});

  factory MedicineChart.fromJson(Map<String, dynamic> j) {
    final base = PatientMedicines.fromJson(j);
    return MedicineChart(who: base.who, allergies: base.allergies, medicines: base.medicines, open: j['status'] == 'admitted', facilityId: _text(j['facility_id']), wardName: _text(j['ward_name']), entries: [for (final e in _list(j['entries'])) Dose.fromJson(e)], before: [for (final m in _list(j['before'])) OrderedMedicine.fromJson(m)]);
  }

  /// The stay goes on.
  final bool open;
  final String facilityId, wardName;

  /// Everything that was recorded, newest first.
  final List<Dose> entries;

  /// What the patient was still taking, as far as this hospital knows, when they were admitted.
  final List<OrderedMedicine> before;
}

typedef Colleague = ({String id, String name});

// ---------------------------------------------------------------- rounds

class RoundEntry {
  RoundEntry({required this.who, this.at, this.by = '', this.note = '', this.plan = '', this.again = false});

  factory RoundEntry.fromJson(Map<String, dynamic> j) => RoundEntry(who: OnWard.fromJson(j), at: _time(j['seen_at']), by: _text(j['seen_by_name']), note: _text(j['note']), plan: _text(j['plan']), again: j['needs_review'] == true);

  final OnWard who;
  final DateTime? at;
  final String by, note, plan;

  /// Asked to be looked at again soon.
  final bool again;
}

typedef ToSee = ({OnWard who, RoundEntry? last});

class Round {
  Round({required this.id, required this.open, this.wardName = '', this.startedAt, this.endedAt, this.by = '', this.endedBy = '', this.onWard = 0, this.seen = 0, this.summary = '', this.entries = const [], this.waiting = const []});

  factory Round.fromJson(Map<String, dynamic> j) {
    final entries = [for (final e in _list(j['entries'])) RoundEntry.fromJson(e)];
    final waiting = <ToSee>[for (final w in _list(j['not_seen'])) (who: OnWard.fromJson(w), last: w['last_entry'] is Map ? RoundEntry.fromJson({..._map(w['last_entry']), 'admission_id': w['admission_id'], 'patient': w['patient'], 'bed': w['bed']}) : null)]..sort((a, b) => byBed(a.who, b.who));
    return Round(
      id: _text(j['id']), open: j['status'] == 'open', wardName: _text(j['ward_name']), startedAt: _time(j['started_at']), endedAt: _time(j['ended_at']), by: _text(j['started_by_name']), endedBy: _text(j['ended_by_name']),
      onWard: j['patients_on_ward'] == null ? entries.length + waiting.length : _int(j['patients_on_ward']), seen: j['patients_seen'] == null ? entries.length : _int(j['patients_seen']), summary: _text(j['summary_text']), entries: entries, waiting: waiting,
    );
  }

  final String id, wardName, by, endedBy, summary;
  final bool open;
  final DateTime? startedAt, endedAt;
  final int onWard, seen;
  final List<RoundEntry> entries;
  final List<ToSee> waiting;
}

// ---------------------------------------------------------------- handovers

/// What is said about one patient: what is happening, what came before, what it means, and what to do next.
class HandoverItem {
  HandoverItem({required this.who, required this.risk, this.situation = '', this.background = '', this.assessment = '', this.recommendation = '', this.at});

  factory HandoverItem.fromJson(Map<String, dynamic> j, {OnWard? who}) => HandoverItem(who: who ?? OnWard.fromJson(j), risk: _text(j['risk']), situation: _text(j['situation']), background: _text(j['background']), assessment: _text(j['assessment']), recommendation: _text(j['recommendation']), at: _time(j['handed_over_at']));

  final OnWard who;
  final String risk, situation, background, assessment, recommendation;
  final DateTime? at;

  int get rank => const ['high', 'watch'].indexOf(risk) + (risk == 'high' || risk == 'watch' ? 0 : 3);
}

class Handover {
  Handover({required this.id, required this.shift, this.wardName = '', this.at, this.by = '', this.receivedAt, this.receivedBy = '', this.isYours = false, this.onWard = 0, this.covered = 0, this.highRisk = 0, this.summary = '', this.items = const [], this.leftOut = const []});

  factory Handover.fromJson(Map<String, dynamic> j) {
    final items = [for (final i in _list(j['items'])) HandoverItem.fromJson(i)]..sort((a, b) => a.rank != b.rank ? a.rank - b.rank : byBed(a.who, b.who));
    return Handover(
      id: _text(j['id']), shift: _text(j['shift']), wardName: _text(j['ward_name']), at: _time(j['handed_over_at']), by: _text(j['handed_over_by_name']), receivedAt: _time(j['acknowledged_at']), receivedBy: _text(j['acknowledged_by_name']), isYours: j['is_yours'] == true,
      onWard: _int(j['patients_on_ward']), covered: j['patients_covered'] == null ? items.length : _int(j['patients_covered']), highRisk: j['high_risk'] == null ? items.where((i) => i.risk == 'high').length : _int(j['high_risk']), summary: _text(j['summary']), items: items,
      leftOut: [for (final p in _list(j['patients_without_item'])) OnWard.fromJson({'admission_id': p['admission_id'], 'bed': p['bed'], 'patient': p})]..sort(byBed),
    );
  }

  final String id, shift, wardName, by, receivedBy, summary;
  final DateTime? at, receivedAt;
  final bool isYours;
  final int onWard, covered, highRisk;

  /// Those at high risk first, then by bed.
  final List<HandoverItem> items;

  /// On the ward then, with nothing said about them.
  final List<OnWard> leftOut;

  bool get waiting => receivedAt == null;
}

typedef HandoverPatient = ({OnWard who, HandoverItem? last});
typedef HandoverDraft = ({String wardName, String? lastId, List<HandoverPatient> patients});

class NursingRepository {
  NursingRepository(this.api);

  final ApiClient api;

  static Map<String, dynamic> _one(Map<String, dynamic> r) => _map(r['data']);

  /// Everybody on the ward with their medicines, bed by bed.
  Future<List<PatientMedicines>> wardMedicines(String wardId) async => [for (final p in _list((await api.get('wards/$wardId/medicines'))['data'])) PatientMedicines.fromJson(p)]..sort((a, b) => byBed(a.who, b.who));

  Future<MedicineChart> chart(String stayId) async => MedicineChart.fromJson(_one(await api.get('admissions/$stayId/medicines')));

  Future<List<Colleague>> witnesses(String facilityId) async => [for (final w in _list((await api.get('medication-administrations/witnesses', query: {'facility_id': facilityId}))['data'])) (id: _text(w['membership_id']), name: _text(w['name']))];

  static Map<String, dynamic> _entry(String status, String dose, String reason, DateTime? at, String? witnessId, String? password) => {
        'status': status,
        if (status == 'given') 'dose_given': dose.trim(),
        if (reason.trim().isNotEmpty) 'reason': reason.trim(),
        if (at != null) 'administered_at': at.toUtc().toIso8601String(),
        if (witnessId != null) 'witness_membership_id': witnessId,
        if (witnessId != null) 'witness_password': password,
      };

  /// [seen] is how many entries the medicine had on this screen. The server refuses the entry when there are more by now, so nobody gets a dose twice.
  /// [at] is left out for "now". The witness's password is sent once and never kept.
  Future<void> record(String itemId, {required int seen, required String status, String dose = '', String reason = '', DateTime? at, String? witnessId, String? witnessPassword}) async =>
      api.post('prescription-items/$itemId/administrations', body: {..._entry(status, dose, reason, at, witnessId, witnessPassword), 'entries_seen': seen});

  Future<void> correct(String entryId, {required String status, String dose = '', required String reason, DateTime? at, String? witnessId, String? witnessPassword}) async =>
      api.post('medication-administrations/$entryId/correct', body: _entry(status, dose, reason, at, witnessId, witnessPassword));

  Future<List<Round>> rounds(String wardId) async => [for (final r in _list((await api.get('wards/$wardId/rounds'))['data'])) Round.fromJson(r)];
  Future<Round> round(String id) async => Round.fromJson(_one(await api.get('ward-rounds/$id')));
  Future<Round> startRound(String wardId) async => Round.fromJson(_one(await api.post('wards/$wardId/rounds')));
  Future<void> seeOnRound(String roundId, String stayId, {required String note, String plan = '', bool again = false}) async =>
      api.post('ward-rounds/$roundId/entries', body: {'admission_id': stayId, 'note': note.trim(), if (plan.trim().isNotEmpty) 'plan': plan.trim(), 'needs_review': again});
  Future<void> endRound(String roundId, String summary) async => api.post('ward-rounds/$roundId/end', body: {if (summary.trim().isNotEmpty) 'summary': summary.trim()});

  /// What was found on the rounds of one stay, newest first.
  Future<List<RoundEntry>> roundsOfStay(String stayId) async => [for (final e in _list((await api.get('admissions/$stayId/round-entries'))['data'])) RoundEntry.fromJson(e)];

  Future<List<Handover>> handovers(String wardId) async => [for (final h in _list((await api.get('wards/$wardId/handovers'))['data'])) Handover.fromJson(h)];
  Future<Handover> handover(String id) async => Handover.fromJson(_one(await api.get('ward-handovers/$id')));
  Future<void> receive(String id) async => api.post('ward-handovers/$id/acknowledge');

  Future<HandoverDraft> draft(String wardId) async {
    final d = _one(await api.get('wards/$wardId/handover-draft'));
    final patients = <HandoverPatient>[
      for (final p in _list(d['patients'])) (who: OnWard.fromJson(p), last: p['last_item'] is Map ? HandoverItem.fromJson(_map(p['last_item']), who: OnWard.fromJson(p)) : null),
    ]..sort((a, b) => byBed(a.who, b.who));
    return (wardName: _text(d['ward_name']), lastId: d['last_handover_id'] as String?, patients: patients);
  }

  Future<Handover> sendHandover(String wardId, {required String shift, required String summary, required String? lastId, required List<Map<String, String>> items}) async =>
      Handover.fromJson(_one(await api.post('wards/$wardId/handovers', body: {'shift': shift, if (summary.trim().isNotEmpty) 'summary': summary.trim(), 'last_handover_id': lastId, 'items': items})));
}

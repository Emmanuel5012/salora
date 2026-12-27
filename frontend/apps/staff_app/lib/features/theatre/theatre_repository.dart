import '../../core/api_client.dart';
import '../../core/session.dart';
import '../staff/staff_repository.dart' show isoDay;

/// Works in the operating theatre.
bool worksInTheatre(Session s) => s.has('theatre') && s.can('theatre.manage');

/// Sets up the rooms, without seeing who is operated on.
bool setsUpTheatre(Session s) => s.has('theatre') && s.can('facilities.manage');

const sides = [('left', 'Left'), ('right', 'Right'), ('bilateral', 'Both sides'), ('na', 'No side')];

const anaesthetics = [
  ('general', 'General (asleep)'),
  ('spinal', 'Spinal'),
  ('epidural', 'Epidural'),
  ('regional', 'One part of the body'),
  ('local', 'Local'),
  ('sedation', 'Sedation'),
];

/// The three moments at which the whole team stops and checks. The words for the server, the name, and when.
const checkPhases = [('sign_in', 'Sign in', 'before the anaesthetic'), ('time_out', 'Time out', 'before the first cut'), ('sign_out', 'Sign out', 'before the patient leaves the room')];

const checkItems = {
  'identity_confirmed': 'The patient has said their name, the operation and the side',
  'site_marked': 'The place of the operation is marked, or needs no mark',
  'consent_confirmed': 'The signed consent is here',
  'allergies_checked': 'Allergies have been asked about and checked',
  'anaesthesia_check_complete': 'The anaesthetic machine and medicines are checked, and the oxygen reading works',
  'team_introduced': 'Everybody has said their name and what they do',
  'patient_procedure_site_confirmed': 'Patient, operation and place were said aloud, and everybody agrees',
  'antibiotic_prophylaxis_considered': 'Antibiotics before the cut were given, or are not needed',
  'imaging_displayed_if_needed': 'X-rays and scans are on the screen, or are not needed',
  'procedure_recorded': 'What was done has been said aloud and written down',
  'counts_correct': 'Instruments, swabs and needles are counted, and none is missing',
  'specimens_labelled': "Samples carry the patient's name, or there are none",
  'recovery_concerns_stated': 'What to look out for in recovery has been said',
};

const recoveryPlaces = [('ward', 'To a ward'), ('home', 'Home'), ('icu', 'To intensive care'), ('ed', 'To the emergency department'), ('theatre', 'Back to the theatre')];
const anaesthesiaKinds = [('drug', 'Medicine'), ('vital', 'Reading'), ('fluid', 'Fluid'), ('event', 'Something else')];

String _word(List<(String, String)> list, String key) => list.where((t) => t.$1 == key).map((t) => t.$2).firstOrNull ?? key;
String sideText(String side) => _word(sides, side);
String anaestheticText(String technique) => _word(anaesthetics, technique);
String recoveryPlaceText(String to) => _word(recoveryPlaces, to);
String anaesthesiaKindText(String kind) => _word(anaesthesiaKinds, kind);
String phaseText(String phase) => checkPhases.where((p) => p.$1 == phase).map((p) => p.$2).firstOrNull ?? phase;
String phaseWhen(String phase) => checkPhases.where((p) => p.$1 == phase).map((p) => p.$3).firstOrNull ?? '';
String checkText(String item) => checkItems[item] ?? item.replaceAll('_', ' ');

DateTime? _time(Object? t) => DateTime.tryParse('${t ?? ''}')?.toLocal();
String _text(Object? v) => v == null ? '' : '$v';
double _number(Object? v) => v is num ? v.toDouble() : double.tryParse('$v') ?? 0;
Map<String, dynamic> _map(Object? m) => m is Map ? Map<String, dynamic>.from(m) : const {};
List<Map<String, dynamic>> _maps(Object? list) => [for (final m in (list as List? ?? const [])) _map(m)];

typedef Room = ({String id, String name, String facilityId, bool open});
typedef TheatrePerson = ({String id, String name, bool doctor, bool isYou});

/// Something on a shelf that can be taken for an operation.
typedef ShelfItem = ({String itemId, String name, String unit, String locationId, String location, double quantity});

/// An operation, as a line of the list.
class OperationRow {
  OperationRow(Map<String, dynamic> j)
      : id = _text(j['id']),
        facilityId = _text(j['facility_id']),
        patientId = _text(j['patient_id']),
        patientName = _text(_map(j['patient'])['name']),
        mrn = _text(_map(j['patient'])['mrn']),
        born = _text(_map(j['patient'])['date_of_birth']),
        sex = _text(_map(j['patient'])['sex']),
        procedure = _text(j['procedure_name']),
        side = _text(j['laterality']),
        status = _text(j['status']),
        step = _text(j['step']),
        roomId = _text(j['theatre_id']),
        room = _text(j['theatre_name']),
        surgeonId = _text(j['surgeon_membership_id']),
        surgeon = _text(j['surgeon_name']),
        anaesthetistId = j['anaesthetist_membership_id'] as String?,
        anaesthetist = _text(j['anaesthetist_name']),
        mine = j['mine'] == true,
        phases = [for (final p in (j['phases'] as List? ?? const [])) '$p'],
        starts = _time(j['scheduled_start']) ?? DateTime(2000),
        ends = _time(j['scheduled_end']) ?? DateTime(2000),
        begun = _time(j['actual_start']),
        over = _time(j['actual_end']),
        cancelReason = _text(j['cancel_reason']),
        inRecovery = _time(_map(j['recovery'])['arrived_at']),
        leftRecovery = _time(_map(j['recovery'])['discharged_at']),
        leftTo = _text(_map(j['recovery'])['discharged_to']);

  final String id, facilityId, patientId, patientName, mrn, born, sex, procedure, side, status, roomId, room, surgeonId, surgeon, anaesthetist, cancelReason, leftTo;

  /// What has to happen next, in the words of the server: consent, sign_in, time_out, start, sign_out, complete, finished, in_recovery, left_recovery, cancelled.
  final String step;
  final String? anaesthetistId;

  /// The reader operates, or looks after the anaesthetic.
  final bool mine;
  final List<String> phases;

  /// As planned; then as it was.
  final DateTime starts, ends;
  final DateTime? begun, over, inRecovery, leftRecovery;

  /// The operation with its side: the two are never shown apart.
  String get what => side.isEmpty || side == 'na' ? procedure : '$procedure, ${side == 'bilateral' ? 'both sides' : '$side side'}';
  bool get planned => status == 'scheduled';
}

typedef Check = ({String phase, String by, DateTime? at, List<String> items});

/// One operation with everything about it and what this person may do next.
class Operation extends OperationRow {
  Operation(super.j)
      : notes = _text(j['notes']),
        plannedBy = _text(j['planned_by_name']),
        consentBy = _text(j['consent_confirmed_by_name']),
        consentAt = _time(j['consent_confirmed_at']),
        checks = [for (final c in _maps(j['checklists'])) (phase: _text(c['phase']), by: _text(c['confirmed_by_name']), at: _time(c['confirmed_at']), items: [..._map(c['items']).keys])],
        nextPhase = _map(j['next_checklist'])['phase'] as String?,
        nextItems = [for (final i in (_map(j['next_checklist'])['items'] as List? ?? const [])) '$i'],
        technique = _text(_map(j['anaesthesia'])['technique']),
        anaesthesiaClosed = _time(_map(j['anaesthesia'])['finalized_at']),
        implants = _number(j['implants']).round(),
        supplies = _number(j['supplies']).round(),
        stayId = _map(j['stay'])['id'] as String?,
        bed = [_text(_map(j['stay'])['ward']), _text(_map(j['stay'])['bed'])].where((w) => w.isNotEmpty).join(', bed '),
        _allowed = _map(j['allowed']);

  final String notes, plannedBy, consentBy, technique, bed;
  final DateTime? consentAt, anaesthesiaClosed;
  final List<Check> checks;
  final String? nextPhase, stayId;
  final List<String> nextItems;
  final int implants, supplies;
  final Map<String, dynamic> _allowed;

  bool may(String step) => _allowed[step] == true;
}

/// One day in the theatre. [date] and [today] are days of the hospital, which need not be the day where the reader is.
class TheatreDay {
  TheatreDay(Map<String, dynamic> j)
      : date = DateTime.parse('${j['date']}'),
        today = DateTime.parse('${j['today']}'),
        operations = [for (final o in _maps(j['operations'])) OperationRow(o)],
        earlier = [for (final o in _maps(j['earlier'])) OperationRow(o)],
        week = [for (final d in _maps(j['days'])) (DateTime.parse('${d['date']}'), _number(d['operations']).round())];

  final DateTime date, today;
  final List<OperationRow> operations;

  /// What an earlier day left open: still running, still in recovery, or never begun.
  final List<OperationRow> earlier;

  /// The days of the week around [date], and how much is planned on each.
  final List<(DateTime, int)> week;
}

class AnaesthesiaLine {
  AnaesthesiaLine(Map<String, dynamic> j)
      : kind = _text(j['kind']),
        label = _text(j['label']),
        value = j['value'] == null ? null : _number(j['value']),
        unit = _text(j['unit']),
        note = _text(j['note']),
        by = _text(j['recorded_by_name']),
        at = _time(j['occurred_at']);

  final String kind, label, unit, note, by;
  final double? value;
  final DateTime? at;

  String get words => [label, if (value != null) _short(value!), if (value != null) unit].where((w) => w.isNotEmpty).join(' ');
}

String _short(double n) => n == n.roundToDouble() ? '${n.round()}' : '$n';

/// A number of things, without ".0" behind it.
String amountText(double n) => _short(n);

class Anaesthesia {
  Anaesthesia(Map<String, dynamic> j)
      : id = _text(j['id']),
        technique = _text(j['technique']),
        asa = _number(j['asa_class']).round(),
        emergency = j['emergency'] == true,
        assessment = _text(j['pre_op_assessment']),
        airway = _text(j['airway']),
        by = _text(j['recorded_by_name']),
        startedAt = _time(j['started_at']),
        closedAt = _time(j['finalized_at']),
        closedBy = _text(j['finalized_by_name']),
        lines = [for (final e in _maps(j['events'])) AnaesthesiaLine(e)];

  final String id, technique, assessment, airway, by, closedBy;
  final int asa;
  final bool emergency;
  final DateTime? startedAt, closedAt;
  final List<AnaesthesiaLine> lines;

  bool get open => closedAt == null;
}

typedef RecoveryCheck = ({int score, int? pain, String note, String by, DateTime? at});

class Recovery {
  Recovery(Map<String, dynamic> j)
      : id = _text(j['id']),
        arrivedAt = _time(j['arrived_at']),
        arrivedBy = _text(j['arrived_by_name']),
        leftAt = _time(j['discharged_at']),
        leftBy = _text(j['discharged_by_name']),
        leftTo = _text(j['discharged_to']),
        soonerBecause = _text(j['override_reason']),
        least = _number(j['min_score'] ?? 9).round(),
        checks = [
          for (final o in _maps(j['observations']))
            (score: _number(o['aldrete_score']).round(), pain: o['pain_score'] == null ? null : _number(o['pain_score']).round(), note: _text(o['note']), by: _text(o['recorded_by_name']), at: _time(o['observed_at'])),
        ];

  final String id, arrivedBy, leftBy, leftTo, soonerBecause;
  final DateTime? arrivedAt, leftAt;

  /// The score with which somebody may leave without another reason.
  final int least;
  final List<RecoveryCheck> checks;

  bool get here => leftAt == null;
}

class Implant {
  Implant(Map<String, dynamic> j)
      : id = _text(j['id']),
        operationId = _text(j['case_id']),
        name = _text(j['device_name']),
        maker = _text(j['manufacturer']),
        model = _text(j['model_number']),
        serial = _text(j['serial_number']),
        lot = _text(j['lot_number']),
        site = _text(j['site']),
        by = _text(j['implanted_by_name']),
        at = _time(j['implanted_at']),
        removedAt = _time(j['removed_at']),
        removedBecause = _text(j['removal_note']),
        patientName = _text(_map(j['patient'])['name']),
        mrn = _text(_map(j['patient'])['mrn']);

  final String id, operationId, name, maker, model, serial, lot, site, by, removedBecause, patientName, mrn;
  final DateTime? at, removedAt;

  String get numbers => [if (serial.isNotEmpty) 'serial $serial', if (lot.isNotEmpty) 'lot $lot'].join(' · ');
}

typedef Used = ({String name, double quantity, String unit, String batch, String by, DateTime? at});

class TheatreRepository {
  TheatreRepository(this.api);

  final ApiClient api;

  /// Without [date], today in the hospital.
  Future<TheatreDay> day({DateTime? date, String? facilityId}) async =>
      TheatreDay(_map((await api.get('theatre/board', query: {if (date != null) 'date': isoDay(date), if (facilityId != null) 'facility_id': facilityId}))['data']));

  /// Every operation of one patient, newest first.
  Future<List<OperationRow>> of(String patientId) async => [for (final o in _maps((await api.get('surgical-cases', query: {'patient_id': patientId}))['data'])) OperationRow(o)];

  /// What is planned in one room on one day, to find a free time.
  Future<List<OperationRow>> inRoom(String roomId, DateTime day) async =>
      [for (final o in _maps((await api.get('surgical-cases', query: {'theatre_id': roomId, 'date': isoDay(day)}))['data'])) OperationRow(o)].where((o) => o.status != 'cancelled').toList();

  Future<Operation> operation(String id) async => Operation(_map((await api.get('surgical-cases/$id'))['data']));

  Future<List<Room>> rooms() async => [for (final r in _maps((await api.get('theatres'))['data'])) (id: _text(r['id']), name: _text(r['name']), facilityId: _text(r['facility_id']), open: r['is_active'] != false)];
  Future<void> addRoom(String facilityId, String name) async => api.post('theatres', body: {'facility_id': facilityId, 'name': name});
  Future<void> changeRoom(String id, {String? name, bool? open}) async => api.patch('theatres/$id', body: {if (name != null) 'name': name, if (open != null) 'is_active': open});

  Future<List<TheatrePerson>> people(String facilityId) async => [
        for (final p in _maps((await api.get('theatre/staff', query: {'facility_id': facilityId}))['data'])) (id: _text(p['membership_id']), name: _text(p['name']), doctor: p['doctor'] == true, isYou: p['is_you'] == true),
      ];

  Future<String> plan({required String facilityId, required String patientId, required String roomId, required String procedure, required String side, required DateTime from, required DateTime until, required String surgeonId, String? anaesthetistId, String notes = ''}) async =>
      _text(_map((await api.post('surgical-cases', body: {
        'facility_id': facilityId,
        'patient_id': patientId,
        'theatre_id': roomId,
        'procedure_name': procedure,
        'laterality': side,
        'scheduled_start': from.toUtc().toIso8601String(),
        'scheduled_end': until.toUtc().toIso8601String(),
        'surgeon_membership_id': surgeonId,
        if (anaesthetistId != null) 'anaesthetist_membership_id': anaesthetistId,
        if (notes.isNotEmpty) 'notes': notes,
      }))['data'])['id']);

  Future<void> move(String id, {required String roomId, required DateTime from, required DateTime until, required String surgeonId, String? anaesthetistId}) async => api.patch('surgical-cases/$id', body: {
        'theatre_id': roomId,
        'scheduled_start': from.toUtc().toIso8601String(),
        'scheduled_end': until.toUtc().toIso8601String(),
        'surgeon_membership_id': surgeonId,
        'anaesthetist_membership_id': anaesthetistId,
      });

  Future<void> consent(String id) async => api.post('surgical-cases/$id/consent');
  Future<void> check(String id, String phase, List<String> items) async => api.post('surgical-cases/$id/checklist/$phase', body: {'items': {for (final i in items) i: true}});
  Future<void> start(String id) async => api.post('surgical-cases/$id/start');
  Future<void> complete(String id) async => api.post('surgical-cases/$id/complete');
  Future<void> cancel(String id, String reason) async => api.post('surgical-cases/$id/cancel', body: {'reason': reason});

  /// Null while nobody has begun one.
  Future<Anaesthesia?> anaesthesia(String id) async {
    try {
      return Anaesthesia(_map((await api.get('surgical-cases/$id/anaesthesia'))['data']));
    } on ApiException catch (e) {
      if (e.status == 404) return null;
      rethrow;
    }
  }

  Future<void> beginAnaesthesia(String id, {required String technique, required int asa, required bool emergency, String assessment = '', String airway = ''}) async => api.post('surgical-cases/$id/anaesthesia', body: {
        'technique': technique,
        'asa_class': asa,
        'emergency': emergency,
        if (assessment.isNotEmpty) 'pre_op_assessment': assessment,
        if (airway.isNotEmpty) 'airway': airway,
      });

  Future<void> write(String recordId, {required String kind, required String label, double? value, String unit = '', String note = '', DateTime? at}) async => api.post('anaesthesia-records/$recordId/events', body: {
        'kind': kind,
        'label': label,
        if (value != null) 'value': value,
        if (value != null && unit.isNotEmpty) 'unit': unit,
        if (note.isNotEmpty) 'note': note,
        if (at != null) 'occurred_at': at.toUtc().toIso8601String(),
      });

  Future<void> closeAnaesthesia(String recordId) async => api.post('anaesthesia-records/$recordId/finalize');

  Future<void> toRecovery(String id) async => api.post('surgical-cases/$id/recovery');
  Future<Recovery> recovery(String id) async => Recovery(_map((await api.get('surgical-cases/$id/recovery'))['data']));
  Future<void> look(String recoveryId, {required int score, int? pain, String note = ''}) async => api.post('recovery-records/$recoveryId/observations', body: {'aldrete_score': score, if (pain != null) 'pain_score': pain, if (note.isNotEmpty) 'note': note});
  Future<void> leaveRecovery(String recoveryId, String to, {String sooner = ''}) async => api.post('recovery-records/$recoveryId/discharge', body: {'to': to, if (sooner.isNotEmpty) 'override_reason': sooner});

  Future<List<Implant>> implants(String id) async => [for (final i in _maps((await api.get('surgical-cases/$id/implants'))['data'])) Implant(i)];
  Future<List<Implant>> findImplants({String serial = '', String lot = ''}) async => [for (final i in _maps((await api.get('implants', query: {if (serial.isNotEmpty) 'serial': serial, if (lot.isNotEmpty) 'lot': lot}))['data'])) Implant(i)];
  Future<void> addImplant(String id, {required String name, String maker = '', String model = '', String serial = '', String lot = '', String site = '', DateTime? expires}) async => api.post('surgical-cases/$id/implants', body: {
        'device_name': name,
        if (maker.isNotEmpty) 'manufacturer': maker,
        if (model.isNotEmpty) 'model_number': model,
        if (serial.isNotEmpty) 'serial_number': serial,
        if (lot.isNotEmpty) 'lot_number': lot,
        if (site.isNotEmpty) 'site': site,
        if (expires != null) 'expiry_date': isoDay(expires),
      });
  Future<void> takeOutImplant(String implantId, String why) async => api.post('implants/$implantId/removal', body: {'note': why});

  Future<List<ShelfItem>> shelf(String facilityId, {String words = ''}) async => [
        for (final i in _maps((await api.get('theatre/stock', query: {'facility_id': facilityId, if (words.isNotEmpty) 'q': words}))['data']))
          (itemId: _text(i['item_id']), name: _text(i['name']), unit: _text(i['unit']), locationId: _text(i['location_id']), location: _text(i['location']), quantity: _number(i['quantity'])),
      ];
  Future<List<Used>> supplies(String id) async =>
      [for (final u in _maps((await api.get('surgical-cases/$id/supplies'))['data'])) (name: _text(u['item']), quantity: _number(u['quantity']), unit: _text(u['unit']), batch: _text(u['batch_number']), by: _text(u['issued_by_name']), at: _time(u['issued_at']))];
  Future<void> use(String id, ShelfItem what, double quantity) async => api.post('surgical-cases/$id/supplies', body: {'location_id': what.locationId, 'item_id': what.itemId, 'quantity': quantity});
}

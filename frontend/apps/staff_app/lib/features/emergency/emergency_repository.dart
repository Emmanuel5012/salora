import '../../core/api_client.dart';
import '../../core/session.dart';
import '../wards/ward_repository.dart' show Doctor;

/// Works in the emergency department.
bool worksInEmergency(Session s) => s.has('emergency') && s.can('emergency.manage');

/// How soon somebody has to be seen, most urgent first. The word is always beside the colour: not everybody can tell the colours apart.
const triageColours = [('red', 'Red', 'Immediate'), ('orange', 'Orange', 'Very urgent'), ('yellow', 'Yellow', 'Urgent'), ('green', 'Green', 'Standard'), ('blue', 'Blue', 'Not urgent')];

String triageText(String colour) => triageColours.where((c) => c.$1 == colour).map((c) => '${c.$2}: ${c.$3.toLowerCase()}').firstOrNull ?? colour;

const arrivalModes = [('walk_in', 'Walked in'), ('ambulance', 'Ambulance'), ('police', 'Police'), ('referral', 'Sent by another hospital'), ('other', 'Another way')];

/// How a visit ends: the word for the server, what may be done, and the words on the screen.
const emergencyOutcomes = [
  ('discharged', 'discharge', 'Went home'),
  ('admitted', 'admit', 'Admitted to a ward'),
  ('transferred', 'transfer', 'Sent to another hospital'),
  ('lwbs', 'leave', 'Left before being seen'),
  ('deceased', 'die', 'Died'),
];

String outcomeText(String status) => emergencyOutcomes.where((o) => o.$1 == status).map((o) => o.$3).firstOrNull ?? status;

const resusKinds = [('rhythm', 'Heart rhythm'), ('compressions', 'Compressions'), ('shock', 'Shock'), ('drug', 'Medicine'), ('airway', 'Airway'), ('access', 'Drip'), ('note', 'Something else')];
const resusEnds = [('rosc', 'The heart beats again'), ('deceased', 'The patient died'), ('transferred', 'Another team took over'), ('stopped', 'Stopped for another reason')];

String _word(List<(String, String)> list, String key) => list.where((t) => t.$1 == key).map((t) => t.$2).firstOrNull ?? key;
String arrivalText(String mode) => _word(arrivalModes, mode);
String resusKindText(String kind) => _word(resusKinds, kind);
String resusEndText(String end) => _word(resusEnds, end);

DateTime? _time(Object? t) => DateTime.tryParse('${t ?? ''}')?.toLocal();
Map<String, dynamic> _map(Object? m) => m is Map ? Map<String, dynamic>.from(m) : const {};
List<Map<String, dynamic>> _maps(Object? list) => [for (final m in (list as List? ?? const [])) _map(m)];

/// Somebody in the emergency department, as a line of the board.
class EmergencyRow {
  EmergencyRow(Map<String, dynamic> j)
      : id = '${j['id']}',
        number = '${j['number'] ?? ''}',
        facilityId = '${j['facility_id'] ?? ''}',
        patientId = '${j['patient_id'] ?? ''}',
        patientName = _map(j['patient'])['name'] as String?,
        mrn = '${_map(j['patient'])['mrn'] ?? ''}',
        born = '${_map(j['patient'])['date_of_birth'] ?? ''}',
        sex = '${_map(j['patient'])['sex'] ?? ''}',
        described = '${j['temp_label'] ?? ''}',
        complaint = '${j['complaint'] ?? ''}',
        mode = '${j['arrival_mode'] ?? ''}',
        status = '${j['status'] ?? ''}',
        colour = '${j['triage_category'] ?? ''}',
        clinician = '${j['clinician_name'] ?? ''}',
        mine = j['mine'] == true,
        arrivedAt = _time(j['arrived_at']),
        seenAt = _time(j['treatment_started_at']),
        closedAt = _time(j['closed_at']),
        resusSince = _time(_map(j['resuscitation'])['started_at']);

  final String id, number, facilityId, patientId, mrn, born, sex, described, complaint, mode, status, colour, clinician;
  final String? patientName;

  /// The reader is the one who sees this patient.
  final bool mine;
  final DateTime? arrivedAt, seenAt, closedAt;

  /// When the resuscitation that is going on now began.
  final DateTime? resusSince;

  bool get known => patientId.isNotEmpty;
  bool get isOpen => const ['waiting_triage', 'waiting', 'in_treatment'].contains(status);

  /// What this person is called on the screen until somebody knows who it is.
  String get name => patientName ?? (known ? 'Patient' : 'Not known yet: ${described.isEmpty ? number : described}');
}

class TriageNote {
  TriageNote(Map<String, dynamic> j)
      : colour = '${j['category'] ?? ''}',
        findings = '${j['findings'] ?? ''}',
        by = '${j['assessed_by_name'] ?? ''}',
        at = _time(j['assessed_at']);

  final String colour, findings, by;
  final DateTime? at;
}

/// One visit with everything that happened and what this person may do next.
class EmergencyVisit extends EmergencyRow {
  EmergencyVisit(super.j)
      : triage = [for (final a in _maps(j['assessments'])) TriageNote(a)],
        registeredBy = '${j['registered_by_name'] ?? ''}',
        note = '${j['disposition_note'] ?? ''}',
        cause = '${j['cause_of_death'] ?? ''}',
        diedAt = _time(j['died_at']),
        encounterId = j['encounter_id'] as String?,
        stayId = j['admission_id'] as String?,
        resuscitations = (j['resuscitations'] as num? ?? 0).toInt(),
        _allowed = _map(j['allowed']);

  final List<TriageNote> triage;
  final String registeredBy, note, cause;
  final DateTime? diedAt;

  /// The visit that notes and orders are written on, once somebody opened it, and the stay when they were admitted.
  final String? encounterId, stayId;
  final int resuscitations;
  final Map<String, dynamic> _allowed;

  bool may(String step) => _allowed[step] == true;
}

class ResusEvent {
  ResusEvent(Map<String, dynamic> j)
      : kind = '${j['kind'] ?? ''}',
        detail = '${j['detail'] ?? ''}',
        by = '${j['recorded_by_name'] ?? ''}',
        at = _time(j['occurred_at']);

  final String kind, detail, by;
  final DateTime? at;
}

class Resuscitation {
  Resuscitation(Map<String, dynamic> j)
      : id = '${j['id']}',
        startedBy = '${j['started_by_name'] ?? ''}',
        outcome = '${j['outcome'] ?? ''}',
        startedAt = _time(j['started_at']),
        endedAt = _time(j['ended_at']),
        events = [for (final e in _maps(j['events'])) ResusEvent(e)];

  final String id, startedBy, outcome;
  final DateTime? startedAt, endedAt;
  final List<ResusEvent> events;

  bool get running => endedAt == null;
}

class EmergencyRepository {
  EmergencyRepository(this.api);

  final ApiClient api;

  /// Everybody who is in the department now, in the order they should be seen; or, with [left], who left in the last 24 hours.
  Future<List<EmergencyRow>> board({bool left = false}) async => [for (final v in _maps((await api.get('emergency/board', query: {if (left) 'state': 'closed'}))['data'])) EmergencyRow(v)];

  /// Every visit of one patient, newest first.
  Future<List<EmergencyRow>> visitsOf(String patientId) async => [for (final v in _maps((await api.get('emergency/board', query: {'state': 'all', 'patient_id': patientId}))['data'])) EmergencyRow(v)];

  Future<EmergencyVisit> visit(String id) async => EmergencyVisit(_map((await api.get('emergency/visits/$id'))['data']));

  Future<String> register({required String facilityId, String? patientId, String described = '', required String mode, required String complaint}) async => '${_map((await api.post('emergency/visits', body: {
        'facility_id': facilityId,
        if (patientId != null) 'patient_id': patientId else 'temp_label': described,
        'arrival_mode': mode,
        'complaint': complaint,
      }))['data'])['id']}';

  Future<void> triage(String id, String colour, String findings) async => api.post('emergency/visits/$id/triage', body: {'category': colour, 'findings': findings});

  /// Without a doctor: the one who asks sees the patient themselves.
  Future<void> treat(String id, {String? doctorId}) async => api.post('emergency/visits/$id/start-treatment', body: {if (doctorId != null) 'clinician_membership_id': doctorId});

  Future<void> identify(String id, String patientId) async => api.post('emergency/visits/$id/identify', body: {'patient_id': patientId});

  /// Opens the visit that notes and orders are written on, or finds the one that is open already.
  Future<String> record(String id) async => '${_map((await api.post('emergency/visits/$id/record'))['data'])['encounter_id']}';

  Future<List<Doctor>> doctors(String facilityId) async =>
      [for (final d in _maps((await api.get('emergency/clinicians', query: {'facility_id': facilityId}))['data'])) (id: '${d['membership_id']}', name: '${d['name'] ?? ''}', isYou: d['is_you'] == true)];

  Future<void> close(String id, String outcome, {String note = '', String? bedId, String reason = '', String? doctorId, DateTime? diedAt, String cause = ''}) async => api.post('emergency/visits/$id/close', body: {
        'outcome': outcome,
        if (note.isNotEmpty) 'note': note,
        if (bedId != null) 'bed_id': bedId,
        if (bedId != null && reason.isNotEmpty) 'reason': reason,
        if (doctorId != null) 'attending_membership_id': doctorId,
        if (diedAt != null) 'died_at': diedAt.toUtc().toIso8601String(),
        if (diedAt != null && cause.isNotEmpty) 'cause_of_death': cause,
      });

  Future<List<Resuscitation>> resuscitations(String visitId) async => [for (final r in _maps((await api.get('emergency/visits/$visitId/resuscitations'))['data'])) Resuscitation(r)];
  Future<void> startResuscitation(String visitId) async => api.post('emergency/visits/$visitId/resuscitation');
  Future<void> write(String resusId, String kind, String detail, {DateTime? at}) async => api.post('emergency/resuscitations/$resusId/events', body: {'kind': kind, 'detail': detail, if (at != null) 'occurred_at': at.toUtc().toIso8601String()});
  Future<void> endResuscitation(String resusId, String outcome) async => api.post('emergency/resuscitations/$resusId/end', body: {'outcome': outcome});
}

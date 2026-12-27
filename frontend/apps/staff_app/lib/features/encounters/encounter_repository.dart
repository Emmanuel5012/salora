import '../../core/api_client.dart';
import '../prescribing/prescribing_repository.dart' show Order;
import '../vitals/vitals_repository.dart' show VitalReading;

const noteTypes = <(String, String)>[
  ('soap', 'SOAP note'),
  ('progress', 'Progress note'),
  ('examination', 'Examination'),
  ('history', 'History'),
  ('procedure', 'Procedure'),
  ('discharge_summary', 'Discharge summary'),
  ('nursing', 'Nursing note'),
];

String noteTypeLabel(String type) => noteTypes.where((t) => t.$1 == type).map((t) => t.$2).firstOrNull ?? type;

const dispositions = <(String, String)>[
  ('discharged', 'Discharged'),
  ('follow_up', 'Follow-up needed'),
  ('referred', 'Referred'),
  ('admitted', 'Admitted'),
  ('left_ama', 'Left against advice'),
  ('deceased', 'Deceased'),
];

String dispositionLabel(String? d) => dispositions.where((t) => t.$1 == d).map((t) => t.$2).firstOrNull ?? (d ?? '');

class EncounterSummary {
  EncounterSummary({required this.id, required this.patientId, required this.facilityId, required this.type, required this.status, this.startedAt, this.endedAt, this.disposition});

  factory EncounterSummary.fromJson(Map<String, dynamic> j) => EncounterSummary(
        id: j['id'] as String,
        patientId: (j['patient_id'] ?? '') as String,
        facilityId: (j['facility_id'] ?? '') as String,
        type: (j['type'] ?? '') as String,
        status: (j['status'] ?? '') as String,
        startedAt: DateTime.tryParse('${j['started_at'] ?? ''}')?.toLocal(),
        endedAt: DateTime.tryParse('${j['ended_at'] ?? ''}')?.toLocal(),
        disposition: j['disposition'] as String?,
      );

  final String id;
  final String patientId;
  final String facilityId;
  final String type;          // outpatient | inpatient | emergency | telemedicine
  final String status;        // open | completed | cancelled
  final DateTime? startedAt;
  final DateTime? endedAt;
  final String? disposition;

  bool get isOpen => status == 'open';
}

class NoteHeader {
  NoteHeader({required this.id, required this.type, required this.latestVersionNo, required this.signed});

  factory NoteHeader.fromJson(Map<String, dynamic> j) => NoteHeader(id: j['id'] as String, type: (j['type'] ?? '') as String, latestVersionNo: (j['latest_version_no'] as num?)?.toInt() ?? 1, signed: j['signed'] == true);

  final String id;
  final String type;
  final int latestVersionNo;
  final bool signed;
}

class EncounterDetail {
  EncounterDetail({required this.summary, this.chiefComplaint, this.presentingSymptoms, this.followUp, this.diagnoses = const [], this.vitals = const [], this.notes = const [], this.prescriptions = const [], this.referralCount = 0, this.inEmergency = false});

  factory EncounterDetail.fromJson(Map<String, dynamic> j) => EncounterDetail(
        summary: EncounterSummary.fromJson(j),
        chiefComplaint: j['chief_complaint'] as String?,
        presentingSymptoms: j['presenting_symptoms'] as String?,
        followUp: j['follow_up_instructions'] as String?,
        diagnoses: [for (final d in (j['diagnoses'] as List? ?? const [])) '${(d as Map)['description'] ?? d['code'] ?? ''}${d['is_primary'] == true ? ' (primary)' : ''}'],
        vitals: [for (final v in (j['vital_signs'] as List? ?? const [])) VitalReading.fromJson(Map<String, dynamic>.from(v as Map))],
        notes: [for (final n in (j['notes'] as List? ?? const [])) NoteHeader.fromJson(Map<String, dynamic>.from(n as Map))],
        prescriptions: [for (final p in (j['prescriptions'] as List? ?? const [])) Order.fromJson(Map<String, dynamic>.from(p as Map))],
        referralCount: (j['referrals'] as List?)?.length ?? 0,
        inEmergency: j['in_emergency'] == true,
      );

  final EncounterSummary summary;
  final String? chiefComplaint;
  final String? presentingSymptoms;
  final String? followUp;
  final List<String> diagnoses;
  final List<VitalReading> vitals;
  final List<NoteHeader> notes;
  final List<Order> prescriptions;
  final int referralCount;

  /// The patient is still in the emergency department. This visit ends when they leave it.
  final bool inEmergency;
}

class NoteVersion {
  NoteVersion({required this.versionNo, required this.kind, required this.content, this.signedAt, this.createdAt});

  factory NoteVersion.fromJson(Map<String, dynamic> j) => NoteVersion(
        versionNo: (j['version_no'] as num).toInt(),
        kind: (j['kind'] ?? '') as String,
        content: (j['content'] ?? '') as String,
        signedAt: DateTime.tryParse('${j['signed_at'] ?? ''}')?.toLocal(),
        createdAt: DateTime.tryParse('${j['created_at'] ?? ''}')?.toLocal(),
      );

  final int versionNo;
  final String kind;
  final String content;
  final DateTime? signedAt;
  final DateTime? createdAt;
}

class NoteDetail {
  NoteDetail({required this.id, required this.encounterId, required this.type, required this.content, required this.latestVersionNo, required this.signed, this.versions = const [], this.amendmentReasons = const []});

  factory NoteDetail.fromJson(Map<String, dynamic> j) => NoteDetail(
        id: j['id'] as String,
        encounterId: (j['encounter_id'] ?? '') as String,
        type: (j['type'] ?? '') as String,
        content: (j['content'] ?? '') as String,
        latestVersionNo: (j['latest_version_no'] as num?)?.toInt() ?? 1,
        signed: j['signed'] == true,
        versions: [for (final v in (j['versions'] as List? ?? const [])) NoteVersion.fromJson(Map<String, dynamic>.from(v as Map))],
        amendmentReasons: [for (final a in (j['amendments'] as List? ?? const [])) '${(a as Map)['reason'] ?? ''}'],
      );

  final String id;
  final String encounterId;
  final String type;
  final String content;
  final int latestVersionNo;
  final bool signed;
  final List<NoteVersion> versions;
  final List<String> amendmentReasons;
}

class EncounterRepository {
  EncounterRepository(this.api);

  final ApiClient api;

  Future<List<EncounterSummary>> forPatient(String patientId) async {
    final res = await api.get('encounters', query: {'patient_id': patientId});
    return [for (final e in (res['data'] as List? ?? const [])) EncounterSummary.fromJson(Map<String, dynamic>.from(e as Map))];
  }

  Future<EncounterSummary> start({required String patientId, required String facilityId, String type = 'outpatient', String? chiefComplaint}) async {
    final res = await api.post('encounters', body: {
      'patient_id': patientId,
      'facility_id': facilityId,
      'type': type,
      if (chiefComplaint != null && chiefComplaint.trim().isNotEmpty) 'chief_complaint': chiefComplaint.trim(),
    });
    return EncounterSummary.fromJson(Map<String, dynamic>.from(res['data'] as Map));
  }

  Future<EncounterDetail> detail(String id) async => EncounterDetail.fromJson(Map<String, dynamic>.from((await api.get('encounters/$id'))['data'] as Map));

  Future<void> complete(String id, String disposition, {String? followUp}) async {
    await api.post('encounters/$id/complete', body: {'disposition': disposition, if (followUp != null && followUp.trim().isNotEmpty) 'follow_up_instructions': followUp.trim()});
  }

  Future<void> cancel(String id, String reason) async => api.post('encounters/$id/cancel', body: {'reason': reason.trim()});

  Future<NoteDetail> addNote(String encounterId, {required String type, required String content}) async =>
      NoteDetail.fromJson(Map<String, dynamic>.from((await api.post('encounters/$encounterId/notes', body: {'type': type, 'content': content}))['data'] as Map));

  Future<NoteDetail> note(String id) async => NoteDetail.fromJson(Map<String, dynamic>.from((await api.get('clinical-notes/$id'))['data'] as Map));

  /// A new draft version. [baseVersionNo] is the version the person was looking at: the server refuses if someone else changed it meanwhile.
  Future<void> addVersion(String id, {required String content, required int baseVersionNo}) async => api.post('clinical-notes/$id/versions', body: {'content': content, 'base_version_no': baseVersionNo});

  Future<void> sign(String id) async => api.post('clinical-notes/$id/sign');

  Future<void> amend(String id, {required String content, required String reason}) async => api.post('clinical-notes/$id/amend', body: {'content': content, 'reason': reason.trim()});
}

import 'dart:typed_data';

import '../../core/api_client.dart';
import '../../core/session.dart';
import '../appointments/appointment_repository.dart' show serverTime;

/// Works in the imaging department: examines or reports.
bool worksInImaging(Session s) => s.has('radiology') && (s.can('radiology.manage') || s.can('radiology.report'));

/// Doctors, who ask for examinations and read the reports.
bool asksForImaging(Session s) => s.has('radiology') && s.can('imaging-requests.create');

/// Who may open requests at all.
bool readsImaging(Session s) => worksInImaging(s) || (s.has('radiology') && s.can('imaging-results.view'));

/// The kinds of examination the server knows.
const imagingKinds = [('xray', 'X-ray'), ('ultrasound', 'Ultrasound'), ('ct', 'CT scan'), ('mri', 'MRI scan'), ('ecg', 'Heart tracing (ECG)'), ('mammography', 'Mammography'), ('fluoroscopy', 'Fluoroscopy'), ('other', 'Other')];

String imagingKind(String kind) => imagingKinds.where((k) => k.$1 == kind).firstOrNull?.$2 ?? kind;

DateTime? _time(Object? t) => DateTime.tryParse('${t ?? ''}')?.toLocal();
Map<String, dynamic> _map(Object? m) => m is Map ? Map<String, dynamic>.from(m) : const {};
List<Map<String, dynamic>> _maps(Object? list) => [for (final m in (list as List? ?? const [])) _map(m)];

/// One request as a line of a list.
class ImagingRow {
  ImagingRow(Map<String, dynamic> j)
      : id = '${j['id']}',
        patientId = '${j['patient_id'] ?? ''}',
        service = '${j['service_name'] ?? 'Examination'}',
        priority = '${j['priority'] ?? 'routine'}',
        status = '${j['status'] ?? ''}',
        needs = j['needs'] as String?,
        patientName = _map(j['patient'])['name'] as String?,
        mrn = '${_map(j['patient'])['mrn'] ?? ''}',
        askedBy = '${j['asked_by'] ?? ''}',
        createdAt = _time(j['created_at']),
        scheduledAt = _time(j['scheduled_at']),
        examinedAt = _time(j['examined_at']),
        reporter = '${j['reporter'] ?? ''}',
        mine = j['my_report'] == true;

  final String id, patientId, service, priority, status, mrn, askedBy, reporter;
  final String? patientName;

  /// What it waits for: examine, finish, report or sign. Null when nothing is left to do.
  final String? needs;
  final DateTime? createdAt, scheduledAt, examinedAt;

  /// The report on it is this person's own.
  final bool mine;
}

/// A picture or document kept with the examination.
class ImagingPicture {
  ImagingPicture(Map<String, dynamic> j)
      : id = '${j['id']}',
        name = '${j['original_name'] ?? 'File'}',
        mime = '${j['mime'] ?? ''}',
        size = (j['size_bytes'] as num? ?? 0).toInt(),
        by = '${j['uploaded_by_name'] ?? ''}',
        at = _time(j['created_at']);

  final String id, name, mime, by;
  final int size;
  final DateTime? at;

  /// The app can show it by itself. Everything else opens in another program.
  bool get shows => mime == 'image/png' || mime == 'image/jpeg';
  String get sizeText => size >= 1048576 ? '${(size / 1048576).toStringAsFixed(1)} MB' : '${(size / 1024).ceil()} KB';
}

class ReportVersion {
  ReportVersion(Map<String, dynamic> j)
      : number = (j['version_no'] as num? ?? 0).toInt(),
        findings = '${j['findings'] ?? ''}',
        impression = '${j['impression'] ?? ''}',
        why = '${j['amendment_reason'] ?? ''}',
        signed = j['signed'] == true,
        by = '${j['author_name'] ?? ''}',
        at = _time(j['created_at']);

  final int number;
  final String findings, impression, why, by;
  final bool signed;
  final DateTime? at;
}

class ImagingReportText {
  ImagingReportText(Map<String, dynamic> j)
      : id = '${j['id']}',
        number = (j['version_no'] as num? ?? 0).toInt(),
        findings = '${j['findings'] ?? ''}',
        impression = '${j['impression'] ?? ''}',
        signed = j['final'] == true,
        changed = j['kind'] == 'amendment',
        why = '${j['amendment_reason'] ?? ''}',
        reporter = '${j['radiologist_name'] ?? ''}',
        signedBy = '${j['signed_by_name'] ?? ''}',
        signedAt = _time(j['signed_at']),
        versions = [for (final v in _maps(j['versions'])) ReportVersion(v)];

  final String id, findings, impression, why, reporter, signedBy;
  final int number;

  /// [changed]: it replaces a report that was signed before.
  final bool signed, changed;
  final DateTime? signedAt;

  /// Every version, for the people who write reports. Others get only the newest signed one.
  final List<ReportVersion> versions;
}

/// One request with everything that was done for it.
class Imaging extends ImagingRow {
  Imaging(super.j)
      : kind = '${j['modality'] ?? ''}',
        part = '${j['body_part'] ?? ''}',
        why = '${j['clinical_indication'] ?? ''}',
        preparation = '${j['preparation'] ?? ''}',
        cancelReason = '${j['cancel_reason'] ?? ''}',
        pregnancyMatters = j['pregnancy_matters'] == true,
        pregnancyChecked = j['pregnancy_checked'] == true,
        born = '${_map(j['patient'])['date_of_birth'] ?? ''}',
        sex = '${_map(j['patient'])['sex'] ?? ''}',
        studyId = _map(j['study'])['id'] as String?,
        examiner = '${_map(j['study'])['performed_by_name'] ?? ''}',
        technique = '${_map(j['study'])['technique_notes'] ?? ''}',
        startedAt = _time(_map(j['study'])['started_at']),
        finishedAt = _time(_map(j['study'])['completed_at']),
        files = [for (final f in _maps(j['files'])) ImagingPicture(f)],
        // Without words it only says that somebody is writing one.
        report = _map(j['report'])['version_no'] == null ? null : ImagingReportText(_map(j['report'])),
        _may = _map(j['allowed']);

  final String kind, part, why, preparation, cancelReason, born, sex, examiner, technique;
  final bool pregnancyMatters, pregnancyChecked;
  final String? studyId;
  final DateTime? startedAt, finishedAt;
  final List<ImagingPicture> files;
  final ImagingReportText? report;
  final Map<String, dynamic> _may;

  /// book, start, cancel, attach, finish, report, change or amend. The server decides; the page only leaves out what would be refused.
  bool may(String step) => _may[step] == true;
}

/// An examination the hospital offers.
class ImagingOffer {
  ImagingOffer(Map<String, dynamic> j)
      : id = '${j['id']}',
        code = '${j['code'] ?? ''}',
        name = '${j['name'] ?? ''}',
        kind = '${j['modality'] ?? ''}',
        part = '${j['body_part'] ?? ''}',
        preparation = '${j['preparation_instructions'] ?? ''}',
        priceMinor = (j['price_minor'] as num?)?.toInt(),
        active = j['is_active'] != false && j['is_active'] != 0;

  final String id, code, name, kind, part, preparation;
  final int? priceMinor;
  final bool active;
}

/// Where a request is written: on a visit, or on a hospital stay.
sealed class ImagingFor {
  const ImagingFor(this.id);

  final String id;
}

class ImagingForVisit extends ImagingFor {
  const ImagingForVisit(super.id);
}

class ImagingForStay extends ImagingFor {
  const ImagingForStay(super.id);
}

typedef ImagingPage = ({List<ImagingRow> rows, String? next, Map<String, int> counts});

class ImagingRepository {
  ImagingRepository(this.api);

  final ApiClient api;

  Future<ImagingPage> requests({String? needs, bool mine = false, String? patientId, String? encounterId, bool counts = false, String? page}) async {
    final res = await api.get('imaging-requests', query: {
      if (needs != null) 'needs': needs,
      if (mine) 'mine': '1',
      if (patientId != null) 'patient_id': patientId,
      if (encounterId != null) 'encounter_id': encounterId,
      if (counts) 'counts': '1',
      if (page != null) 'cursor': page,
    });
    return (
      rows: [for (final r in _maps(res['data'])) ImagingRow(r)],
      next: res['next_cursor'] as String?,
      counts: {for (final e in _map(res['counts']).entries) e.key: (e.value as num).toInt()},
    );
  }

  Future<Imaging> request(String id) async => Imaging(_map((await api.get('imaging-requests/$id'))['data']));

  Future<List<ImagingOffer>> offers() async => [for (final s in _maps((await api.get('imaging-services'))['data'])) ImagingOffer(s)];

  /// A new examination, or new words for [id]. Its code and kind stay as they are, because requests were written with them.
  Future<void> saveOffer({String? id, String code = '', String kind = '', String part = '', required String name, required String preparation, required int? priceMinor}) async {
    final words = {'name': name.trim(), 'preparation_instructions': preparation.trim().isEmpty ? null : preparation.trim(), 'price_minor': priceMinor};
    await (id == null ? api.post('imaging-services', body: {...words, 'code': code.trim(), 'modality': kind, 'body_part': part.trim().isEmpty ? null : part.trim()}) : api.patch('imaging-services/$id', body: words));
  }

  Future<void> offer(String id, {required bool active}) => api.patch('imaging-services/$id', body: {'is_active': active});

  Future<Imaging> ask(ImagingFor place, {required String patientId, required String serviceId, required String priority, required String why, required bool pregnancyChecked}) async {
    final body = {'service_id': serviceId, 'priority': priority, 'clinical_indication': why.trim(), 'pregnancy_checked': pregnancyChecked};
    return Imaging(_map((await switch (place) {
      ImagingForVisit(:final id) => api.post('imaging-requests', body: {...body, 'patient_id': patientId, 'encounter_id': id}),
      ImagingForStay(:final id) => api.post('admissions/$id/imaging-requests', body: body),
    })['data']));
  }

  Future<void> book(String id, DateTime at) => api.post('imaging-requests/$id/schedule', body: {'scheduled_at': serverTime(at)});
  Future<void> cancel(String id, String reason) => api.post('imaging-requests/$id/cancel', body: {'reason': reason});
  Future<void> start(String id, {String notes = ''}) => api.post('imaging-requests/$id/start-study', body: {if (notes.trim().isNotEmpty) 'technique_notes': notes.trim()});
  Future<void> finish(String studyId) => api.post('imaging-studies/$studyId/complete');

  Future<void> attach(String studyId, String name, Uint8List bytes) => api.upload('imaging-studies/$studyId/files', name: name, bytes: bytes);
  Future<void> takeBack(String fileId, String reason) => api.delete('imaging-files/$fileId', body: {'reason': reason});
  Future<Uint8List> picture(String fileId) => api.file('imaging-files/$fileId');

  Future<ImagingReportText> write(String studyId, {required String findings, required String impression}) async => _report(await api.post('imaging-studies/$studyId/report', body: _words(findings, impression)));
  Future<ImagingReportText> change(String reportId, {required int from, required String findings, required String impression}) async =>
      _report(await api.post('imaging-reports/$reportId/versions', body: {..._words(findings, impression), 'base_version_no': from}));
  Future<void> sign(String reportId) => api.post('imaging-reports/$reportId/finalise');
  Future<void> correct(String reportId, {required String findings, required String impression, required String reason}) => api.post('imaging-reports/$reportId/amend', body: {..._words(findings, impression), 'reason': reason.trim()});

  static Map<String, String> _words(String findings, String impression) => {'findings': findings.trim(), 'impression': impression.trim()};
  static ImagingReportText _report(Map<String, dynamic> res) => ImagingReportText(_map(res['data']));
}

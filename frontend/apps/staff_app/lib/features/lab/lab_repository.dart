import '../../core/api_client.dart';

String labStatusText(String s) => switch (s) {
      'ordered' => 'Ordered',
      'collected' => 'Sample collected',
      'in_progress' => 'In the laboratory',
      'completed' => 'Results ready',
      'cancelled' => 'Cancelled',
      _ => s,
    };

String priorityText(String p) => switch (p) { 'stat' => 'STAT (immediately)', 'urgent' => 'Urgent', 'routine' => 'Routine', _ => p };

class LabRequestSummary {
  LabRequestSummary({required this.id, required this.priority, required this.status, this.createdAt, this.number, this.patientName, this.mrn});

  factory LabRequestSummary.fromJson(Map<String, dynamic> j) {
    final p = j['patient'] is Map ? j['patient'] as Map : const {};
    return LabRequestSummary(
      id: j['id'] as String,
      priority: (j['priority'] ?? 'routine') as String,
      status: (j['status'] ?? '') as String,
      createdAt: DateTime.tryParse('${j['created_at'] ?? ''}')?.toLocal(),
      number: j['request_number'] as String?,
      patientName: p['name'] as String?,
      mrn: p['mrn'] as String?,
    );
  }

  final String id;
  final String? number, patientName, mrn;
  final String priority;
  final String status;
  final DateTime? createdAt;
}

/// A dangerous value the laboratory found. Until a second scientist has verified it, clinicians are told that it exists but not what it is.
class CriticalResult {
  CriticalResult({required this.id, required this.patientId, required this.summary, required this.unverified, this.patientName, this.mrn, this.createdAt});

  factory CriticalResult.fromJson(Map<String, dynamic> j) {
    final p = j['patient'] is Map ? j['patient'] as Map : const {};
    return CriticalResult(
      id: '${j['id']}',
      patientId: '${j['patient_id']}',
      summary: '${j['summary'] ?? ''}'.replaceAll('critical_', 'critically '),
      unverified: j['pending_verification'] == true,
      patientName: p['name'] as String?,
      mrn: p['mrn'] as String?,
      createdAt: DateTime.tryParse('${j['created_at'] ?? ''}')?.toLocal(),
    );
  }

  final String id, patientId, summary;
  final bool unverified;
  final String? patientName, mrn;
  final DateTime? createdAt;
}

class LabResultRow {
  LabResultRow({required this.parameter, required this.value, this.unit, this.flag, this.reference});

  factory LabResultRow.fromJson(Map<String, dynamic> j) => LabResultRow(
        parameter: (j['parameter'] ?? '') as String,
        value: '${j['value'] ?? ''}',
        unit: j['unit'] as String?,
        flag: j['flag'] as String?,
        reference: j['reference'] as String?,
      );

  final String parameter;
  final String value;
  final String? unit;
  final String? flag;          // normal, low, high, critical_low, critical_high, abnormal or unflagged
  final String? reference;

  String get _flag => (flag ?? '').toLowerCase();

  /// Anything other than normal deserves the eye. "unflagged" is what the server sends when it has no reference range to compare with: that is not a
  /// finding, so it is said in words ([unchecked]) and not marked.
  bool get abnormal => !const ['', 'normal', 'n', 'unflagged'].contains(_flag);
  bool get critical => _flag.startsWith('critical');
  bool get unchecked => _flag == 'unflagged';

  /// The flag as words. One this app does not know is shown as it was sent.
  String get flagText => switch (_flag) { 'h' || 'high' => 'High', 'l' || 'low' => 'Low', 'critical_high' => 'Critically high', 'critical_low' => 'Critically low', 'abnormal' || 'a' => 'Abnormal', _ => flag ?? '' };
  String get withUnit => (unit ?? '').isEmpty ? value : '$value $unit';
}

class LabTestResult {
  LabTestResult({required this.test, required this.results, this.itemId, this.releasedAt, this.culture});

  /// What grew in a culture, and which medicines work against it. Such a test has no values in [results].
  final LabCulture? culture;

  final String? itemId;

  /// When a clinician let the patient see this result in their own app; null while they cannot.
  final DateTime? releasedAt;
  final String test;
  final List<LabResultRow> results;
}

/// The verified-results report: only tests a scientist has verified are in it.
class LabCulture {
  LabCulture({this.growth = '', this.gramStain = '', this.comment = '', this.isolates = const []});

  static LabCulture? from(Object? j) => j is! Map
      ? null
      : LabCulture(
          growth: '${j['growth'] ?? ''}',
          gramStain: '${j['gram_stain'] ?? ''}',
          comment: '${j['comment'] ?? ''}',
          isolates: [
            for (final i in (j['isolates'] as List? ?? const []).cast<Map>())
              (
                organism: '${i['organism'] ?? ''}',
                count: '${i['colony_count'] ?? ''}',
                medicines: [for (final s in (i['susceptibilities'] as List? ?? const []).cast<Map>()) (name: '${s['antibiotic'] ?? ''}', answer: '${s['interpretation'] ?? ''}')],
              ),
          ],
        );

  final String growth, gramStain, comment;
  final List<({String organism, String count, List<({String name, String answer})> medicines})> isolates;
}

class LabReport {
  LabReport({required this.requestId, required this.status, required this.complete, required this.tests, this.number = '', this.patient = const {}, this.pending = const []});

  factory LabReport.fromJson(Map<String, dynamic> j) => LabReport(
        requestId: (j['request_id'] ?? '') as String,
        status: (j['status'] ?? '') as String,
        complete: j['complete'] == true,
        number: '${j['number'] ?? ''}',
        patient: {for (final e in ((j['patient'] as Map?) ?? const {}).entries) if (e.value != null) '${e.key}': '${e.value}'},
        pending: [for (final t in (j['pending_tests'] as List? ?? const [])) '$t'],
        tests: [
          for (final t in (j['tests'] as List? ?? const []))
            LabTestResult(
              test: ((t as Map)['test'] ?? '') as String,
              itemId: t['item_id'] as String?,
              culture: LabCulture.from(t['microbiology']),
              releasedAt: DateTime.tryParse('${t['released_at'] ?? ''}')?.toLocal(),
              results: [for (final r in (t['results'] as List? ?? const [])) LabResultRow.fromJson(Map<String, dynamic>.from(r as Map))],
            ),
        ],
      );

  final String requestId;
  final String status;
  final bool complete;
  final List<LabTestResult> tests;
  final String number;

  /// name, mrn, date_of_birth, sex: whose results these are.
  final Map<String, String> patient;

  /// The names of the tests that are not verified yet.
  final List<String> pending;
}

class LabRepository {
  LabRepository(this.api);

  final ApiClient api;

  Future<List<LabRequestSummary>> forPatient(String patientId) async {
    final res = await api.get('lab-requests', query: {'patient_id': patientId});
    final list = [for (final r in (res['data'] as List? ?? const [])) LabRequestSummary.fromJson(Map<String, dynamic>.from(r as Map))];
    list.sort((a, b) => (b.createdAt ?? DateTime(0)).compareTo(a.createdAt ?? DateTime(0)));      // newest first (the server orders by urgency)
    return list;
  }

  /// Lets the patient see this result in their app. The optional message is shown with it.
  Future<void> release(String itemId, String? message) => api.post('lab-request-items/$itemId/release', body: {if (message != null && message.isNotEmpty) 'message': message});

  /// Dangerous values nobody has acknowledged yet, oldest first.
  Future<List<CriticalResult>> criticalResults() async => [for (final r in ((await api.get('critical-results'))['data'] as List? ?? const [])) CriticalResult.fromJson(Map<String, dynamic>.from(r as Map))];

  Future<void> acknowledge(String alertId, String note) => api.post('critical-results/$alertId/acknowledge', body: {'note': note});

  /// The laboratory's own list for every patient, most urgent first. [more] is true when the server has further pages.
  Future<({List<LabRequestSummary> rows, bool more})> worklist({String? status, bool overdue = false}) async {
    final res = await api.get('lab-requests', query: {if (status != null) 'status': status, if (overdue) 'overdue': '1'});
    return (rows: [for (final r in (res['data'] as List? ?? const [])) LabRequestSummary.fromJson(Map<String, dynamic>.from(r as Map))], more: res['next_cursor'] != null);
  }

  Future<LabReport> report(String requestId) async => LabReport.fromJson(Map<String, dynamic>.from((await api.get('lab-requests/$requestId/report'))['data'] as Map));
}

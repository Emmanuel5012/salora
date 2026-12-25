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
  LabRequestSummary({required this.id, required this.priority, required this.status, this.createdAt});

  factory LabRequestSummary.fromJson(Map<String, dynamic> j) =>
      LabRequestSummary(id: j['id'] as String, priority: (j['priority'] ?? 'routine') as String, status: (j['status'] ?? '') as String, createdAt: DateTime.tryParse('${j['created_at'] ?? ''}')?.toLocal());

  final String id;
  final String priority;
  final String status;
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
  final String? flag;          // for example "H", "L", "critical_high": shown as the server sends it
  final String? reference;

  /// Anything other than normal deserves the eye.
  bool get abnormal => flag != null && flag!.isNotEmpty && flag!.toLowerCase() != 'normal' && flag != 'N';
}

class LabTestResult {
  LabTestResult({required this.test, required this.results, this.itemId, this.releasedAt});

  final String? itemId;

  /// When a clinician let the patient see this result in their own app; null while they cannot.
  final DateTime? releasedAt;
  final String test;
  final List<LabResultRow> results;
}

/// The verified-results report: only tests a scientist has verified are in it.
class LabReport {
  LabReport({required this.requestId, required this.status, required this.complete, required this.tests});

  factory LabReport.fromJson(Map<String, dynamic> j) => LabReport(
        requestId: (j['request_id'] ?? '') as String,
        status: (j['status'] ?? '') as String,
        complete: j['complete'] == true,
        tests: [
          for (final t in (j['tests'] as List? ?? const []))
            LabTestResult(
              test: ((t as Map)['test'] ?? '') as String,
              itemId: t['item_id'] as String?,
              releasedAt: DateTime.tryParse('${t['released_at'] ?? ''}')?.toLocal(),
              results: [for (final r in (t['results'] as List? ?? const [])) LabResultRow.fromJson(Map<String, dynamic>.from(r as Map))],
            ),
        ],
      );

  final String requestId;
  final String status;
  final bool complete;
  final List<LabTestResult> tests;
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

  Future<LabReport> report(String requestId) async => LabReport.fromJson(Map<String, dynamic>.from((await api.get('lab-requests/$requestId/report'))['data'] as Map));
}

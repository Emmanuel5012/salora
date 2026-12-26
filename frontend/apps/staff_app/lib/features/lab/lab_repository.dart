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

/// A step of the work in the laboratory, as something still to do.
String labStepText(String step) => switch (step) {
      'collect' => 'Sample to collect',
      'receive' => 'Sample to receive',
      'enter' => 'Results to enter',
      'verify' => 'Results to verify',
      _ => step,
    };

List<String> _words(Object? list) => [for (final w in (list as List? ?? const [])) '$w'];
DateTime? _time(Object? t) => DateTime.tryParse('${t ?? ''}')?.toLocal();
List<Map<String, dynamic>> _maps(Object? list) => [for (final m in (list as List? ?? const [])) Map<String, dynamic>.from(m as Map)];

class LabRequestSummary {
  LabRequestSummary({required this.id, required this.priority, required this.status, this.createdAt, this.number, this.patientName, this.mrn, this.tests = const [], this.overdue = false, this.needs = const []});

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
      tests: _words(j['tests']),
      overdue: j['overdue'] == true,
      needs: _words(j['needs']),
    );
  }

  final String id;
  final String? number, patientName, mrn;

  /// The names of the tests asked for.
  final List<String> tests;

  /// What it is waiting for: collect, receive, enter, verify (see [labStepText]). One request can wait for several at once.
  final List<String> needs;

  /// A test has no verified result past the time it was promised.
  final bool overdue;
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
  LabResultRow({required this.parameter, required this.value, this.unit, this.flag, this.reference, this.id = '', this.comment = '', this.correctionReason = '', this.changed = false, this.previous, this.changePercent});

  factory LabResultRow.fromJson(Map<String, dynamic> j) => LabResultRow(
        parameter: (j['parameter'] ?? '') as String,
        value: '${j['value'] ?? ''}',
        unit: j['unit'] as String?,
        flag: j['flag'] as String?,
        reference: j['reference'] as String?,
        id: '${j['id'] ?? ''}',
        comment: '${j['comment'] ?? ''}',
        correctionReason: '${j['correction_reason'] ?? ''}',
        changed: j['delta_flag'] == true,
        previous: num.tryParse('${j['delta_previous']}'),
        changePercent: num.tryParse('${j['delta_change_percent']}'),
      );

  final String id, comment;

  /// Why it replaced an earlier value; empty for a first value.
  final String correctionReason;

  /// It differs from the same patient's last verified value by more than the laboratory's own limit.
  final bool changed;
  final num? previous, changePercent;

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

/// Something a test measures, and what its result may be.
class LabParameter {
  LabParameter({required this.id, required this.name, this.unit = '', this.type = 'numeric', this.options = const [], this.qcProblem});

  factory LabParameter.fromJson(Map<String, dynamic> j) => LabParameter(id: '${j['id']}', name: '${j['name'] ?? ''}', unit: '${j['unit'] ?? ''}', type: '${j['result_type'] ?? 'numeric'}', options: _words(j['options']), qcProblem: j['qc_problem'] as String?);

  final String id, name, unit;

  /// numeric, option (one of [options]) or text.
  final String type;
  final List<String> options;

  /// For the label of a field, where the unit has to be seen before anything is typed.
  String get withUnit => unit.isEmpty ? name : '$name ($unit)';

  /// Why no patient result may be reported for it now; null when its quality control is in order.
  final String? qcProblem;
}

class LabSample {
  LabSample({required this.id, required this.number, required this.specimen, required this.status, this.collectedAt, this.receivedAt, this.rejectedBecause = ''});

  factory LabSample.fromJson(Map<String, dynamic> j) => LabSample(
        id: '${j['id']}',
        number: '${j['accession_number'] ?? ''}',
        specimen: '${j['specimen_type'] ?? ''}',
        status: '${j['status'] ?? ''}',
        collectedAt: _time(j['collected_at']),
        receivedAt: _time(j['received_at']),
        rejectedBecause: '${j['rejection_reason'] ?? ''}',
      );

  /// The number written on the tube.
  final String number;
  final String id, specimen, status, rejectedBecause;
  final DateTime? collectedAt, receivedAt;
}

/// One test of a request, with what the bench needs to do next.
class LabItem {
  LabItem({
    required this.id,
    required this.test,
    required this.status,
    this.kind = 'standard',
    this.specimen = '',
    this.container = '',
    this.instructions = '',
    this.dueAt,
    this.overdue = false,
    this.cancelReason = '',
    this.results = const [],
    this.culture,
    this.parameters = const [],
    this.sentBackBecause,
    this.needsSomeoneElse = false,
  });

  factory LabItem.fromJson(Map<String, dynamic> j) => LabItem(
        id: '${j['id']}',
        test: '${j['test'] ?? ''}',
        status: '${j['status'] ?? ''}',
        kind: '${j['kind'] ?? 'standard'}',
        specimen: '${j['specimen_type'] ?? ''}',
        container: '${j['container'] ?? ''}',
        instructions: '${j['collection_instructions'] ?? ''}',
        dueAt: _time(j['due_at']),
        overdue: j['overdue'] == true,
        cancelReason: '${j['cancel_reason'] ?? ''}',
        results: [for (final r in _maps(j['results'])) LabResultRow.fromJson(r)],
        culture: LabCulture.from(j['microbiology']),
        parameters: [for (final p in _maps(j['parameters'])) LabParameter.fromJson(p)],
        sentBackBecause: j['sent_back_because'] as String?,
        needsSomeoneElse: j['second_person_needed'] == true,
      );

  /// pending, resulted (waiting to be verified), verified or cancelled.
  final String status;
  final String id, test, kind, specimen, container, instructions, cancelReason;
  final DateTime? dueAt;
  final bool overdue;
  final List<LabResultRow> results;
  final LabCulture? culture;
  final List<LabParameter> parameters;

  /// Why whoever checked the last values did not accept them.
  final String? sentBackBecause;

  /// This person entered the values, so someone else has to verify them.
  final bool needsSomeoneElse;

  bool get isCulture => kind == 'microbiology';
}

/// A laboratory request as the people who work on it see it.
class LabRequestDetail {
  LabRequestDetail({required this.id, required this.number, required this.status, required this.priority, required this.facilityId, this.patient = const {}, this.orderedBy = '', this.notes = '', this.cancelReason = '', this.createdAt, this.needs = const [], this.items = const [], this.samples = const []});

  factory LabRequestDetail.fromJson(Map<String, dynamic> j) => LabRequestDetail(
        id: '${j['id']}',
        number: '${j['request_number'] ?? ''}',
        status: '${j['status'] ?? ''}',
        priority: '${j['priority'] ?? 'routine'}',
        facilityId: '${j['facility_id'] ?? ''}',
        patient: {for (final e in ((j['patient'] as Map?) ?? const {}).entries) if (e.value != null) '${e.key}': '${e.value}'},
        orderedBy: '${j['ordered_by_name'] ?? ''}',
        notes: '${j['clinical_notes'] ?? ''}',
        cancelReason: '${j['cancel_reason'] ?? ''}',
        createdAt: _time(j['created_at']),
        needs: _words(j['needs']),
        items: [for (final i in _maps(j['items'])) LabItem.fromJson(i)],
        samples: [for (final s in _maps(j['samples'])) LabSample.fromJson(s)],
      );

  final String id, number, status, priority, facilityId, orderedBy, notes, cancelReason;

  /// name, mrn, date_of_birth, sex; empty for someone who may not see patients.
  final Map<String, String> patient;
  final DateTime? createdAt;
  final List<String> needs;
  final List<LabItem> items;
  final List<LabSample> samples;

  /// The newest sample a test can be done on; a rejected one does not count.
  LabSample? sampleFor(LabItem i) => samples.where((s) => s.specimen == i.specimen && !const ['rejected', 'disposed'].contains(s.status)).lastOrNull;

  /// The tests still without a usable sample.
  List<LabItem> get toCollect => [for (final i in items) if (i.status == 'pending' && sampleFor(i) == null) i];
}

/// A check of the laboratory's own method with a control whose answer is known. Patient results wait for one that passed.
class LabQcRun {
  LabQcRun({required this.id, required this.parameter, required this.passed, this.unit = '', this.type = 'numeric', this.level = '', this.lot = '', this.measured = '', this.low = '', this.high = '', this.by = '', this.at});

  factory LabQcRun.fromJson(Map<String, dynamic> j) => LabQcRun(
        id: '${j['id']}',
        parameter: '${j['parameter'] ?? 'Unknown'}',
        passed: j['outcome'] == 'pass',
        unit: '${j['unit'] ?? ''}',
        type: '${j['result_type'] ?? 'numeric'}',
        level: '${j['level'] ?? ''}',
        lot: '${j['lot_number'] ?? ''}',
        measured: _number(j['measured_value']),
        low: _number(j['acceptable_low']),
        high: _number(j['acceptable_high']),
        by: '${j['performed_by_name'] ?? ''}',
        at: _time(j['performed_at']),
      );

  /// 13.5000 is stored; 13.5 is what was typed.
  static String _number(Object? v) {
    final n = num.tryParse('${v ?? ''}');
    return n == null ? '' : n == n.roundToDouble() ? '${n.round()}' : '${n.toDouble()}';
  }

  final String id, parameter, unit, type, level, lot, measured, low, high, by;
  final bool passed;
  final DateTime? at;
}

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

/// The verified-results report: only tests a scientist has verified are in it.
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

  /// The laboratory's own list for every patient, most urgent first. [needs] is one step of the work, or 'open' for everything unfinished; [find] is the
  /// number on a request or a tube. [next] in the answer fetches the page after it, and [counts] says how much waits at each step.
  Future<({List<LabRequestSummary> rows, String? next, Map<String, int> counts})> worklist({String? needs, bool overdue = false, String? find, String? page, bool counts = false}) async {
    final res = await api.get('lab-requests', query: {if (needs != null) 'needs': needs, if (overdue) 'overdue': '1', if (find != null) 'q': find, if (page != null) 'cursor': page, if (counts) 'counts': '1'});
    return (
      rows: [for (final r in _maps(res['data'])) LabRequestSummary.fromJson(r)],
      next: res['next_cursor'] as String?,
      counts: {for (final e in ((res['counts'] as Map?) ?? const {}).entries) '${e.key}': (e.value as num).toInt()},
    );
  }

  Future<LabRequestDetail> request(String id) async => LabRequestDetail.fromJson(Map<String, dynamic>.from((await api.get('lab-requests/$id'))['data'] as Map));

  /// Records that every sample still missing was taken. The answer holds the numbers to write on the tubes.
  Future<List<LabSample>> collect(String requestId) async => [for (final s in _maps((await api.post('lab-requests/$requestId/samples'))['data'])) LabSample.fromJson(s)];

  Future<void> receive(String sampleId) => api.post('lab-samples/$sampleId/receive');
  Future<void> rejectSample(String sampleId, String reason) => api.post('lab-samples/$sampleId/reject', body: {'reason': reason});

  /// Saves every value of a test. The answer says how each compares with the laboratory's own range.
  Future<List<LabResultRow>> enter(String itemId, List<({String parameter, String value, String comment})> values) async => [
        for (final r in _maps((await api.post('lab-request-items/$itemId/results', body: {'results': [for (final v in values) {'parameter_id': v.parameter, 'value': v.value, if (v.comment.isNotEmpty) 'comment': v.comment}]}))['data'])) LabResultRow.fromJson(r),
      ];

  Future<void> enterCulture(String itemId, Map<String, dynamic> report) => api.post('lab-request-items/$itemId/microbiology', body: report);

  /// [changeReviewed] says that a value far from the patient's last one was looked at. The server refuses to approve it otherwise.
  Future<void> approve(String itemId, {bool changeReviewed = false}) => api.post('lab-request-items/$itemId/verify', body: {'outcome': 'approved', if (changeReviewed) 'delta_reviewed': true});
  Future<void> sendBack(String itemId, String reason) => api.post('lab-request-items/$itemId/verify', body: {'outcome': 'rejected', 'comment': reason});
  Future<void> correct(String resultId, String value, String reason) => api.post('lab-results/$resultId/correct', body: {'value': value, 'reason': reason});
  Future<void> cancelTest(String itemId, String reason) => api.post('lab-request-items/$itemId/cancel', body: {'reason': reason});

  Future<List<LabQcRun>> qcRuns() async => [for (final r in _maps((await api.get('lab-quality-controls'))['data'])) LabQcRun.fromJson(r)];

  /// True when the control was inside its limits.
  Future<bool> recordQc({required String facilityId, required String parameterId, required String level, required num measured, required num low, required num high, String lot = ''}) async =>
      (await api.post('lab-quality-controls', body: {'facility_id': facilityId, 'parameter_id': parameterId, 'level': level, 'measured_value': measured, 'acceptable_low': low, 'acceptable_high': high, if (lot.isNotEmpty) 'lot_number': lot}))['data']['outcome'] == 'pass';

  /// Everything the laboratory measures, by test.
  Future<List<({String test, List<LabParameter> parameters})>> catalogue() async => [
        for (final t in _maps((await api.get('lab-tests'))['data']))
          (test: '${t['name'] ?? ''}', parameters: [for (final p in _maps(t['parameters'])) LabParameter.fromJson(p)]),
      ];

  Future<LabReport> report(String requestId) async => LabReport.fromJson(Map<String, dynamic>.from((await api.get('lab-requests/$requestId/report'))['data'] as Map));
}

import 'dart:typed_data';

import '../../core/api_client.dart';
import '../../core/session.dart';
import '../appointments/appointment_repository.dart' show serverTime;
import '../staff/staff_repository.dart' show dayOf, isoDay, plusDays;

/// The reports there are, with the name the server has for each. The books are put together from what the ledger answers.
List<(String, String, String)> reportParts(Session s) => [
      if (s.can('reports.view')) ...[('activity', 'Activity', 'operations'), ('care', 'Care', 'clinical')],
      if (s.can('finance.reports')) ...[('money', 'Money', 'finance'), ('books', 'Books', '')],
    ];

bool seesReports(Session s) => reportParts(s).isNotEmpty;

const reportPeriods = [('week', 'Last 7 days'), ('days30', 'Last 30 days'), ('month', 'This month'), ('before', 'Last month'), ('own', 'Other dates')];

/// The first and the last day of a period, both counted.
(DateTime, DateTime) periodDays(String id, DateTime now) {
  final today = dayOf(now);
  return switch (id) {
    'week' => (plusDays(today, -6), today),
    'month' => (DateTime(today.year, today.month), today),
    'before' => (DateTime(today.year, today.month - 1), DateTime(today.year, today.month, 0)),
    _ => (plusDays(today, -29), today),
  };
}

const _months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

String monthName(DateTime d) => _months[d.month - 1];

/// "27 Nov", and the year when it is not this one.
String dayName(DateTime d, DateTime now) => '${d.day} ${_months[d.month - 1]}${d.year == now.year ? '' : ' ${d.year}'}';
String spanName(DateTime from, DateTime to, DateTime now) => from == to ? dayName(from, now) : '${dayName(from, from.year == to.year ? to : now)} to ${dayName(to, now)}';

String visitKind(String t) => switch (t) { 'outpatient' => 'Outpatient', 'inpatient' => 'Inpatient', 'emergency' => 'Emergency', 'telemedicine' => 'Telemedicine', _ => t };
String prescriptionState(String s) => switch (s) { 'issued' => 'Waiting for the pharmacy', 'verified' => 'Checked by the pharmacy', 'completed' => 'Given out', 'rejected' => 'Sent back to the doctor', 'cancelled' => 'Cancelled', _ => s };
String referralState(String s) => switch (s) { 'issued' => 'Not answered yet', 'accepted' => 'Accepted', 'completed' => 'Completed', 'cancelled' => 'Cancelled', _ => s };
String operationState(String s) => switch (s) { 'scheduled' => 'Planned', 'in_progress' => 'Under way', 'completed' => 'Completed', 'cancelled' => 'Cancelled', _ => s };
String claimState(String s) =>
    switch (s) { 'draft' => 'Not sent yet', 'submitted' => 'Sent, not answered', 'adjudicated' => 'Approved, not paid', 'settled' => 'Paid', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled', _ => s };
String serviceKind(String c) =>
    switch (c) { 'consultation' => 'Consultations', 'lab' => 'Laboratory', 'imaging' => 'X-ray and scans', 'pharmacy' => 'Medicines', 'procedure' => 'Procedures', 'bed' => 'Bed and stay', 'other' => 'Other', _ => c };

Map<String, dynamic> _map(Object? v) => v is Map ? Map<String, dynamic>.from(v) : const {};
List<Map<String, dynamic>> _maps(Object? v) => [for (final x in (v as List? ?? const [])) _map(x)];
num _num(Object? v) => v is num ? v : num.tryParse('$v') ?? 0;
DateTime _day(Object? v) => DateTime.tryParse('$v') ?? DateTime(2000);

/// Some days of a period (or one), and what was counted in them.
class Step {
  Step(Map<String, dynamic> j)
      : from = _day(j['from']),
        to = _day(j['to']),
        _j = j;

  final DateTime from, to;
  final Map<String, dynamic> _j;

  num operator [](String key) => _num(_j[key]);
}

/// What the server answered. A figure is only shown when it is in the answer, so nothing here fills a gap with a zero of its own.
class Report {
  Report(this._j);

  final Map<String, dynamic> _j;

  late final DateTime from = _day(_map(_j['period'])['from']), to = _day(_map(_j['period'])['to']);
  late final DateTime beforeFrom = _day(_map(_j['previous'])['from']), beforeTo = _day(_map(_j['previous'])['to']);
  late final List<Step> steps = [for (final s in _maps(_j['over_time'])) Step(s)];

  Map<String, dynamic> part(String key) => _map(_j[key]);
  num total(String key) => steps.fold<num>(0, (n, s) => n + s[key]);
  num before(String key) => _num(_map(_j['previous'])[key]);
  int amount(String key) => _num(_j[key]).round();
  List<Map<String, dynamic>> lines(String key, {String? inside}) => _maps((inside == null ? _j : part(inside))[key]);

  /// The lines of one table as words and numbers, the most first.
  List<(String, num)> rows(String key, String name, String Function(String) say, {String? inside, String count = 'count'}) {
    final all = <String, num>{};
    for (final x in lines(key, inside: inside)) {
      all.update(say('${x[name] ?? ''}'), (n) => n + _num(x[count]), ifAbsent: () => _num(x[count]));
    }
    return [for (final e in all.entries) (e.key, e.value)]..sort((a, b) => b.$2.compareTo(a.$2));
  }
}

typedef LedgerLine = ({String code, String name, int debit, int credit});

/// What patients owe now, the ledger of the period, and whether the two agree. [check] is null for someone who sees only a part of the hospital.
class Books {
  const Books({required this.from, required this.to, required this.invoices, required this.owed, required this.ages, required this.ledger, required this.debit, required this.credit, required this.check});

  final DateTime from, to;
  final int invoices, owed, debit, credit;
  final List<(String, int)> ages;
  final List<LedgerLine> ledger;
  final Map<String, dynamic>? check;

  bool get agree => check?['ok'] == true;
}

class ReportRepository {
  ReportRepository(this.api);

  final ApiClient api;

  Map<String, String> _query(DateTime from, DateTime to, String? facilityId) => {'from': isoDay(from), 'to': isoDay(to), if (facilityId != null) 'facility_id': facilityId};

  Future<Report> report(String name, DateTime from, DateTime to, {String? facilityId}) async => Report(_map((await api.get('reports/$name', query: _query(from, to, facilityId)))['data']));

  /// The same numbers as a file for a spreadsheet program.
  Future<Uint8List> sheet(String name, DateTime from, DateTime to, {String? facilityId}) => api.file('reports/$name?${Uri(queryParameters: {..._query(from, to, facilityId), 'format': 'csv'}).query}');

  Future<Books> books(DateTime from, DateTime to) async {
    final owed = _map((await api.get('finance/receivables-aging'))['data']);
    final trial = await api.get('finance/trial-balance', query: {'from': serverTime(from), 'to': serverTime(plusDays(to, 1).subtract(const Duration(seconds: 1)))});
    Map<String, dynamic>? check;
    try {
      check = _map((await api.get('finance/reconcile'))['data']);
    } on ApiException catch (e) {
      // Only the whole hospital can be compared with its ledger. Someone who sees one place of it is refused, and that is no fault.
      if (e.status != 403) rethrow;
    }
    final ages = _map(owed['buckets_minor']);
    return Books(
      from: from,
      to: to,
      invoices: _num(owed['invoices']).round(),
      owed: _num(owed['total_minor']).round(),
      ages: [for (final (key, word) in const [('0-30', 'Up to 30 days'), ('31-60', '31 to 60 days'), ('61-90', '61 to 90 days'), ('90+', 'More than 90 days')]) (word, _num(ages[key]).round())],
      ledger: [for (final l in _maps(trial['data'])) (code: '${l['code']}', name: '${l['name']}', debit: _num(l['debit_minor']).round(), credit: _num(l['credit_minor']).round())],
      debit: _num(_map(trial['totals'])['debit_minor']).round(),
      credit: _num(_map(trial['totals'])['credit_minor']).round(),
      check: check,
    );
  }
}

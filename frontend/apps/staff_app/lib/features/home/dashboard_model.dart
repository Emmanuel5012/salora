import 'package:flutter/foundation.dart';

import '../../core/api_client.dart';
import '../../core/session.dart';
import '../appointments/appointment_repository.dart';
import '../billing/billing_repository.dart';
import '../lab/lab_repository.dart';
import '../pharmacy/pharmacy_repository.dart';
import '../queues/queue_repository.dart';

/// One question the dashboard asks the server. It is only asked when the person may know the answer, and an answer that did not come is never shown as
/// a zero.
class Part<T> {
  Part(this.allowed, this._ask, {this.once = false});

  final bool allowed;
  final Future<T> Function() _ask;

  /// Asked when the dashboard opens and when someone presses refresh, but not each time they come back to it. Each look at a report is written to
  /// the hospital's audit log.
  final bool once;

  T? value;
  Object? error;

  /// The server says this person or this hospital does not have it (for example a module that is switched off).
  bool off = false;

  bool get shown => allowed && !off;

  Future<void> _load(VoidCallback done) async {
    try {
      value = await _ask();
      error = null;
      off = false;
    } on ApiException catch (e) {
      e.isForbidden || e.isNotFound ? off = true : error = e;
    } catch (e) {
      error = e;
    }
    done();
  }
}

typedef QueueState = ({QueueInfo queue, List<QueueEntryInfo> entries});
typedef WardBeds = ({String name, int occupied, int free, int other});
typedef EmergencyState = ({int waitingTriage, int waiting, int inTreatment, Map<String, int> byColour});
typedef StockItem = ({String name, String onHand, String level, String unit});
typedef Owed = ({List<InvoiceRow> rows, int minor});
typedef LabWork = ({List<LabRequestSummary> rows, bool more, int overdue});

class DashboardModel extends ChangeNotifier {
  DashboardModel(this.session, {DateTime Function()? now}) : _now = now ?? DateTime.now;

  final Session session;
  final DateTime Function() _now;
  bool _gone = false;

  ApiClient get _api => session.api;
  bool _can(String p) => session.can(p);

  late final appointments = Part(_can('appointments.view'), () => AppointmentRepository(_api).forDay(_now()));
  late final queues = Part<List<QueueState>>(_can('appointments.view'), _queues);
  late final critical = Part(_can('critical-results.acknowledge'), () => LabRepository(_api).criticalResults());
  late final prescriptions = Part(_can('prescriptions.dispense'), () => PharmacyRepository(_api).queue());
  late final owed = Part<Owed>(_can('billing.view'), () async {
    final rows = await BillingRepository(_api).invoices(filter: 'unpaid');
    return (rows: rows, minor: rows.fold(0, (s, r) => s + r.balanceMinor));
  });
  late final lab = Part<LabWork>(_can('lab-results.enter'), _lab);
  late final beds = Part<List<WardBeds>>(['admissions.manage', 'encounters.manage', 'nursing.manage', 'facilities.manage'].any(_can), _beds);
  late final emergency = Part<EmergencyState>(_can('emergency.manage'), _emergency);
  late final lowStock = Part<List<StockItem>>(_can('inventory.view'), _lowStock);
  late final expiring = Part<({int soon, int expired})>(_can('inventory.view'), () async {
    final rows = _rows(await _api.get('inventory/expiring', query: {'days': '90'}));
    return (soon: rows.where((r) => r['expired'] != true).length, expired: rows.where((r) => r['expired'] == true).length);
  });
  late final taken = Part<List<(String, int)>>(_can('finance.reports'), () async {
    final t = _now(), start = DateTime(t.year, t.month, t.day);
    return [for (final r in _rows(await _api.get('finance/collections', query: {'from': serverTime(start)}))) ('${r['method']}', _int(r['total_minor']))];
  });
  late final overview = Part<Map<String, dynamic>>(_can('reports.view'), () async => Map<String, dynamic>.from((await _api.get('reports/operations'))['data'] as Map), once: true);

  late final List<Part<Object?>> _all = [appointments, queues, critical, prescriptions, owed, lab, beds, emergency, lowStock, expiring, taken, overview];

  bool get hasAny => _all.any((p) => p.shown);

  /// [again] is true when the person comes back to the dashboard: the reports are then left as they are.
  Future<void> load({bool again = false}) => Future.wait([for (final p in _all) if (p.allowed && !(again && p.once && p.value != null)) p._load(_changed)]);

  void _changed() {
    if (!_gone) notifyListeners();
  }

  @override
  void dispose() {
    _gone = true;
    super.dispose();
  }

  Future<List<QueueState>> _queues() async {
    final repo = QueueRepository(_api);
    final open = (await repo.queues()).where((q) => q.status == 'open').take(12).toList();
    return Future.wait([for (final q in open) repo.board(q.id).then((b) => (queue: q, entries: b.entries))]);
  }

  Future<LabWork> _lab() async {
    final repo = LabRepository(_api);
    final open = await Future.wait([for (final s in const ['ordered', 'collected', 'in_progress']) repo.worklist(status: s)]);
    final late = await repo.worklist(overdue: true);
    int rank(LabRequestSummary r) => switch (r.priority) { 'stat' => 0, 'urgent' => 1, _ => 2 };
    final rows = [for (final o in open) ...o.rows]..sort((a, b) => rank(a) != rank(b) ? rank(a) - rank(b) : (a.createdAt ?? DateTime(9999)).compareTo(b.createdAt ?? DateTime(9999)));
    return (rows: rows, more: open.any((o) => o.more), overdue: late.rows.length);
  }

  Future<List<WardBeds>> _beds() async {
    final answers = await Future.wait([_api.get('wards'), _api.get('admissions/occupancy')]);
    final by = answers[1]['data'] is Map ? answers[1]['data'] as Map : const {};       // no beds at all comes as an empty list
    return [
      for (final w in _rows(answers[0]))
        if (by[w['id']] is Map)
          (() {
            final s = {for (final e in (by[w['id']] as Map).entries) '${e.key}': _int(e.value)};
            final occupied = s['occupied'] ?? 0, free = s['available'] ?? 0;
            return (name: '${w['name'] ?? 'Ward'}', occupied: occupied, free: free, other: s.values.fold(0, (a, b) => a + b) - occupied - free);
          })(),
    ];
  }

  Future<EmergencyState> _emergency() async {
    final rows = _rows(await _api.get('emergency/board'));
    int count(String s) => rows.where((r) => r['status'] == s).length;
    return (
      waitingTriage: count('waiting_triage'),
      waiting: count('waiting'),
      inTreatment: count('in_treatment'),
      byColour: {
        for (final c in const ['red', 'orange', 'yellow', 'green', 'blue'])
          if (rows.any((r) => r['triage_category'] == c)) c: rows.where((r) => r['triage_category'] == c).length,
      },
    );
  }

  Future<List<StockItem>> _lowStock() async {
    final places = (await AppointmentRepository(_api).facilities()).take(6);
    final lists = await Future.wait([
      for (final f in places)
        _api.get('inventory/reorder-alerts', query: {'facility_id': f.id}).then(_rows, onError: (Object e) => e is ApiException && e.isNotFound ? const <Map<String, dynamic>>[] : throw e),
    ]);
    return [for (final l in lists) for (final r in l) (name: '${r['name']}', onHand: _plain(r['on_hand']), level: _plain(r['reorder_level']), unit: '${r['unit'] ?? ''}')];
  }
}

List<Map<String, dynamic>> _rows(Map<String, dynamic> res) => [for (final r in (res['data'] as List? ?? const [])) Map<String, dynamic>.from(r as Map)];

int _int(Object? v) => v is num ? v.round() : int.tryParse('${v ?? ''}') ?? 0;

/// "10.000" is written "10", "2.500" is written "2.5".
String _plain(Object? v) => '${v ?? ''}'.contains('.') ? '$v'.replaceFirst(RegExp(r'\.?0+$'), '') : '${v ?? ''}';

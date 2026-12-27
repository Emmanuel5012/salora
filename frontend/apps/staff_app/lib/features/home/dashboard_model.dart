import 'package:flutter/foundation.dart';

import '../../core/api_client.dart';
import '../../core/session.dart';
import '../appointments/appointment_repository.dart';
import '../appointments/online_booking_repository.dart';
import '../billing/billing_repository.dart';
import '../inventory/inventory_repository.dart';
import '../emergency/emergency_repository.dart';
import '../imaging/imaging_repository.dart';
import '../lab/lab_repository.dart';
import '../pharmacy/pharmacy_repository.dart';
import '../queues/queue_repository.dart';
import '../staff/staff_repository.dart';
import '../theatre/theatre_repository.dart';
import '../wards/ward_repository.dart';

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
typedef StockItem = ({String name, String onHand, String level, String unit});
typedef Owed = ({List<InvoiceRow> rows, int minor});
typedef LabWork = ({List<LabRequestSummary> rows, int open, int overdue});

class DashboardModel extends ChangeNotifier {
  DashboardModel(this.session, {DateTime Function()? now}) : _now = now ?? DateTime.now;

  final Session session;
  final DateTime Function() _now;
  bool _gone = false;

  ApiClient get _api => session.api;
  bool _can(String p) => session.can(p);

  late final appointments = Part(_can('appointments.view'), () => AppointmentRepository(_api).forDay(_now()));
  /// Only for the people who answer them; a doctor finds them among the appointments.
  late final online = Part(_can('appointments.view') && answersBookings(session), () => OnlineBookingRepository(_api).open());
  late final queues = Part<List<QueueState>>(_can('appointments.view'), _queues);
  late final critical = Part(_can('critical-results.acknowledge'), () => LabRepository(_api).criticalResults());
  late final prescriptions = Part(_can('prescriptions.dispense'), () => PharmacyRepository(_api).queue());
  late final owed = Part<Owed>(_can('billing.view'), () async {
    final rows = await BillingRepository(_api).invoices(filter: 'unpaid');
    return (rows: rows, minor: rows.fold(0, (s, r) => s + r.balanceMinor));
  });
  late final lab = Part<LabWork>(_can('lab-results.enter'), _lab);
  late final imaging = Part<ImagingPage>(worksInImaging(session), () => ImagingRepository(_api).requests(needs: 'open', counts: true));
  late final beds = Part<List<Ward>>(seesWards(session), () async => [for (final w in await WardRepository(_api).wards()) if (w.isActive && w.total > 0) w]);
  late final emergency = Part<List<EmergencyRow>>(worksInEmergency(session), () => EmergencyRepository(_api).board());
  late final theatre = Part<TheatreDay>(worksInTheatre(session), () => TheatreRepository(_api).day());
  late final staffToday = Part<StaffDay>(managesStaff(session), () => StaffRepository(_api).today());
  /// Not one's own request: somebody else decides that.
  late final leaveAsked = Part<int>(managesStaff(session), () async => (await StaffRepository(_api).leave(status: 'requested')).where((l) => !l.mine).length);
  /// For everybody who works here: whether they are clocked in, and their next shift.
  late final mine = Part<({MyClock clock, Shift? next})>(session.has('hr'), () async {
    final repo = StaffRepository(_api), clock = await repo.myClock();
    return (clock: clock, next: (await repo.myShifts()).firstOrNull);
  });
  late final lowStock = Part<List<StockItem>>(_can('inventory.view'), _lowStock);
  late final expiring = Part<({int soon, int expired})>(_can('inventory.view'), () async {
    final rows = _rows(await _api.get('inventory/expiring', query: {'days': '90'}));
    return (soon: rows.where((r) => r['expired'] != true).length, expired: rows.where((r) => r['expired'] == true).length);
  });
  /// What waits for this person's yes or no: not what they asked for or ordered themselves.
  late final toApprove = Part<({int requests, int orders})>(_can('procurement.approve'), () async {
    final repo = InventoryRepository(_api);
    final asked = await repo.requests();
    return (requests: asked.where((r) => r.mayDecide).length, orders: (await repo.orders()).where((o) => o.mayApprove).length);
  });
  late final taken = Part<List<(String, int)>>(_can('finance.reports'), () async {
    final t = _now(), start = DateTime(t.year, t.month, t.day);
    return [for (final r in _rows(await _api.get('finance/collections', query: {'from': serverTime(start)}))) ('${r['method']}', _int(r['total_minor']))];
  });
  late final overview = Part<Map<String, dynamic>>(_can('reports.view'), () async => Map<String, dynamic>.from((await _api.get('reports/operations'))['data'] as Map), once: true);

  late final List<Part<Object?>> _all = [appointments, online, queues, critical, prescriptions, owed, lab, imaging, beds, emergency, theatre, toApprove, lowStock, expiring, taken, staffToday, leaveAsked, mine, overview];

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
    final p = await LabRepository(_api).worklist(needs: 'open', counts: true);
    return (rows: p.rows, open: p.counts['open'] ?? p.rows.length, overdue: p.counts['overdue'] ?? 0);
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

import '../../core/api_client.dart';
import '../../core/session.dart';

/// Who may look at the stock.
bool seesStock(Session s) => s.has('inventory') && s.can('inventory.view');

/// Who takes part in buying: asking, ordering, deciding or receiving.
bool seesOrders(Session s) => s.can('inventory.manage') || s.can('procurement.manage') || s.can('procurement.approve');

/// 1680.0 -> "1,680", 2.5 -> "2.5"
String amount(num n) {
  var t = n.abs().toStringAsFixed(3).replaceFirst(RegExp(r'\.?0+$'), '');
  final dot = t.indexOf('.');
  final whole = (dot < 0 ? t : t.substring(0, dot)).replaceAllMapped(RegExp(r'\B(?=(\d{3})+(?!\d))'), (_) => ',');
  t = dot < 0 ? whole : '$whole${t.substring(dot)}';
  return n < 0 && t != '0' ? '-$t' : t;
}

/// "1,680 tablets". Measures such as ml stay as they are.
String counted(num n, String unit) => '${amount(n)} ${n == 1 ? unit.trim() : units(unit)}'.trim();

/// "box" as "boxes". What is not a plain word, such as "mL", stays as it is.
String units(String unit) {
  final u = unit.trim();
  final word = RegExp(r'^[a-zA-Z ]{4,}$').hasMatch(u) || const ['box', 'bag', 'set', 'kit'].contains(u.toLowerCase());
  return !word || u.endsWith('s') ? u : '$u${RegExp(r'(x|ch|sh)$').hasMatch(u) ? 'es' : 's'}';
}

/// What a person typed ("1,200", "2.5") as an amount the server takes, or null. Zero counts only where nothing is a real answer, such as a count.
double? parseAmount(String text, {bool zero = false}) {
  final t = text.trim().replaceAll(',', '');
  if (!RegExp(r'^\d{1,7}(\.\d{1,3})?$').hasMatch(t)) return null;
  final n = double.parse(t);
  return n > 1000000 || (n == 0 && !zero) ? null : n;
}

/// Whole days from [now] until [date] ("2027-01-31"): 0 is today, less than 0 is over.
int daysUntil(String date, DateTime now) {
  final d = DateTime.parse(date);
  return DateTime.utc(d.year, d.month, d.day).difference(DateTime.utc(now.year, now.month, now.day)).inDays;
}

/// Something the hospital keeps in stock.
class StockedItem {
  StockedItem.fromJson(Map<String, dynamic> j)
      : id = _text(j['id']),
        code = _text(j['code']),
        name = _text(j['name']),
        type = _text(j['type']),
        unit = _text(j['unit']),
        level = _num(j['reorder_level']),
        tracksExpiry = j['track_expiry'] == true,
        active = j['is_active'] != false,
        onHand = _num(j['on_hand']),
        expired = _num(j['expired']),
        onOrder = _num(j['on_order']),
        low = j['low'] == true,
        nextExpiry = j['next_expiry'] as String?,
        soon = j['expires_soon'] == true,
        places = [for (final p in _list(j['places'])) (id: _text(p['location_id']), name: _text(p['name']), onHand: _num(p['on_hand']), expired: _num(p['expired']))],
        shelves = [for (final s in _list(j['stock'])) Shelf.fromJson(s)],
        movements = [for (final m in _list(j['movements'])) Movement.fromJson(m)];

  /// medication | consumable | equipment | other
  final String type;
  final String id, code, name, unit;

  /// Order again when this much or less is left. 0: nobody is reminded.
  final double level;
  final bool tracksExpiry, active, low, soon;

  /// [onHand] can be used; [expired] is still on a shelf but cannot.
  final double onHand, expired, onOrder;
  final String? nextExpiry;
  final List<({String id, String name, double onHand, double expired})> places;

  /// Only when one item was asked for.
  final List<Shelf> shelves;
  final List<Movement> movements;
}

/// One batch in one place.
class Shelf {
  Shelf.fromJson(Map<String, dynamic> j)
      : placeId = _text(j['location_id']),
        place = _text(j['location']),
        facilityId = _text(j['facility_id']),
        open = j['location_active'] != false,
        batchId = _text(j['batch_id']),
        batch = batchText(j['batch_number']),
        itemId = _text(j['item_id']),
        item = _text(j['name']),
        unit = _text(j['unit']),
        expiry = _date(j['expiry_date']),
        expired = j['expired'] == true,
        quantity = _num(j['quantity']);

  final String placeId, place, facilityId, batchId, batch, itemId, item, unit;
  final bool open, expired;
  final String? expiry;
  final double quantity;
}

/// Something that came in, went out or was corrected.
class Movement {
  Movement.fromJson(Map<String, dynamic> j)
      : delta = _num(j['quantity_delta']),
        reason = _text(j['reason']),
        batch = batchText(j['batch_number']),
        place = _text(j['location']),
        by = _text(j['actor_name']),
        note = _text(j['note']),
        at = _time(j['created_at']);

  final double delta;
  final String reason, batch, place, by, note;
  final DateTime? at;

  String get what => switch (reason) {
        'receipt' => 'Delivered',
        'dispense' => 'Given out on a prescription',
        'sale' => 'Sold at the counter',
        'sale_return' => 'Brought back',
        'adjustment' => 'Corrected',
        'transfer_in' => 'Moved here',
        'transfer_out' => 'Moved away',
        'expiry_writeoff' => 'Expired, taken out',
        'opening' => 'In stock at the start',
        _ => reason.isEmpty ? 'Changed' : '${reason[0].toUpperCase()}${reason.substring(1).replaceAll('_', ' ')}',
      };
}

typedef StockList = ({List<StockedItem> items, int all, int low, int unused, bool more});
typedef StockPlace = ({String id, String name, String type, String facilityId, bool open});

class Supplier {
  Supplier.fromJson(Map<String, dynamic> j)
      : id = _text(j['id']),
        name = _text(j['name']),
        contact = _text(j['contact_name']),
        phone = _text(j['phone']),
        email = _text(j['email']),
        address = _text(j['address']),
        active = j['is_active'] != false;

  final String id, name, contact, phone, email, address;
  final bool active;
}

/// A line of a request, an order or a delivery.
class BuyLine {
  BuyLine.fromJson(Map<String, dynamic> j)
      : id = _text(j['id']),
        itemId = _text(j['item_id']),
        name = _text(j['name']),
        code = _text(j['code']),
        unit = _text(j['unit']),
        tracksExpiry = j['track_expiry'] == true,
        quantity = _num(j['quantity_ordered'] ?? j['quantity']),
        received = _num(j['quantity_received']),
        costMinor = (j['unit_cost_minor'] as num?)?.toInt() ?? 0,
        onHand = j['on_hand'] == null ? null : _num(j['on_hand']),
        level = _num(j['reorder_level']),
        batch = batchText(j['batch_number']),
        expiry = _date(j['expiry_date']);

  final String id, itemId, name, code, unit, batch;
  final bool tracksExpiry;
  final double quantity, received, level;
  final int costMinor;
  final double? onHand;
  final String? expiry;

  double get open => quantity - received < 0.0005 ? 0 : quantity - received;
}

/// Somebody asked for supplies.
class BuyRequest {
  BuyRequest.fromJson(Map<String, dynamic> j)
      : id = _text(j['id']),
        status = _text(j['status']),
        facilityId = _text(j['facility_id']),
        facility = _text(j['facility_name']),
        by = _text(j['requested_by_name']),
        mine = j['mine'] == true,
        at = _time(j['created_at']),
        notes = _text(j['notes']),
        decidedBy = _text(j['decided_by_name']),
        decidedAt = _time(j['decided_at']),
        answer = _text(j['decision_note']),
        orderId = (j['order'] as Map?)?['id'] as String?,
        orderNumber = _text((j['order'] as Map?)?['po_number']),
        mayDecide = _may(j, 'decide'),
        mayOrder = _may(j, 'order'),
        items = [for (final i in _list(j['items'])) BuyLine.fromJson(i)];

  /// submitted | approved | rejected | ordered | cancelled
  final String status;
  final String id, facilityId, facility, by, notes, decidedBy, answer, orderNumber;
  final String? orderId;
  final bool mine, mayDecide, mayOrder;
  final DateTime? at, decidedAt;
  final List<BuyLine> items;
}

/// An order to a supplier.
class BuyOrder {
  BuyOrder.fromJson(Map<String, dynamic> j)
      : id = _text(j['id']),
        number = _text(j['po_number']),
        status = _text(j['status']),
        facilityId = _text(j['facility_id']),
        facility = _text(j['facility_name']),
        supplier = _text(j['supplier_name']),
        by = _text(j['created_by_name']),
        mine = j['mine'] == true,
        at = _time(j['created_at']),
        approvedBy = _text(j['approved_by_name']),
        approvedAt = _time(j['approved_at']),
        expected = _date(j['expected_date']),
        notes = _text(j['notes']),
        totalMinor = (j['total_minor'] as num?)?.toInt() ?? 0,
        mayApprove = _may(j, 'approve'),
        mayCancel = _may(j, 'cancel'),
        mayReceive = _may(j, 'receive'),
        items = [for (final i in _list(j['items'])) BuyLine.fromJson(i)],
        deliveries = [
          for (final d in _list(j['receipts']))
            (number: _text(d['grn_number']), at: _time(d['received_at']), by: _text(d['received_by_name']), place: _text(d['location_name']), notes: _text(d['notes']), items: [for (final i in _list(d['items'])) BuyLine.fromJson(i)]),
        ];

  /// draft | approved | partially_received | received | cancelled
  final String status;
  final String id, number, facilityId, facility, supplier, by, approvedBy, notes;
  final bool mine, mayApprove, mayCancel, mayReceive;
  final DateTime? at, approvedAt;
  final String? expected;
  final int totalMinor;
  final List<BuyLine> items;
  final List<({String number, DateTime? at, String by, String place, String notes, List<BuyLine> items})> deliveries;

  bool get waits => status == 'draft';
  bool get coming => status == 'approved' || status == 'partially_received';
}

class InventoryRepository {
  InventoryRepository(this.api);

  final ApiClient api;

  Future<StockList> stock(String facilityId, {String q = '', String show = 'all'}) async {
    final r = await api.get('inventory/overview', query: {'facility_id': facilityId, 'show': show, if (q.trim().isNotEmpty) 'q': q.trim()});
    final m = Map<String, dynamic>.from(r['meta'] as Map? ?? const {});
    int n(String k) => (m[k] as num?)?.toInt() ?? 0;
    return (items: [for (final i in _list(r['data'])) StockedItem.fromJson(i)], all: n('items'), low: n('low'), unused: n('unused'), more: m['more'] == true);
  }

  Future<StockedItem> item(String id, String facilityId) async => StockedItem.fromJson(_one(await api.get('inventory-items/$id', query: {'facility_id': facilityId})));

  /// Batches that expire within 90 days or have expired, the oldest first, at every facility this person works at.
  Future<List<Shelf>> expiring() async => [for (final s in _list((await api.get('inventory/expiring', query: {'days': '90'}))['data'])) Shelf.fromJson(s)];

  Future<List<StockPlace>> places() async => [
        for (final p in _list((await api.get('stock-locations'))['data'])) (id: _text(p['id']), name: _text(p['name']), type: _text(p['type']), facilityId: _text(p['facility_id']), open: p['is_active'] != false),
      ];

  Future<void> addPlace(String facilityId, String name, String type) async => api.post('stock-locations', body: {'facility_id': facilityId, 'name': name.trim(), 'type': type});

  Future<String> addItem({required String code, required String name, required String type, required String unit, required double level, required bool tracksExpiry}) async => _text(
      _one(await api.post('inventory-items', body: {'code': code.trim(), 'name': name.trim(), 'type': type, 'unit': unit.trim(), 'reorder_level': level, 'track_expiry': tracksExpiry}))['id']);

  Future<void> changeItem(String id, {String? name, double? level, bool? active}) async =>
      api.patch('inventory-items/$id', body: {if (name != null) 'name': name.trim(), if (level != null) 'reorder_level': level, if (active != null) 'is_active': active});

  Future<void> move(String itemId, {required String from, required String to, required double quantity, String note = ''}) async =>
      api.post('stock-transfers', body: {'item_id': itemId, 'from_location_id': from, 'to_location_id': to, 'quantity': quantity, if (note.trim().isNotEmpty) 'note': note.trim()});

  /// Changes what the book says for a batch it knows, by [delta].
  Future<void> correct(String itemId, {required String placeId, required String batchId, required double delta, required String reason, required String note}) async =>
      api.post('stock-adjustments', body: {'location_id': placeId, 'item_id': itemId, 'batch_id': batchId, 'quantity_delta': double.parse(delta.toStringAsFixed(3)), 'reason_code': reason, 'note': note.trim()});

  /// Stock that is on the shelf but not in the book. Without a batch number it joins the one batch that such items share.
  Future<void> enter(String itemId, {required String placeId, required String batch, String? expiry, required double quantity, required String reason, required String note}) async => api.post('stock-adjustments', body: {
        'location_id': placeId, 'item_id': itemId, 'batch_number': batch.trim().isEmpty ? noBatch : batch.trim(), if (expiry != null) 'expiry_date': expiry, 'quantity_delta': quantity, 'reason_code': reason, 'note': note.trim(),
      });

  /// Takes everything that has expired in one place out of the book. Gives back how many batches that were.
  Future<int> writeOff(String placeId) async => (_one(await api.post('stock/write-off-expired', body: {'location_id': placeId}))['batches_written_off'] as num?)?.toInt() ?? 0;

  Future<List<Supplier>> suppliers() async => [for (final s in _list((await api.get('suppliers'))['data'])) Supplier.fromJson(s)];

  Future<void> saveSupplier(Map<String, String?> words, {String? id}) async => id == null ? api.post('suppliers', body: words) : api.patch('suppliers/$id', body: words);
  Future<void> useSupplier(String id, bool active) async => api.patch('suppliers/$id', body: {'is_active': active});

  Future<List<BuyRequest>> requests() async => [for (final r in _list((await api.get('purchase-requests'))['data'])) BuyRequest.fromJson(r)];
  Future<BuyRequest> request(String id) async => BuyRequest.fromJson(_one(await api.get('purchase-requests/$id')));
  Future<void> askFor(String facilityId, Map<String, double> items, String notes) async => api.post('purchase-requests', body: {
        'facility_id': facilityId, if (notes.trim().isNotEmpty) 'notes': notes.trim(), 'items': [for (final i in items.entries) {'item_id': i.key, 'quantity': i.value}],
      });
  Future<void> decide(String id, {required bool yes, String note = ''}) async => api.post('purchase-requests/$id/decision', body: {'decision': yes ? 'approve' : 'reject', if (note.trim().isNotEmpty) 'note': note.trim()});

  Future<List<BuyOrder>> orders() async => [for (final o in _list((await api.get('purchase-orders'))['data'])) BuyOrder.fromJson(o)];
  Future<BuyOrder> order(String id) async => BuyOrder.fromJson(_one(await api.get('purchase-orders/$id')));
  Future<String> newOrder({required String facilityId, required String supplierId, String? requestId, String? expected, String notes = '', required List<({String itemId, double quantity, int costMinor})> items}) async => _text(_one(await api.post('purchase-orders', body: {
        'facility_id': facilityId, 'supplier_id': supplierId, if (requestId != null) 'request_id': requestId, if (expected != null) 'expected_date': expected, if (notes.trim().isNotEmpty) 'notes': notes.trim(),
        'items': [for (final i in items) {'item_id': i.itemId, 'quantity': i.quantity, 'unit_cost_minor': i.costMinor}],
      }))['id']);
  Future<void> approve(String id) async => api.post('purchase-orders/$id/approve');
  Future<void> cancel(String id) async => api.post('purchase-orders/$id/cancel');
  Future<void> receive(String id, {required String placeId, String notes = '', required List<({String lineId, double quantity, String batch, String? expiry})> lines}) async => api.post('purchase-orders/$id/receipts', body: {
        'location_id': placeId, if (notes.trim().isNotEmpty) 'notes': notes.trim(),
        'lines': [for (final l in lines) {'po_item_id': l.lineId, 'quantity': l.quantity, 'batch_number': l.batch.trim().isEmpty ? noBatch : l.batch.trim(), if (l.expiry != null) 'expiry_date': l.expiry}],
      });
}

/// The batch that everything without a batch number shares.
const noBatch = 'DEFAULT';
String batchText(Object? number) => number == null || number == noBatch ? '' : '$number';

String _text(Object? v) => v == null ? '' : '$v';
double _num(Object? v) => v is num ? v.toDouble() : double.tryParse('${v ?? ''}') ?? 0;
String? _date(Object? v) => v == null ? null : '$v'.substring(0, 10);
bool _may(Map<String, dynamic> j, String what) => (j['allowed'] as Map?)?[what] == true;
List<Map<String, dynamic>> _list(Object? v) => [for (final x in (v as List? ?? const [])) Map<String, dynamic>.from(x as Map)];
Map<String, dynamic> _one(Map<String, dynamic> r) => Map<String, dynamic>.from(r['data'] as Map);

/// The ledger writes its times in universal time without saying so.
DateTime? _time(Object? v) {
  if (v == null) return null;
  final t = '$v'.replaceFirst(' ', 'T');
  return DateTime.tryParse(RegExp(r'(Z|[+-]\d\d:?\d\d)$').hasMatch(t) ? t : '${t}Z')?.toLocal();
}

const _months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

/// "2027-08-31" -> "31 Aug 2027"
String dateText(String date) {
  final d = DateTime.parse(date);
  return '${d.day} ${_months[d.month - 1]} ${d.year}';
}

/// What is printed on a pack ("08/2027", "31/08/2027", "2027-08-31") as a date, or null. A month alone means its last day.
String? parseExpiry(String text) {
  final t = text.trim();
  int y, m, d;
  final month = RegExp(r'^(\d{1,2})\s?[/.\- ]\s?(\d{4}|\d{2})$').firstMatch(t), day = RegExp(r'^(\d{1,2})[/.\- ](\d{1,2})[/.\- ](\d{4})$').firstMatch(t), iso = RegExp(r'^(\d{4})-(\d{1,2})-(\d{1,2})$').firstMatch(t);
  if (month != null) {
    m = int.parse(month[1]!);
    y = int.parse(month[2]!);
    if (y < 100) y += 2000;
    d = DateTime.utc(y, m + 1, 0).day;
  } else if (day != null) {
    (d, m, y) = (int.parse(day[1]!), int.parse(day[2]!), int.parse(day[3]!));
  } else if (iso != null) {
    (y, m, d) = (int.parse(iso[1]!), int.parse(iso[2]!), int.parse(iso[3]!));
  } else {
    return null;
  }
  final date = DateTime.utc(y, m, d);
  if (m < 1 || m > 12 || y > 2100 || date.month != m || date.day != d) return null;
  return date.toIso8601String().substring(0, 10);
}

/// "Gloves, Syringes and 2 more"
String someOf(Iterable<String> names) {
  final all = names.toList();
  if (all.length <= 3) return all.length < 2 ? all.join() : '${all.sublist(0, all.length - 1).join(', ')} and ${all.last}';
  return '${all.take(2).join(', ')} and ${all.length - 2} more';
}

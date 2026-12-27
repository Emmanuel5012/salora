import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/core/parts.dart';
import 'package:salora_staff/features/inventory/buying.dart';
import 'package:salora_staff/features/inventory/inventory_repository.dart';
import 'package:salora_staff/features/inventory/inventory_screen.dart';
import 'package:salora_staff/features/inventory/item_screen.dart';
import 'package:salora_staff/features/inventory/receive_screen.dart';
import 'package:salora_staff/features/inventory/stock_forms.dart';

import 'helpers.dart';

final _now = DateTime(2027, 3, 2, 8);
const _keeper = ['inventory.view', 'inventory.manage', 'inventory.adjust', 'procurement.manage'];
const _approver = ['inventory.view', 'procurement.approve'];
const _reader = ['inventory.view'];

Map<String, dynamic> _item(String id, String name, {num onHand = 40, num level = 10, num expired = 0, num onOrder = 0, bool low = false, String type = 'consumable', List<Map<String, dynamic>>? places}) => {
      'id': id, 'code': 'C-$id', 'name': name, 'type': type, 'unit': 'box', 'reorder_level': '$level', 'track_expiry': true, 'is_active': true, 'on_hand': '$onHand', 'expired': '$expired', 'on_order': '$onOrder', 'low': low, 'next_expiry': null, 'expires_soon': false,
      'places': places ?? [{'location_id': 'store', 'name': 'Main store', 'on_hand': '$onHand', 'expired': '$expired'}],
    };
Map<String, dynamic> _shelf(String batch, num quantity, String? expiry, {String place = 'store', String name = 'Main store', bool expired = false}) =>
    {'location_id': place, 'location': name, 'facility_id': 'f1', 'location_active': true, 'batch_id': 'b-$batch', 'batch_number': batch, 'expiry_date': expiry, 'expired': expired, 'quantity': '$quantity', 'item_id': 'i1', 'name': 'Gloves', 'unit': 'box'};
Map<String, dynamic> _line(String id, String name, num ordered, num received, {bool expires = true}) => {'id': 'l-$id', 'item_id': id, 'name': name, 'code': 'C-$id', 'unit': 'box', 'track_expiry': expires, 'quantity': '$ordered', 'quantity_ordered': '$ordered', 'quantity_received': '$received', 'unit_cost_minor': 250000, 'on_hand': '4', 'reorder_level': '10'};
Map<String, dynamic> _request(String status, {bool mine = false, bool decide = false, bool order = false}) => {
      'id': 'r1', 'facility_id': 'f1', 'status': status, 'requested_by_name': 'Ada Invented', 'mine': mine, 'created_at': '2027-03-01T08:00:00Z', 'notes': 'The ward ran out', 'items': [_line('i1', 'Gloves', 30, 0)], 'order': null, 'allowed': {'decide': decide, 'order': order},
    };
Map<String, dynamic> _order(String status, {bool mine = false, bool approve = false, bool receive = false, List<Map<String, dynamic>>? items}) => {
      'id': 'o1', 'po_number': 'PO-000001', 'facility_id': 'f1', 'status': status, 'supplier_name': 'Invented Supplies', 'created_by_name': 'Ada Invented', 'mine': mine, 'created_at': '2027-03-01T08:00:00Z', 'expected_date': '2027-03-01', 'total_minor': 7500000,
      'items': items ?? [_line('i1', 'Gloves', 30, 10)], 'allowed': {'approve': approve, 'cancel': true, 'receive': receive}, 'receipts': [],
    };

Future<Rig> _rig(WidgetTester t, List<String> may) async {
  t.view.physicalSize = const Size(900, 2600);
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
  final rig = await readyRig(may);
  void data(String path, Object value) => rig.server.routes['GET $path'] = (r) => json({'data': value});
  data('facilities', [{'id': 'f1', 'name': 'Main Hospital'}]);
  data('stock-locations', [for (final (id, n) in [('store', 'Main store'), ('ward', 'Ward cupboard')]) {'id': id, 'name': n, 'type': 'store', 'facility_id': 'f1', 'is_active': true}]);
  data('suppliers', [{'id': 's1', 'name': 'Invented Supplies', 'is_active': true}, {'id': 's2', 'name': 'Closed Supplies', 'is_active': false}]);
  data('inventory/expiring', []);
  data('purchase-requests', []);
  data('purchase-orders', []);
  _stock(rig, [_item('i1', 'Gloves'), _item('i2', 'Syringes', onHand: 4, low: true)]);
  return rig;
}

void _stock(Rig rig, List<Map<String, dynamic>> items) => rig.server.routes['GET inventory/overview'] = (r) {
      final q = r.url.queryParameters;
      final shown = [for (final i in items) if ((q['show'] != 'low' || i['low'] == true) && '${i['name']}'.toLowerCase().contains((q['q'] ?? '').toLowerCase())) i];
      return json({'data': shown, 'meta': {'items': items.length, 'low': items.where((i) => i['low'] == true).length, 'unused': 0, 'more': false}});
    };

Future<void> _show(WidgetTester t, Rig rig, Widget screen) async {
  await t.pumpWidget(appWith(rig.session, screen));
  await t.pumpAndSettle();
}

/// Opened from a page underneath, so that closing it can be seen.
Future<void> _open(WidgetTester t, Rig rig, Widget screen) async {
  await _show(t, rig, Builder(builder: (context) => Scaffold(body: TextButton(child: const Text('open'), onPressed: () async {
    final said = await Navigator.of(context).push(MaterialPageRoute<Object?>(builder: (_) => screen));
    if (context.mounted) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('said: $said')));
  }))));
  await press(t, find.text('open'));
}

Future<void> press(WidgetTester t, Finder f) async {
  await t.ensureVisible(f.first);
  await t.tap(f.first);
  await t.pumpAndSettle();
}

Future<void> type(WidgetTester t, String label, String text, {int at = 0}) async {
  final f = find.widgetWithText(TextField, label).at(at);
  await t.ensureVisible(f);
  await t.enterText(f, text);
  await t.pumpAndSettle(const Duration(milliseconds: 400));
}

Finder button(String label) => find.ancestor(of: find.text(label), matching: find.bySubtype<ButtonStyleButton>());
bool ready(WidgetTester t, String label) => t.widget<ButtonStyleButton>(button(label).last).onPressed != null;
Map<String, dynamic> sent(Rig rig, String route) => jsonDecodeMap(rig.server.last(route).body);

void main() {
  test('amounts and dates are read and written the way people do', () {
    expect([amount(1680), amount(2.5), amount(-3), amount(0), amount(1234567.125)], ['1,680', '2.5', '-3', '0', '1,234,567.125']);
    expect([counted(1, 'box'), counted(2, 'box'), counted(3, 'tablet'), counted(5, 'ml'), counted(2, 'pieces'), counted(0, 'pouch')], ['1 box', '2 boxes', '3 tablets', '5 ml', '2 pieces', '0 pouches']);
    expect([parseAmount('1,200'), parseAmount('2.5'), parseAmount('0'), parseAmount('0', zero: true), parseAmount('-1'), parseAmount('ten'), parseAmount('2000000')], [1200, 2.5, null, 0, null, null, null]);
    expect([parseExpiry('08/2027'), parseExpiry('2/28'), parseExpiry('31/08/2027'), parseExpiry('2027-08-31'), parseExpiry('31/02/2027'), parseExpiry('13/2027'), parseExpiry('soon')], ['2027-08-31', '2028-02-29', '2027-08-31', '2027-08-31', null, null, null]);
    expect([someOf(['A']), someOf(['A', 'B']), someOf(['A', 'B', 'C']), someOf(['A', 'B', 'C', 'D'])], ['A', 'A and B', 'A, B and C', 'A, B and 2 more']);
    expect(expiryProblem('02/2027', _now, must: true), contains('already expired'));
    expect(expiryProblem('02/03/2027', _now, must: true), contains('expires today'));
    expect([expiryProblem('', _now, must: true) == null, expiryProblem('', _now, must: false), expiryProblem('03/2027', _now, must: true)], [false, null, null]);
    expect(Movement.fromJson({'created_at': '2027-03-01 09:30:00'}).at, DateTime.utc(2027, 3, 1, 9, 30).toLocal(), reason: 'The ledger writes universal time.');
  });

  group('the stock', () {
    testWidgets('shows how each item stands in words, and finds one', (t) async {
      final rig = await _rig(t, _keeper);
      _stock(rig, [_item('i1', 'Gloves', expired: 2), _item('i2', 'Syringes', onHand: 4, low: true, onOrder: 50), _item('i3', 'Blades', onHand: 0, low: true)]);
      await _show(t, rig, InventoryScreen(now: () => _now));
      for (final words in ['Enough', '2 boxes expired', 'Running low', '50 boxes on order', 'Out of stock', '40 boxes', 'All items (3)', 'Running low (2)']) {
        expect(find.text(words), findsOneWidget, reason: words);
      }
      await type(t, 'Find an item', 'syr');
      expect(rig.server.last('GET inventory/overview').url.queryParameters, {'facility_id': 'f1', 'show': 'all', 'q': 'syr'});
      expect([for (final r in t.widgetList<RowCard>(find.byType(RowCard))) r.title], ['Syringes']);
      await type(t, 'Find an item', 'zzz');
      expect(find.text('Nothing found for "zzz".'), findsOneWidget);
    });

    testWidgets('someone who only looks can change nothing', (t) async {
      final rig = await _rig(t, _reader);
      rig.server.routes['GET inventory-items/i1'] = (r) => json({'data': {..._item('i1', 'Gloves'), 'stock': [_shelf('A1', 40, '2028-01-31')], 'movements': []}});
      await _show(t, rig, InventoryScreen(now: () => _now));
      expect([for (final x in ['New item', 'Ordering', 'Suppliers']) find.text(x).evaluate().length], [0, 0, 0]);
      await press(t, find.text('Gloves'));
      expect(find.text('Batch A1'), findsOneWidget);
      for (final x in ['Correct', 'Ask for more', 'Move to another place', 'Add stock that is here', 'Stop using it']) {
        expect(find.text(x), findsNothing, reason: x);
      }
    });

    testWidgets('a new item is added with what the server needs', (t) async {
      final rig = await _rig(t, _keeper);
      rig.server.routes['POST inventory-items'] = (r) => json({'data': {'id': 'i9'}}, 201);
      await _show(t, rig, InventoryScreen(now: () => _now));
      await press(t, find.text('New item'));
      await type(t, 'Name', 'Cotton wool');
      await type(t, 'Code', 'COT 1');
      await type(t, 'Counted in', 'roll');
      expect(find.text('Letters, numbers and dashes only.'), findsOneWidget);
      expect(ready(t, 'Add the item'), isFalse);
      await type(t, 'Code', 'COT-1');
      await type(t, 'Order again at (optional)', '15');
      await press(t, find.text('It has an expiry date'));
      await press(t, find.text('Add the item'));
      expect(sent(rig, 'POST inventory-items'), {'code': 'COT-1', 'name': 'Cotton wool', 'type': 'consumable', 'unit': 'roll', 'reorder_level': 15, 'track_expiry': false});
      expect(find.text('Cotton wool was added. Nothing of it is in stock yet.'), findsOneWidget);
    });
  });

  group('one item', () {
    late Rig rig;
    Future<void> open(WidgetTester t, {String type = 'consumable'}) async {
      rig = await _rig(t, _keeper);
      rig.server.routes['GET inventory-items/i1'] = (r) => json({'data': {
            ..._item('i1', 'Gloves', onHand: 45, expired: 3, type: type),
            'stock': [_shelf('OLD', 3, '2027-02-28', expired: true), _shelf('A1', 40, '2027-04-30'), _shelf('A2', 5, '2028-01-31', place: 'ward', name: 'Ward cupboard')],
            'movements': [{'id': 1, 'quantity_delta': '-2', 'reason': 'adjustment', 'batch_number': 'A1', 'location': 'Main store', 'actor_name': 'Ada Invented', 'note': 'Torn box', 'created_at': '2027-03-01 09:30:00'}],
          }});
      for (final p in ['stock-adjustments', 'stock-transfers']) {
        rig.server.routes['POST $p'] = (r) => json({'data': {}}, 201);
      }
      await _show(t, rig, ItemScreen(itemId: 'i1', facilityId: 'f1', now: () => _now));
    }

    testWidgets('says where it is, until when, and what happened', (t) async {
      await open(t);
      expect(rig.server.last('GET inventory-items/i1').url.queryParameters, {'facility_id': 'f1'});
      for (final words in ['45 boxes', 'can be used. 3 boxes more expired and must not be.', 'Expired 28 Feb 2027', '30 Apr 2027, 59 days left', 'Good until 31 Jan 2028', 'Corrected', '-2 boxes']) {
        expect(find.text(words), findsOneWidget, reason: words);
      }
      expect(find.textContaining('Torn box'), findsOneWidget);
    });

    testWidgets('a count is corrected by what is there, with a reason that fits', (t) async {
      await open(t);
      await press(t, button('Correct').at(1));
      expect(find.textContaining('The book says 40 boxes.'), findsOneWidget);
      await type(t, 'How many are there now', '40');
      expect(find.text('That is what the book says already.'), findsOneWidget);
      await type(t, 'How many are there now', '43');
      expect([find.text('Found').evaluate().length, find.text('Damaged').evaluate().length], [1, 0]);
      await type(t, 'How many are there now', '37');
      expect(find.text('This takes 3 boxes out of the book.'), findsOneWidget);
      expect(find.text('Found'), findsNothing);
      await press(t, find.text('Damaged'));
      expect(ready(t, 'Save the count'), isFalse, reason: 'What happened is still missing.');
      await type(t, 'What happened', 'Wet after the leak');
      await press(t, find.text('Save the count'));
      expect(sent(rig, 'POST stock-adjustments'), {'location_id': 'store', 'item_id': 'i1', 'batch_id': 'b-A1', 'quantity_delta': -3, 'reason_code': 'damage', 'note': 'Wet after the leak'});
      expect(find.text('The count was corrected: 37 boxes at Main store.'), findsOneWidget);
    });

    testWidgets('no more is moved than can be used there', (t) async {
      await open(t);
      await press(t, find.text('Move to another place'));
      await press(t, find.text('From'));
      await press(t, find.text('Main store (40 boxes)').last);
      await press(t, find.text('To'));
      expect(find.text('Main store'), findsNWidgets(2), reason: 'Only the two on the page behind: not a place to move to.');
      await press(t, find.text('Ward cupboard').last);
      await type(t, 'How many (box)', '41');
      expect(find.text('Only 40 boxes can be moved from there.'), findsOneWidget);
      expect(ready(t, 'Move it'), isFalse);
      await type(t, 'How many (box)', '10');
      await press(t, find.text('Move it'));
      expect(sent(rig, 'POST stock-transfers'), {'item_id': 'i1', 'from_location_id': 'store', 'to_location_id': 'ward', 'quantity': 10});
      expect(find.text('10 boxes moved from Main store to Ward cupboard.'), findsOneWidget);
    });

    testWidgets('stock that is already here is entered with its batch, and a refusal stays on the form', (t) async {
      await open(t);
      rig.server.routes['POST stock-adjustments'] = (r) => json({'error': {'code': 'batch_expiry_mismatch', 'message': 'That batch number already exists with a different expiry date.'}}, 422);
      await press(t, find.text('Add stock that is here'));
      await press(t, find.text('Where it is').last);
      await press(t, find.text('Ward cupboard').last);
      await type(t, 'How many (box)', '12');
      await type(t, 'Batch number', 'A7');
      await type(t, 'Expiry date', '02/2027');
      expect(find.textContaining('already expired'), findsOneWidget);
      expect(ready(t, 'Add to stock'), isFalse);
      await type(t, 'Expiry date', '08/2028');
      expect(find.text('Good until 31 Aug 2028'), findsOneWidget);
      await press(t, find.text('Add to stock'));
      expect(find.textContaining('different expiry date'), findsOneWidget);
      rig.server.routes['POST stock-adjustments'] = (r) => json({'data': {}}, 201);
      await press(t, find.text('Add to stock'));
      expect(sent(rig, 'POST stock-adjustments'), {'location_id': 'ward', 'item_id': 'i1', 'batch_number': 'A7', 'expiry_date': '2028-08-31', 'quantity_delta': 12, 'reason_code': 'opening', 'note': 'In stock when the book was started'});
      expect(find.text('12 boxes added at Ward cupboard.'), findsOneWidget);
    });

    testWidgets('a medicine keeps its name and stays on the list of medicines', (t) async {
      await open(t, type: 'medication');
      expect(find.text('Stop using it'), findsNothing);
      rig.server.routes['PATCH inventory-items/i1'] = (r) => json({'data': {}});
      await press(t, find.text('Change the order level'));
      expect(find.widgetWithText(TextField, 'Name'), findsNothing);
      await type(t, 'Order again at (optional)', '25');
      await press(t, find.text('Save'));
      expect(sent(rig, 'PATCH inventory-items/i1'), {'reorder_level': 25});
    });
  });

  group('what needs attention', () {
    testWidgets('expired stock is taken out place by place, after asking', (t) async {
      final rig = await _rig(t, _keeper);
      rig.server.routes['GET inventory/expiring'] = (r) => json({'data': [_shelf('OLD', 3, '2027-02-28', expired: true), _shelf('OLD2', 1, '2027-02-28', place: 'ward', name: 'Ward cupboard', expired: true), _shelf('A1', 40, '2027-04-30')]});
      rig.server.routes['POST stock/write-off-expired'] = (r) => json({'data': {'batches_written_off': 1}});
      await _show(t, rig, InventoryScreen(part: 'attention', now: () => _now));
      expect([find.text('Expired at Main store').evaluate().length, find.text('Expired at Ward cupboard').evaluate().length, find.text('Expires within 90 days').evaluate().length], [1, 1, 1]);
      await press(t, button('Take out of stock').at(1));
      expect(find.text('Gloves: 1 batch that expired. Take them off the shelf first. This cannot be undone.'), findsOneWidget);
      await press(t, find.text('Back'));
      expect(rig.server.requests.where((r) => r.url.path.contains('write-off')), isEmpty);
      await press(t, button('Take out of stock').at(1));
      await press(t, find.text('Take it out of stock'));
      expect(sent(rig, 'POST stock/write-off-expired'), {'location_id': 'ward'});
      expect(find.text('The expired stock at Ward cupboard was taken out.'), findsOneWidget);
    });

    testWidgets('what is running low is asked for in one go, but not what is on its way', (t) async {
      final rig = await _rig(t, _keeper);
      _stock(rig, [_item('i2', 'Syringes', onHand: 4, low: true), _item('i3', 'Blades', onHand: 0, low: true, onOrder: 20)]);
      rig.server.routes['POST purchase-requests'] = (r) => json({'data': {}}, 201);
      await _show(t, rig, InventoryScreen(part: 'attention', now: () => _now));
      await press(t, find.text('Ask for the 1 not on order'));
      expect([find.text('Syringes').evaluate().length, find.text('Blades').evaluate().length, find.text('4 boxes left, order again at 10').evaluate().length], [1, 0, 1]);
      expect(ready(t, 'Send the request'), isFalse);
      await type(t, 'How many (box)', '30');
      await press(t, find.text('Send the request'));
      expect(sent(rig, 'POST purchase-requests'), {'facility_id': 'f1', 'items': [{'item_id': 'i2', 'quantity': 30}]});
      expect(find.textContaining('Somebody else decides on it.'), findsOneWidget);
      expect(find.text('Leave without saving?'), findsNothing);
    });

    testWidgets('nothing to do is said', (t) async {
      final rig = await _rig(t, _reader);
      _stock(rig, [_item('i1', 'Gloves')]);
      await _show(t, rig, InventoryScreen(part: 'attention', now: () => _now));
      expect(find.text('Nothing needs attention.'), findsOneWidget);
    });
  });

  group('buying', () {
    testWidgets('open requests and orders come first, and a late one says so', (t) async {
      final rig = await _rig(t, _keeper);
      rig.server.routes['GET purchase-requests'] = (r) => json({'data': [_request('submitted', mine: true), {..._request('rejected'), 'id': 'r2'}, {..._request('submitted'), 'id': 'r3', 'facility_id': 'f2'}]});
      rig.server.routes['GET purchase-orders'] = (r) => json({'data': [_order('approved'), {..._order('received'), 'id': 'o2', 'po_number': 'PO-000002'}]});
      await _show(t, rig, InventoryScreen(part: 'buying', now: () => _now));
      for (final words in ['Open (2)', 'Finished (2)', 'Waiting for a decision', 'On its way', 'Late', '₦75,000.00']) {
        expect(find.text(words), findsOneWidget, reason: words);
      }
      expect(find.textContaining('Asked by you'), findsOneWidget);
      await press(t, find.text('Finished (2)'));
      expect([find.text('Turned down').evaluate().length, find.text('Delivered').evaluate().length, find.text('Late').evaluate().length], [1, 1, 0]);
    });

    testWidgets('nobody decides on what they asked for themselves', (t) async {
      final rig = await _rig(t, _approver);
      rig.server.routes['GET purchase-requests/r1'] = (r) => json({'data': _request('submitted', mine: true)});
      await _show(t, rig, const RequestScreen(requestId: 'r1'));
      expect(find.text('You asked for this, so somebody else has to decide.'), findsOneWidget);
      expect(find.text('Approve'), findsNothing);
    });

    testWidgets('a request is approved after asking, or turned down with a reason', (t) async {
      final rig = await _rig(t, _approver);
      var status = 'submitted';
      rig.server.routes['GET purchase-requests/r1'] = (r) => json({'data': _request(status, decide: status == 'submitted')});
      rig.server.routes['POST purchase-requests/r1/decision'] = (r) {
        status = jsonDecodeMap(r.body)['decision'] == 'approve' ? 'approved' : 'rejected';
        return json({'data': {}});
      };
      await _show(t, rig, const RequestScreen(requestId: 'r1'));
      expect(find.text('4 boxes left, order again at 10'), findsOneWidget);
      await press(t, find.text('Turn it down'));
      await type(t, 'Reason', 'We have enough');
      await press(t, find.text('Turn it down').last);
      expect(sent(rig, 'POST purchase-requests/r1/decision'), {'decision': 'reject', 'note': 'We have enough'});
      expect([find.text('You turned this request down.').evaluate().length, find.text('Approve').evaluate().length], [1, 0]);

      status = 'submitted';
      await press(t, find.byTooltip('Refresh'));
      await press(t, find.text('Approve'));
      await press(t, find.text('Approve').last);
      expect(sent(rig, 'POST purchase-requests/r1/decision'), {'decision': 'approve'});
      expect(find.text('Approved, to be ordered'), findsOneWidget);
    });

    testWidgets('an approved request becomes an order with its quantities, at a price that was written', (t) async {
      final rig = await _rig(t, _keeper);
      rig.server.routes['POST purchase-orders'] = (r) => json({'data': {'id': 'o1'}}, 201);
      await _open(t, rig, OrderForm(facilityId: 'f1', request: BuyRequest.fromJson(_request('approved', order: true)), now: () => _now));
      expect(find.text('Closed Supplies'), findsNothing);
      expect(find.text('Write the price of each.'), findsOneWidget, reason: 'The only supplier is chosen already.');
      await type(t, 'Price in naira for 1 box', '2,500');
      expect(find.text('₦75,000.00'), findsOneWidget);
      await press(t, find.text('Make the order'));
      expect(sent(rig, 'POST purchase-orders'), {'facility_id': 'f1', 'supplier_id': 's1', 'request_id': 'r1', 'items': [{'item_id': 'i1', 'quantity': 30, 'unit_cost_minor': 250000}]});
      expect(find.textContaining('said: The order was made.'), findsOneWidget);
    });

    testWidgets('what was typed is not lost by going back', (t) async {
      final rig = await _rig(t, _keeper);
      await _open(t, rig, AskScreen(facilityId: 'f1', items: [StockedItem.fromJson(_item('i1', 'Gloves'))]));
      await type(t, 'How many (box)', '5');
      await press(t, find.byType(BackButton));
      expect(find.text('Leave without saving?'), findsOneWidget);
      await press(t, find.text('Stay'));
      await press(t, find.text('Add another item'));
      expect([for (final r in t.widgetList<RowCard>(find.byType(RowCard))) r.title], ['Syringes'], reason: 'Gloves are on the request already.');
      await press(t, find.text('Syringes'));
      expect(find.byType(Panel), findsNWidgets(2));
      await press(t, find.byTooltip('Leave out Gloves'));
      expect(find.text('Gloves'), findsNothing);
    });

    testWidgets('an order is approved by somebody else, and called off only after asking', (t) async {
      final rig = await _rig(t, _approver);
      var status = 'draft';
      rig.server.routes['GET purchase-orders/o1'] = (r) => json({'data': _order(status, approve: status == 'draft', items: [_line('i1', 'Gloves', 30, 0)])});
      rig.server.routes['POST purchase-orders/o1/approve'] = (r) {
        status = 'approved';
        return json({'data': {}});
      };
      rig.server.routes['POST purchase-orders/o1/cancel'] = (r) => json({'error': {'code': 'cannot_cancel', 'message': 'Goods were already received on this order.'}}, 409);
      await _show(t, rig, PurchaseScreen(orderId: 'o1', now: () => _now));
      await press(t, find.text('Approve the order'));
      expect(find.textContaining('₦75,000.00 to Invented Supplies'), findsOneWidget);
      await press(t, find.text('Approve'));
      expect([find.text('On its way').evaluate().length, find.text('30 boxes to come').evaluate().length, find.text('Late').evaluate().length], [1, 1, 1]);
      await press(t, find.text('Cancel the order'));
      await press(t, find.text('Cancel the order').last);
      expect(find.text('Goods were already received on this order.'), findsOneWidget);
    });
  });

  group('receiving goods', () {
    late Rig rig;
    Future<void> open(WidgetTester t) async {
      rig = await _rig(t, _keeper);
      rig.server.routes['POST purchase-orders/o1/receipts'] = (r) => json({'data': {}}, 201);
      await _open(t, rig, ReceiveScreen(order: BuyOrder.fromJson(_order('partially_received', receive: true, items: [_line('i1', 'Gloves', 30, 10), _line('i2', 'Bin', 2, 0, expires: false), _line('i3', 'Tape', 5, 5)])), now: () => _now));
      await press(t, find.text('Where you put it'));
      await press(t, find.text('Ward cupboard').last);
    }

    testWidgets('two batches of one item, and what did not come stays open', (t) async {
      await open(t);
      expect([find.text('20 boxes still to come').evaluate().length, find.text('Tape').evaluate().length], [1, 0]);
      expect(ready(t, 'Put into stock'), isFalse);
      await type(t, 'How many', '12');
      expect(find.text('Write the batch number.'), findsOneWidget);
      await type(t, 'Batch number', 'N1');
      expect(find.text('This item needs an expiry date.'), findsOneWidget);
      await type(t, 'Expiry date', '08/2028');
      await press(t, find.text('Another batch of it'));
      await type(t, 'How many', '9', at: 1);
      expect(find.text('Write the batch number.'), findsOneWidget);
      await type(t, 'Batch number', 'n1', at: 1);
      await type(t, 'Expiry date', '09/2028', at: 1);
      expect(find.text('Only 20 boxes are still to come on this order.'), findsOneWidget);
      await type(t, 'How many', '8', at: 1);
      expect(find.text('The same batch is written twice.'), findsOneWidget);
      await type(t, 'Batch number', 'N2', at: 1);
      await press(t, find.text('Put into stock'));
      expect(sent(rig, 'POST purchase-orders/o1/receipts'), {'location_id': 'ward', 'lines': [
        {'po_item_id': 'l-i1', 'quantity': 12, 'batch_number': 'N1', 'expiry_date': '2028-08-31'},
        {'po_item_id': 'l-i1', 'quantity': 8, 'batch_number': 'N2', 'expiry_date': '2028-09-30'},
      ]});
      expect(find.text('said: The goods are in stock at Ward cupboard. The rest is still to come.'), findsOneWidget);
    });

    testWidgets('something without a batch or a date needs neither', (t) async {
      await open(t);
      await type(t, 'How many', '2', at: 1);
      await press(t, find.text('Put into stock'));
      expect(sent(rig, 'POST purchase-orders/o1/receipts')['lines'], [{'po_item_id': 'l-i2', 'quantity': 2, 'batch_number': 'DEFAULT'}]);
    });
  });

  testWidgets('a supplier is added, changed and no longer ordered from', (t) async {
    final rig = await _rig(t, _keeper);
    rig.server.routes['POST suppliers'] = (r) => json({'data': {}}, 201);
    rig.server.routes['PATCH suppliers/s1'] = (r) => json({'data': {}});
    await _show(t, rig, InventoryScreen(part: 'suppliers', now: () => _now));
    await press(t, find.text('New supplier'));
    await type(t, 'Name', 'New Supplies');
    await type(t, 'Email (optional)', 'nobody');
    expect(find.text('Check the email address.'), findsOneWidget);
    await type(t, 'Email (optional)', 'orders@new.example');
    await press(t, find.text('Add the supplier'));
    expect(sent(rig, 'POST suppliers'), {'name': 'New Supplies', 'contact_name': null, 'phone': null, 'email': 'orders@new.example', 'address': null});
    await press(t, find.text('Change'));
    expect(find.widgetWithText(TextField, 'Name'), findsNothing);
    await type(t, 'Phone (optional)', '0800 000 0000');
    await press(t, find.text('Save'));
    expect(sent(rig, 'PATCH suppliers/s1')['phone'], '0800 000 0000');
    await press(t, find.text('Stop'));
    await press(t, find.text('Stop ordering'));
    expect(sent(rig, 'PATCH suppliers/s1'), {'is_active': false});
    expect(find.text('No new orders go to Invented Supplies.'), findsOneWidget);
  });
}

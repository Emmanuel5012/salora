import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/features/appointments/appointment_repository.dart';
import 'package:salora_staff/features/billing/billing_repository.dart';
import 'package:salora_staff/features/billing/invoice_list_screen.dart';
import 'package:salora_staff/features/billing/invoice_screen.dart';
import 'package:salora_staff/features/billing/money.dart';
import 'package:salora_staff/features/home/home_screen.dart';

import 'helpers.dart';

Map<String, dynamic> inv(String id, String status, {int total = 1000000, int paid = 0, int subtotal = 1000000, int discount = 0, String? number, String name = 'Ada Okafor', List<Map<String, dynamic>> items = const [], List<Map<String, dynamic>> payments = const [], String? voidReason, String? discountReason}) {
  final balance = status == 'issued' ? total - paid : 0;
  return {
    'id': id, 'facility_id': 'f1', 'patient_id': 'p1', 'number': number, 'status': status, 'currency': 'NGN', 'subtotal_minor': subtotal, 'discount_minor': discount, 'discount_reason': discountReason,
    'total_minor': total, 'paid_minor': paid, 'insurer_minor': 0, 'balance_minor': balance, 'void_reason': voidReason,
    'payment_status': status != 'issued' ? null : (paid >= total ? 'paid' : paid > 0 ? 'partial' : 'unpaid'),
    'patient': {'id': 'p1', 'mrn': 'MRN-1', 'name': name}, 'items': items, 'payments': payments, 'claims': [],
  };
}

Map<String, dynamic> line(String id, String description, {double qty = 1, int price = 500000}) => {'id': id, 'description': description, 'quantity': '$qty', 'unit_price_minor': price, 'line_total_minor': (qty * price).round()};

Map<String, dynamic> payment(String receipt, int amount, {String method = 'cash', String? reference}) => {'receipt_number': receipt, 'method': method, 'amount_minor': amount, 'reference': reference, 'received_at': '2027-03-02T09:00:00Z'};

const _manager = ['billing.view', 'billing.manage'];
const _cashier = ['billing.view', 'payments.take'];

void size(WidgetTester t) {
  t.view.physicalSize = const Size(800, 3000);
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
}

Future<void> openInvoice(WidgetTester t, Rig rig) async {
  size(t);
  await t.pumpWidget(appWith(rig.session, InvoiceScreen(key: UniqueKey(), invoiceId: 'inv1')));
  await t.pumpAndSettle();
}

void main() {
  group('money', () {
    test('kobo are shown as naira with grouping and two decimals', () {
      expect(formatNaira(0), '₦0.00');
      expect(formatNaira(5), '₦0.05');
      expect(formatNaira(100), '₦1.00');
      expect(formatNaira(123456789), '₦1,234,567.89');
      expect(formatNaira(1000000), '₦10,000.00');
      expect(formatNaira(-250), '-₦2.50');
    });

    test('what a person types becomes whole kobo, and anything doubtful is refused', () {
      expect(parseNaira('5000'), 500000);
      expect(parseNaira('5,000.5'), 500050);
      expect(parseNaira(' ₦ 2500.25 '), 250025);
      expect(parseNaira('0.01'), 1);
      expect(parseNaira('0'), isNull);
      expect(parseNaira('-5'), isNull);
      expect(parseNaira('12.345'), isNull, reason: 'Fractions of a kobo do not exist.');
      expect(parseNaira('abc'), isNull);
      expect(parseNaira(''), isNull);
      expect(parseNaira('1e5'), isNull);
    });

    test('quantities follow the server rule (up to 3 decimals, positive)', () {
      expect(validQuantity('1'), true);
      expect(validQuantity('0.5'), true);
      expect(validQuantity('2.125'), true);
      expect(validQuantity('0'), false);
      expect(validQuantity('1.2345'), false);
      expect(validQuantity('-1'), false);
      expect(validQuantity(''), false);
    });
  });

  test('an invoice is read with its lines, payments and totals', () {
    final d = InvoiceDetail.fromJson(inv('inv1', 'issued', number: 'INV-0001', total: 900000, paid: 400000, subtotal: 1000000, discount: 100000, items: [line('l1', 'Consultation', price: 1000000)], payments: [payment('RCT-1', 400000)]));
    expect(d.balanceMinor, 500000);
    expect(d.row.paymentStatus, 'partial');
    expect(d.items.single.lineTotalMinor, 1000000);
    expect(d.payments.single.receipt, 'RCT-1');
    expect(d.isIssued, true);
  });

  group('the invoice list', () {
    testWidgets('shows what is still to collect, with the balance, and asks the server for the right set', (t) async {
      size(t);
      final rig = await readyRig(_cashier);
      rig.server.routes['GET invoices'] = (r) => json({'data': r.url.queryParameters['status'] == 'draft'
          ? [inv('d1', 'draft', name: 'Bola Adeyemi')]
          : [inv('inv1', 'issued', number: 'INV-0001', total: 1000000, paid: 250000), inv('inv2', 'issued', number: 'INV-0002', total: 500000, paid: 500000, name: 'Chidi Eze')]});
      await t.pumpWidget(appWith(rig.session, InvoiceListScreen(key: UniqueKey())));
      await t.pumpAndSettle();
      expect(rig.server.last('GET invoices').url.queryParameters['unpaid'], '1');
      expect(find.text('Ada Okafor'), findsOneWidget);
      for (final words in ['INV-0001', 'Part paid', '₦7,500.00 due']) {
        expect(find.text(words), findsOneWidget, reason: words);
      }
      expect(find.text('₦10,000.00'), findsOneWidget);
      expect(find.text('INV-0002'), findsOneWidget);
      expect(find.text('Paid'), findsOneWidget);
      expect(find.textContaining(' due'), findsOneWidget, reason: 'Nothing is due on the paid one.');

      await t.tap(find.text('Drafts'));
      await t.pumpAndSettle();
      expect(rig.server.last('GET invoices').url.queryParameters['status'], 'draft');
      expect(find.text('Bola Adeyemi'), findsOneWidget);
      await t.tap(find.text('All'));
      await t.pumpAndSettle();
      expect(rig.server.last('GET invoices').url.queryParameters.containsKey('status'), false);
      expect(rig.server.last('GET invoices').url.queryParameters.containsKey('unpaid'), false);
    });

    testWidgets('an empty list and a failed load are explained; New invoice is for people who manage billing', (t) async {
      size(t);
      final rig = await readyRig(_cashier);
      rig.server.routes['GET invoices'] = (r) => json({'data': []});
      await t.pumpWidget(appWith(rig.session, InvoiceListScreen(key: UniqueKey())));
      await t.pumpAndSettle();
      expect(find.text('Nothing is waiting to be collected.'), findsOneWidget);
      expect(find.text('New invoice'), findsNothing);

      final manager = await readyRig(_manager);
      manager.server.routes['GET invoices'] = (r) => json({'data': []});
      await t.pumpWidget(appWith(manager.session, InvoiceListScreen(key: UniqueKey())));
      await t.pumpAndSettle();
      expect(find.text('New invoice'), findsOneWidget);

      final broken = await readyRig(_cashier);
      await t.pumpWidget(appWith(broken.session, InvoiceListScreen(key: UniqueKey())));
      await t.pumpAndSettle();
      expect(find.textContaining('No route in test'), findsOneWidget);
    });

    testWidgets('a new invoice: choose the patient, then it opens as a draft', (t) async {
      size(t);
      final rig = await readyRig(['billing.view', 'billing.manage', 'patients.view']);
      rig.server.routes['GET invoices'] = (r) => json({'data': []});
      rig.server.routes['GET patients'] = (r) => json({'data': [{'id': 'p1', 'mrn': 'MRN-1', 'name': 'Ada Okafor', 'date_of_birth': '1990-01-01', 'sex': 'female', 'status': 'active'}]});
      rig.server.routes['POST invoices'] = (r) => json({'data': inv('inv1', 'draft')}, 201);
      rig.server.routes['GET invoices/inv1'] = (r) => json({'data': inv('inv1', 'draft')});
      await t.pumpWidget(appWith(rig.session, InvoiceListScreen(key: UniqueKey(), facilities: [FacilityInfo('f1', 'Main Hospital')])));
      await t.pumpAndSettle();
      await t.tap(find.text('New invoice'));
      await t.pumpAndSettle();
      await t.enterText(find.byType(TextField), 'Ada');
      await t.pump(const Duration(milliseconds: 600));
      await t.pumpAndSettle();
      await t.tap(find.text('Ada Okafor'));
      await t.pumpAndSettle();
      expect(jsonDecodeMap(rig.server.last('POST invoices').body), {'patient_id': 'p1', 'facility_id': 'f1'});
      expect(find.text('No charges yet.'), findsOneWidget);
    });

    testWidgets('the Billing tile is for people who may view billing', (t) async {
      final yes = await readyRig(['billing.view']);
      await t.pumpWidget(appWith(yes.session, const HomeScreen()));
      await t.pumpAndSettle();
      expect(find.text('Billing'), findsOneWidget);
      final no = await readyRig(['patients.view']);
      await t.pumpWidget(appWith(no.session, const HomeScreen()));
      await t.pumpAndSettle();
      expect(find.text('Billing'), findsNothing);
    });
  });

  group('building a draft', () {
    testWidgets('lines and totals are shown, a line can be removed, and who sees the buttons follows the permission', (t) async {
      final rig = await readyRig(_manager);
      var removed = false;
      rig.server.routes['GET invoices/inv1'] = (r) => json({'data': inv('inv1', 'draft', total: removed ? 0 : 1000000, items: removed ? [] : [line('l1', 'General consultation', price: 500000, qty: 2)])});
      rig.server.routes['DELETE invoices/inv1/items/l1'] = (r) {
        removed = true;
        return json({'data': inv('inv1', 'draft', items: [])});
      };
      await openInvoice(t, rig);
      expect(find.text('General consultation'), findsOneWidget);
      expect(find.text('2 × ₦5,000.00'), findsOneWidget);
      expect(find.text('₦10,000.00'), findsNWidgets(3), reason: 'Line total, subtotal and total.');
      expect(find.text('Add a service'), findsOneWidget);
      await t.tap(find.byTooltip('Remove General consultation'));
      await t.pumpAndSettle();
      expect(rig.server.requests.where((r) => r.method == 'DELETE'), hasLength(1));
      expect(find.text('No charges yet.'), findsOneWidget);

      final cashier = await readyRig(_cashier);
      cashier.server.routes['GET invoices/inv1'] = (r) => json({'data': inv('inv1', 'draft', items: [line('l1', 'General consultation')])});
      await openInvoice(t, cashier);
      expect(find.text('Add a service'), findsNothing);
      expect(find.text('Issue invoice'), findsNothing);
      expect(find.byTooltip('Remove General consultation'), findsNothing);
    });

    testWidgets('adding a service sends its id and quantity; the list of services shows prices', (t) async {
      final rig = await readyRig(_manager);
      rig.server.routes['GET invoices/inv1'] = (r) => json({'data': inv('inv1', 'draft')});
      rig.server.routes['GET billable-services'] = (r) => json({'data': [
            {'id': 's1', 'code': 'CONSULT', 'name': 'General consultation', 'price_minor': 500000, 'is_active': true},
            {'id': 's2', 'code': 'OLD', 'name': 'Withdrawn service', 'price_minor': 1000, 'is_active': false},
          ]});
      rig.server.routes['POST invoices/inv1/items'] = (r) => json({'data': inv('inv1', 'draft')}, 201);
      await openInvoice(t, rig);
      await t.tap(find.text('Add a service'));
      await t.pumpAndSettle();
      expect(find.text('Withdrawn service'), findsNothing);
      expect(find.text('₦5,000.00'), findsOneWidget);
      final add = find.widgetWithText(FilledButton, 'Add');
      expect(t.widget<FilledButton>(add).onPressed, isNull, reason: 'Nothing chosen yet.');
      await t.tap(find.text('General consultation'));
      await t.pump();
      await t.enterText(find.widgetWithText(TextField, 'Quantity'), '1.2345');
      await t.pump();
      expect(t.widget<FilledButton>(add).onPressed, isNull, reason: 'More than 3 decimals.');
      await t.enterText(find.widgetWithText(TextField, 'Quantity'), '2');
      await t.pump();
      await t.tap(add);
      await t.pumpAndSettle();
      expect(jsonDecodeMap(rig.server.last('POST invoices/inv1/items').body), {'type': 'service', 'source_id': 's1', 'quantity': '2'});
      expect(find.text('General consultation added.'), findsOneWidget);
    });

    testWidgets('another charge needs a description and a valid price, and the price is sent in whole kobo', (t) async {
      final rig = await readyRig(_manager);
      rig.server.routes['GET invoices/inv1'] = (r) => json({'data': inv('inv1', 'draft')});
      rig.server.routes['POST invoices/inv1/items'] = (r) => json({'data': inv('inv1', 'draft')}, 201);
      await openInvoice(t, rig);
      await t.tap(find.text('Add another charge'));
      await t.pumpAndSettle();
      final add = find.widgetWithText(FilledButton, 'Add');
      expect(t.widget<FilledButton>(add).onPressed, isNull);
      await t.enterText(find.widgetWithText(TextField, 'What is it for?'), 'Wound dressing');
      await t.enterText(find.widgetWithText(TextField, 'Price each (₦)'), '2500.555');
      await t.pump();
      expect(find.textContaining('Enter an amount like'), findsOneWidget);
      expect(t.widget<FilledButton>(add).onPressed, isNull);
      await t.enterText(find.widgetWithText(TextField, 'Price each (₦)'), '2,500.50');
      await t.pump();
      await t.tap(add);
      await t.pumpAndSettle();
      expect(jsonDecodeMap(rig.server.last('POST invoices/inv1/items').body), {'type': 'manual', 'description': 'Wound dressing', 'category': 'other', 'quantity': '1', 'unit_price_minor': 250050});
    });

    testWidgets('a discount needs a reason of 10 characters and cannot exceed the subtotal', (t) async {
      final rig = await readyRig(_manager);
      rig.server.routes['GET invoices/inv1'] = (r) => json({'data': inv('inv1', 'draft', items: [line('l1', 'Consultation', price: 1000000)])});
      rig.server.routes['PUT invoices/inv1/discount'] = (r) => json({'data': inv('inv1', 'draft')});
      await openInvoice(t, rig);
      await t.tap(find.text('Discount'));
      await t.pumpAndSettle();
      final go = find.widgetWithText(FilledButton, 'Set discount');
      await t.enterText(find.widgetWithText(TextField, 'Discount amount (₦)'), '20000');
      await t.pump();
      expect(find.textContaining('More than the subtotal'), findsOneWidget);
      expect(t.widget<FilledButton>(go).onPressed, isNull);
      await t.enterText(find.widgetWithText(TextField, 'Discount amount (₦)'), '1000');
      await t.pump();
      expect(t.widget<FilledButton>(go).onPressed, isNull, reason: 'No reason yet.');
      await t.enterText(find.widgetWithText(TextField, 'Reason'), 'Too short');
      await t.pump();
      expect(t.widget<FilledButton>(go).onPressed, isNull, reason: '9 characters: the server needs 10.');
      await t.enterText(find.widgetWithText(TextField, 'Reason'), 'Staff discount');
      await t.pump();
      await t.tap(go);
      await t.pumpAndSettle();
      expect(jsonDecodeMap(rig.server.last('PUT invoices/inv1/discount').body), {'amount_minor': 100000, 'reason': 'Staff discount'});
    });

    testWidgets('issuing asks first; voiding needs a reason; the server\'s refusal is shown and stays', (t) async {
      final rig = await readyRig(_manager);
      rig.server.routes['GET invoices/inv1'] = (r) => json({'data': inv('inv1', 'draft', items: [line('l1', 'Consultation', price: 1000000)])});
      rig.server.routes['POST invoices/inv1/issue'] = (r) => json({'error': {'code': 'invoice_empty', 'message': 'An invoice needs at least one charged line and a positive total.'}}, 422);
      await openInvoice(t, rig);
      await t.tap(find.text('Issue invoice'));
      await t.pumpAndSettle();
      expect(find.textContaining('Once issued the lines and prices are fixed'), findsOneWidget);
      await t.tap(find.widgetWithText(FilledButton, 'Issue'));
      await t.pumpAndSettle();
      expect(find.textContaining('needs at least one charged line'), findsOneWidget);

      rig.server.routes['POST invoices/inv1/void'] = (r) => json({'data': inv('inv1', 'void')});
      await t.tap(find.text('Void invoice'));
      await t.pumpAndSettle();
      final go = find.widgetWithText(FilledButton, 'Void invoice');
      await t.enterText(find.byType(TextField), 'too short');
      await t.pump();
      expect(t.widget<FilledButton>(go).onPressed, isNull);
      await t.enterText(find.byType(TextField), 'Raised for the wrong patient');
      await t.pump();
      await t.tap(go);
      await t.pumpAndSettle();
      expect(jsonDecodeMap(rig.server.last('POST invoices/inv1/void').body), {'reason': 'Raised for the wrong patient'});
    });
  });

  group('taking a payment', () {
    Future<Rig> issuedRig({int total = 1000000, int paid = 0}) async {
      final rig = await readyRig(_cashier);
      rig.server.routes['GET invoices/inv1'] = (r) => json({'data': inv('inv1', 'issued', number: 'INV-0001', total: total, paid: paid, items: [line('l1', 'Consultation', price: total)], payments: [if (paid > 0) payment('RCT-1', paid)])});
      return rig;
    }

    testWidgets('the amount starts at what is due, cannot exceed it, and a card or transfer needs a reference', (t) async {
      final rig = await issuedRig();
      await openInvoice(t, rig);
      expect(find.text('Take payment (₦10,000.00 due)'), findsOneWidget);
      await t.tap(find.text('Take payment (₦10,000.00 due)'));
      await t.pumpAndSettle();
      expect(t.widget<TextField>(find.widgetWithText(TextField, 'Amount received (₦)')).controller!.text, '10000.00');
      final record = find.widgetWithText(FilledButton, 'Record ₦10,000.00');
      expect(t.widget<FilledButton>(record).onPressed, isNotNull);

      await t.enterText(find.widgetWithText(TextField, 'Amount received (₦)'), '10000.01');
      await t.pump();
      expect(find.text('More than is due'), findsOneWidget);
      await t.enterText(find.widgetWithText(TextField, 'Amount received (₦)'), '4000');
      await t.tap(find.text('Cash'));
      await t.pumpAndSettle();
      await t.tap(find.text('Card (POS machine)').last);
      await t.pumpAndSettle();
      expect(t.widget<FilledButton>(find.widgetWithText(FilledButton, 'Record ₦4,000.00')).onPressed, isNull, reason: 'A card payment needs its reference.');
      await t.enterText(find.widgetWithText(TextField, 'Reference (receipt or transfer number)'), 'POS-778812');
      await t.pump();
      expect(t.widget<FilledButton>(find.widgetWithText(FilledButton, 'Record ₦4,000.00')).onPressed, isNotNull);
    });

    testWidgets('recording sends whole kobo with a fresh idempotency key and reports the receipt', (t) async {
      final rig = await issuedRig();
      rig.server.routes['POST invoices/inv1/payments'] = (r) {
        rig.server.routes['GET invoices/inv1'] = (r) => json({'data': inv('inv1', 'issued', number: 'INV-0001', total: 1000000, paid: 400000, payments: [payment('RCT-9', 400000, method: 'card_pos', reference: 'POS-778812')])});
        return json({'data': {'receipt_number': 'RCT-9'}, 'replayed': false}, 201);
      };
      await openInvoice(t, rig);
      await t.tap(find.text('Take payment (₦10,000.00 due)'));
      await t.pumpAndSettle();
      await t.enterText(find.widgetWithText(TextField, 'Amount received (₦)'), '4000');
      await t.tap(find.text('Cash'));
      await t.pumpAndSettle();
      await t.tap(find.text('Card (POS machine)').last);
      await t.pumpAndSettle();
      await t.enterText(find.widgetWithText(TextField, 'Reference (receipt or transfer number)'), 'POS-778812');
      await t.pump();
      await t.tap(find.widgetWithText(FilledButton, 'Record ₦4,000.00'));
      await t.pumpAndSettle();
      final req = rig.server.last('POST invoices/inv1/payments');
      expect(jsonDecodeMap(req.body), {'method': 'card_pos', 'amount_minor': 400000, 'reference': 'POS-778812'});
      final key = req.headers['Idempotency-Key']!;
      expect(key.length, inInclusiveRange(8, 80));
      expect(find.text('₦4,000.00 received (Card (POS machine)).'), findsOneWidget);
      expect(find.text('Take payment (₦6,000.00 due)'), findsOneWidget, reason: 'The balance reloaded.');
      expect(find.textContaining('Receipt RCT-9'), findsOneWidget);
    });

    testWidgets('a lost connection keeps the key: the same payment entered again cannot be recorded twice, a different one gets a new key', (t) async {
      final rig = await issuedRig();
      var calls = 0;
      rig.server.routes['POST invoices/inv1/payments'] = (r) {
        calls++;
        if (calls == 1) throw networkDown();
        return json({'data': {'receipt_number': 'RCT-9'}, 'replayed': calls == 2}, calls == 2 ? 200 : 201);
      };
      Future<void> enter(String amount) async {
        await t.tap(find.textContaining('Take payment ('));
        await t.pumpAndSettle();
        await t.enterText(find.widgetWithText(TextField, 'Amount received (₦)'), amount);
        await t.pump();
        await t.tap(find.widgetWithText(FilledButton, 'Record ₦${amount.replaceAllMapped(RegExp(r'\B(?=(\d{3})+(?!\d))'), (_) => ',')}.00'));
        await t.pumpAndSettle();
      }

      await openInvoice(t, rig);
      await enter('4000');
      expect(find.textContaining('not known whether this payment was recorded'), findsOneWidget);
      final first = rig.server.requests.where((r) => r.url.path.endsWith('/payments')).last.headers['Idempotency-Key'];

      await enter('4000');
      final second = rig.server.requests.where((r) => r.url.path.endsWith('/payments')).last.headers['Idempotency-Key'];
      expect(second, first, reason: 'The same payment retried after an unknown outcome uses the same key.');
      expect(find.textContaining('already been recorded'), findsOneWidget);

      calls = 5;
      await enter('3000');
      final third = rig.server.requests.where((r) => r.url.path.endsWith('/payments')).last.headers['Idempotency-Key'];
      expect(third, isNot(first), reason: 'A payment that is certainly a different one gets its own key.');
    });

    testWidgets('a definite refusal is shown and the next attempt starts clean', (t) async {
      final rig = await issuedRig();
      rig.server.routes['POST invoices/inv1/payments'] = (r) => json({'error': {'code': 'overpayment', 'message': 'The amount is more than the outstanding balance.', 'details': {'balance_minor': 600000}}}, 422);
      await openInvoice(t, rig);
      await t.tap(find.textContaining('Take payment ('));
      await t.pumpAndSettle();
      await t.tap(find.widgetWithText(FilledButton, 'Record ₦10,000.00'));
      await t.pumpAndSettle();
      expect(find.textContaining('more than the outstanding balance'), findsOneWidget);
      expect(find.textContaining('not known whether'), findsNothing);
    });

    testWidgets('who can take payment: only people with payments.take, only on an issued invoice with a balance', (t) async {
      final manager = await readyRig(_manager);
      manager.server.routes['GET invoices/inv1'] = (r) => json({'data': inv('inv1', 'issued', number: 'INV-1')});
      await openInvoice(t, manager);
      expect(find.textContaining('Take payment'), findsNothing);

      final paidUp = await issuedRig(total: 1000000, paid: 1000000);
      await openInvoice(t, paidUp);
      expect(find.textContaining('Take payment'), findsNothing);
      expect(find.text('Paid'), findsWidgets);

      final voided = await readyRig(_cashier);
      voided.server.routes['GET invoices/inv1'] = (r) => json({'data': inv('inv1', 'void', voidReason: 'Raised for the wrong patient')});
      await openInvoice(t, voided);
      expect(find.textContaining('Take payment'), findsNothing);
      expect(find.text('Void: Raised for the wrong patient'), findsOneWidget);
    });
  });
}

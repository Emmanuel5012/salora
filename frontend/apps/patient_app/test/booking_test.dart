import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'helpers.dart';

const _ref = 'patient/bookings/BK-ABCD2345';

Future<void> openBookForm(WidgetTester t) async {
  await t.tapText('Grace Hospital');
  await t.tapText('Book a time');
}

/// From the first step to the last, choosing a time and what the visit is for.
Future<void> fillIn(WidgetTester t, {String time = '10:00', String service = 'Blood test'}) async {
  await t.tapText(time);
  await t.tapText('Continue');
  await t.tapText(service);
  await t.tapText('Continue');
}

void main() {
  testWidgets('searching sends the words and the state; nothing found is said plainly', (t) async {
    final p = Phone();
    await p.start(t);
    await p.search(t);
    expect(find.text('1 place'), findsOneWidget);
    p.server.routes['GET public/facilities'] = (_) => json({'data': [], 'meta': {'total': 0}});
    await t.enterText(find.byType(TextField).first, 'dentist');
    await t.testTextInput.receiveAction(TextInputAction.search);
    await t.pumpAndSettle();
    await t.chip('All of Nigeria');
    await t.tapText('Oyo');
    final q = p.server.last('GET public/facilities').url.queryParameters;
    expect((q['q'], q['state']), ('dentist', 'Oyo'));
    expect(find.textContaining('Nothing found'), findsOneWidget);
  });

  testWidgets('a visitor signs in on the way, picks a time, and books', (t) async {
    final p = Phone(size: const Size(400, 1300));
    p.server.routes['POST patient/facilities/grace/bookings'] = (_) => json({'data': visit('new')}, 201);
    p.server.routes['GET $_ref'] = (_) => json({'data': visit('new')});
    await p.start(t);
    await openBookForm(t);
    await t.type('Email address', 'ngozi@example.test');
    await t.type('Password', password);
    await t.tapOn(find.widgetWithText(FilledButton, 'Sign in'));

    expect(find.text('Pick a time on Monday, 7 January'), findsOneWidget);
    expect(find.text('With Dr Invented'), findsOneWidget);
    await t.tapText('Continue');
    expect(find.text('Pick a time.'), findsOneWidget);
    await t.tapText('11:00');
    expect(find.text('Pick a time.'), findsNothing);
    await t.tapText('Continue');
    await t.tapText('Continue');
    expect(find.text('Choose what the visit is for.'), findsOneWidget);
    await t.tapText('Blood test');
    await t.tapText('Continue');
    expect(find.text('Monday, 7 January at 11:00'), findsOneWidget);
    expect(find.text('Blood test\nPay at the hospital'), findsOneWidget);
    await t.tapText('Book this time');
    expect(find.textContaining('Please agree'), findsOneWidget);
    expect(p.asked('POST patient/facilities/grace/bookings'), isFalse);
    await t.tapOn(find.byType(Checkbox));
    await t.tapText('Book this time');
    expect(bodyOf(p.server, 'POST patient/facilities/grace/bookings'), {'slot_id': 'slot10', 'service_id': 's2', 'consent': true});
    expect(find.text('Your booking is sent'), findsOneWidget);
    expect(find.textContaining('not final until the hospital confirms'), findsOneWidget);
    expect(find.text('Waiting for the hospital to confirm'), findsOneWidget);
  });

  testWidgets('changing the day forgets the time that was picked', (t) async {
    final p = Phone(token: 'T1', size: const Size(400, 1300));
    await p.start(t);
    await openBookForm(t);
    await t.tapText('10:00');
    await t.tapOn(find.bySemanticsLabel('Tuesday, 8 January, 1 free'));
    expect(find.text('0:30'), findsOneWidget);
    await t.tapText('Continue');
    expect(find.text('Pick a time.'), findsOneWidget);
  });

  testWidgets('going back keeps what was filled in, and leaves only from the first step', (t) async {
    final p = Phone(token: 'T1', size: const Size(400, 1300));
    await p.start(t);
    await t.tapText('Grace Hospital');
    await t.tapOn(find.bySemanticsLabel('Book Blood test'));
    await t.tapText('10:00');
    await t.tapText('Continue');
    expect(find.byIcon(Icons.radio_button_checked), findsOneWidget, reason: 'Chosen on the hospital page already.');
    await t.enterText(find.byType(TextField), 'I use a wheelchair');
    await t.tapText('Continue');
    expect(find.textContaining('Your note: I use a wheelchair'), findsOneWidget);
    await t.tapText('Change');                                                 // the last one: what the visit is for
    expect(find.text('I use a wheelchair'), findsOneWidget);
    await t.pageBack();
    await t.pumpAndSettle();
    expect(find.text('Pick a day'), findsOneWidget);
    expect(t.widget<ChoiceChip>(find.widgetWithText(ChoiceChip, '10:00')).selected, isTrue);
    await t.pageBack();
    await t.pumpAndSettle();
    expect(find.text('Services and tests'), findsOneWidget);
    expect(p.asked('POST patient/facilities/grace/bookings'), isFalse);
  });

  testWidgets('a time taken by someone else: the free times are loaded again and the person is told', (t) async {
    final p = Phone(token: 'T1', size: const Size(400, 1300));
    p.server.routes['POST patient/facilities/grace/bookings'] = (_) => json({'error': {'code': 'slot_unavailable', 'message': 'That time has just been taken. Please pick another.'}}, 409);
    await p.start(t);
    await openBookForm(t);
    await fillIn(t);
    await t.tapOn(find.byType(Checkbox));
    p.server.routes['GET patient/facilities/grace/slots'] = (_) => json({'data': [{'id': 'slot10', 'starts_at': '2030-01-07T10:00:00Z', 'doctor': null}]});
    await t.tapText('Book this time');
    expect(find.textContaining('just been taken'), findsOneWidget);
    expect(find.text('Pick a day'), findsOneWidget, reason: 'Back at the times, to pick another.');
    expect(find.text('10:00'), findsNothing);
    expect(find.text('11:00'), findsOneWidget);
    p.server.routes['POST patient/facilities/grace/bookings'] = (_) => json({'data': visit('unpaid', payment: 'unpaid', amount: 500000)}, 201);
    await t.tapText('11:00');
    await t.tapText('Continue');
    await t.tapText('Continue');
    await t.tapText('Book this time');
    expect(find.text('Your time is kept for you'), findsOneWidget, reason: 'What was filled in before is still there.');
    expect(find.text('Pay ₦5,000.00'), findsOneWidget);
  });

  testWidgets('paying opens the payment page outside the app, and coming back asks the server', (t) async {
    final p = Phone(token: 'T1');
    p.server.routes['GET patient/appointments'] = (_) => json(records([visit('unpaid', payment: 'unpaid', amount: 500000)]));
    p.server.routes['GET $_ref'] = (_) => json({'data': visit('unpaid', payment: 'unpaid', amount: 500000)});
    p.server.routes['POST $_ref/pay'] = (_) => json({'data': {'checkout_url': 'https://checkout.example.test/x'}});
    p.server.routes['POST $_ref/check-payment'] = (_) => json({'data': visit('new', payment: 'paid', amount: 500000)});
    await p.start(t);
    await t.tab('Appointments');
    await t.tapText('Monday, 7 January at 10:00');
    expect(find.textContaining('until 11:30'), findsOneWidget);

    // Coming back to the app without having opened the payment page asks nothing.
    t.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    t.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await t.pumpAndSettle();
    expect(p.asked('POST $_ref/check-payment'), isFalse);

    await t.tapText('Pay ₦5,000.00');
    expect(p.openedPages, [Uri.parse('https://checkout.example.test/x')]);
    t.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    t.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await t.pumpAndSettle();
    expect(find.text('₦5,000.00. Paid'), findsOneWidget);
    expect(find.textContaining('Pay ₦'), findsNothing);
  });

  testWidgets('a payment address that is not https is never opened', (t) async {
    final p = Phone(token: 'T1');
    p.server.routes['GET patient/appointments'] = (_) => json(records([visit('unpaid', payment: 'unpaid', amount: 500000)]));
    p.server.routes['GET $_ref'] = (_) => json({'data': visit('unpaid', payment: 'unpaid', amount: 500000)});
    p.server.routes['POST $_ref/pay'] = (_) => json({'data': {'checkout_url': 'intent://x'}});
    await p.start(t);
    await t.tab('Appointments');
    await t.tapText('Monday, 7 January at 10:00');
    await t.tapText('Pay ₦5,000.00');
    expect(p.openedPages, isEmpty);
    expect(find.textContaining('could not be opened'), findsOneWidget);
  });

  testWidgets('cancelling asks first, and says who returns the money', (t) async {
    final p = Phone(token: 'T1');
    p.server.routes['GET patient/appointments'] = (_) => json(records([visit('confirmed', payment: 'paid', amount: 500000)]));
    p.server.routes['GET $_ref'] = (_) => json({'data': visit('confirmed', payment: 'paid', amount: 500000)});
    p.server.routes['POST $_ref/cancel'] = (_) => json({'data': visit('cancelled', payment: 'refund_due', amount: 500000, canCancel: false)});
    await p.start(t);
    await t.tab('Appointments');
    await t.tapText('Monday, 7 January at 10:00');
    await t.tapText('Cancel this booking');
    expect(find.textContaining('returns your money itself'), findsOneWidget);
    await t.tapText('Keep it');
    expect(p.asked('POST $_ref/cancel'), isFalse);
    await t.tapText('Cancel this booking');
    await t.tapText('Cancel booking');
    expect(find.text('Cancelled'), findsOneWidget);
    expect(find.textContaining('owes you this money back'), findsOneWidget);
    expect(find.text('Cancel this booking'), findsNothing);
  });

  testWidgets('a hospital without online booking offers a call instead', (t) async {
    final p = Phone(size: const Size(400, 1300));
    p.server.routes['GET public/facilities/grace'] = (_) => json({'data': {...card, 'online_booking': false, 'services': [], 'providers': []}});
    await p.start(t);
    await t.tapText('Grace Hospital');
    expect(find.text('Book a time'), findsNothing);
    await t.tapText('Call 08030000000');
    expect(p.openedPages.single.toString(), 'tel:08030000000');
  });
}

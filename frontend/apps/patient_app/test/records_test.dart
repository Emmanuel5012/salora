import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'helpers.dart';

final _lab = {
  'number': 'LAB-1', 'test': 'Full blood count', 'hospital': 'Grace Hospital', 'requested_at': '2030-01-01T08:00:00Z', 'released_at': '2030-01-02T08:00:00Z', 'message': 'Come and see me.', 'culture': null,
  'results': [
    {'name': 'Haemoglobin', 'value': '9.1', 'unit': 'g/dL', 'usual_range': '12.0 - 15.5', 'outside_range': true},
    {'name': 'White cells', 'value': '6.2', 'unit': '10^9/L', 'usual_range': '4.0 - 11.0', 'outside_range': false},
  ],
};
final _bill = {
  'number': 'INV-7', 'hospital': 'Grace Hospital', 'date': '2030-01-02', 'currency': 'NGN', 'total_minor': 1200000, 'credited_minor': 0, 'insurer_minor': 200000, 'paid_minor': 300000, 'balance_minor': 700000,
  'items': [{'description': 'Consultation', 'quantity': 1, 'total_minor': 1200000}], 'payments': [],
};
final _prescription = {
  'number': 'RX-3', 'status': 'issued', 'hospital': 'Grace Hospital', 'prescribed_by': 'Dr Invented', 'date': '2030-01-02', 'valid_until': '2030-02-01',
  'items': [{'medicine': 'Amoxicillin 500 mg', 'dose': '1 capsule', 'route': 'oral', 'frequency': 'three times a day', 'duration_days': 7, 'quantity': 21, 'instructions': 'After food'}, {'medicine': 'Aspirin 75 mg', 'dose': '1 tablet', 'route': 'oral', 'frequency': 'once a day', 'duration_days': 30, 'quantity': 30, 'instructions': null, 'stopped_at': '2030-01-04T10:00:00Z'}],
};

void main() {
  testWidgets('with no hospital connected, the way to connect is explained', (t) async {
    final p = Phone(token: 'T1');
    await p.start(t);
    await t.tab('My records');
    expect(find.text('No hospital is connected yet'), findsOneWidget);
    await t.tapText('How to connect');
    expect(find.text('Get a code'), findsOneWidget);
  });

  testWidgets('connected but empty says which hospital has nothing', (t) async {
    final p = Phone(token: 'T1')..server.routes['GET patient/prescriptions'] = (_) => json(records([]));
    await p.start(t);
    await t.tab('My records');
    expect(find.text('No prescriptions from Grace Hospital yet.'), findsOneWidget);
  });

  testWidgets('prescriptions, bills and lab results are shown in plain words', (t) async {
    final p = Phone(token: 'T1');
    p.server.routes['GET patient/prescriptions'] = (_) => json(records([_prescription]));
    p.server.routes['GET patient/bills'] = (_) => json(records([_bill]));
    p.server.routes['GET patient/lab-results'] = (_) => json(records([_lab]));
    await p.start(t);
    await t.tab('My records');
    expect(find.text('1 capsule, oral, three times a day, for 7 days'), findsOneWidget);
    expect(find.text('Written by your doctor'), findsOneWidget);
    expect(find.text('1 February 2030'), findsOneWidget);
    expect(find.text('Stopped on 4 January 2030: do not take it any more'), findsOneWidget, reason: 'Only the medicine that was stopped.');
    await t.tapText('Bills');
    expect(find.text('₦7,000.00 to pay'), findsOneWidget);
    expect(find.text('-₦2,000.00'), findsOneWidget);
    await t.tapText('Lab results');
    expect(find.text('9.1 g/dL'), findsOneWidget);
    expect(find.text('Outside the usual range'), findsOneWidget, reason: 'Said in words, and only for the value it is about.');
    expect(find.text('From your clinician: Come and see me.'), findsOneWidget);
  });

  testWidgets('everything fits a small phone with large text', (t) async {
    final p = Phone(token: 'T1', size: const Size(320, 568));
    p.server.routes['GET patient/appointments'] = (_) => json(records([visit('declined'), visit('completed', at: '2020-01-01T09:00:00Z', reference: null)]));
    p.server.routes['GET patient/prescriptions'] = (_) => json(records([_prescription]));
    p.server.routes['GET patient/bills'] = (_) => json(records([_bill]));
    p.server.routes['GET patient/lab-results'] = (_) => json(records([_lab]));
    await p.start(t, textScale: 1.6);                  // an overflow anywhere below fails the test
    for (final tab in ['Appointments', 'My records', 'Account']) {
      await t.tab(tab);
    }
    await t.tab('My records');
    for (final tab in ['Bills', 'Lab results']) {
      await t.tapOn(find.descendant(of: find.byType(TabBar), matching: find.text(tab)));
    }
    // Lists build only what is near the screen, so scroll to each thing first.
    Future<void> scrollTo(String text) async {
      await t.dragUntilVisible(find.text(text), find.byWidgetPredicate((w) => w is ListView && w.scrollDirection == Axis.vertical).last, const Offset(0, -150));
      await t.pumpAndSettle();
    }

    await t.tab('Home');
    await scrollTo('How booking works');
    await t.drag(find.byType(ListView).last, const Offset(0, 5000));
    await t.pumpAndSettle();
    await p.search(t);
    await scrollTo('Grace Hospital');
    await t.tapText('Grace Hospital');
    await scrollTo('Opening hours');
    await t.tapText('Book a time');
    await scrollTo('10:00');
    await t.tapText('10:00');
    await t.tapText('Continue');
    await scrollTo('Blood test');
    await t.tapText('Blood test');
    await t.tapText('Continue');
    await scrollTo('With');
  });
}

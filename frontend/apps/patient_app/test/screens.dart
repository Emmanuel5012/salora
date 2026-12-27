import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_patient/screens/account.dart';
import 'package:salora_patient/screens/booking.dart';
import 'package:salora_patient/screens/connect.dart';
import 'package:salora_patient/screens/facility.dart';
import 'package:salora_patient/screens/find.dart';
import 'package:salora_patient/screens/records.dart';
import 'package:salora_patient/screens/register.dart';
import 'package:salora_patient/screens/sign_in.dart';

import 'helpers.dart';

const _name = 'Our Lady of Perpetual Help Specialist Hospital and Maternity, Umuahia North';
const _doctor = 'Dr Oluwadamilola Adeyemi-Okonkwo';
final _at = {'slug': 'grace', 'display_name': _name, 'city': 'Umuahia', 'state': 'Akwa Ibom', 'phone': '08030000000', 'verified': true};

Map<String, dynamic> _visit(String status, {String? payment, int? amount, String at = '2030-01-07T09:00:00Z', String reference = 'BK-ABCD2345', bool canCancel = true, String? message}) => {
      ...visit(status, payment: payment, amount: amount, at: at, reference: reference, canCancel: canCancel),
      'hospital': {'name': _name, 'slug': 'grace', 'phone': '08030000000', 'address': '14 Professor Chukwuemeka Odumegwu Avenue, Umuahia'},
      'service': 'Comprehensive antenatal consultation with ultrasound', 'doctor': _doctor, 'message': message,
    };

void _data(FakeServer s) {
  final hospitals = [_name, 'Grace Hospital'];
  final visits = [
    _visit('unpaid', payment: 'unpaid', amount: 1250000000, reference: 'BK-UNPAID22'),
    _visit('new', reference: 'BK-NEW22222'),
    _visit('confirmed', payment: 'paid', amount: 500000, reference: 'BK-SURE2222'),
    _visit('declined', reference: 'BK-NOTIME22', canCancel: false, message: 'The doctor is away that week. Please choose a day in the week after, or call us on the number above.'),
    _visit('completed', at: '2020-01-01T09:00:00Z', reference: 'BK-DONE2222', canCancel: false),
  ];
  s.routes.addAll({
    for (final v in visits) 'GET patient/bookings/${v['reference']}': (_) => json({'data': v}),
    'GET patient/appointments': (_) => json(records(visits, hospitals: hospitals)),
    'GET public/facilities': (_) => json({'data': [{...card, ..._at, 'emergency_services': true, 'summary': 'A made-up hospital with outpatient, laboratory, imaging, dental and maternity services, open every day of the week.'}, {...card, 'slug': 'other', 'verified': false, 'online_booking': false}], 'meta': {'total': 2, 'page': 1, 'per_page': 20}}),
    'GET public/facilities/grace': (_) => json({'data': {...card, ..._at, 'description': 'A made-up hospital. ' * 12, 'address_line': '14 Professor Chukwuemeka Odumegwu Avenue', 'emergency_services': true,
          'opening_hours': {for (final d in ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday']) d: '08:00-16:00', 'sunday': 'emergency'},
          'services': [
            {'id': 's1', 'name': 'Comprehensive antenatal consultation with ultrasound', 'category': 'maternity', 'description': 'With a midwife and a doctor.', 'prep_instructions': 'Drink a litre of water an hour before.', 'price_from_minor': 1250000000, 'online_price_minor': 1250000000},
            {'id': 's2', 'name': 'Blood test', 'price_from_minor': null, 'online_price_minor': null},
          ],
          'providers': [{'id': 'd1', 'title': 'Dr', 'full_name': 'Oluwadamilola Adeyemi-Okonkwo', 'specialty': 'Obstetrics and gynaecology', 'languages': ['English', 'Hausa', 'Igbo', 'Yoruba'], 'years_experience': 12}]}}),
    'GET public/doctors': (_) => json({'data': [{'doctor': {'id': 'd1', 'title': 'Dr', 'full_name': 'Oluwadamilola Adeyemi-Okonkwo', 'specialty': 'Obstetrics and gynaecology', 'bio': null, 'languages': ['English', 'Hausa', 'Igbo', 'Yoruba'], 'years_experience': 12, 'licence_body': 'MDCN'}, 'facility': _at}], 'meta': {'total': 1}}),
    'GET public/medicines': (_) => json({'data': [{'medicine': 'Artemether 20 mg and lumefantrine 120 mg dispersible tablets', 'requires_prescription': true, 'availability': 'low', 'as_of': '2026-01-01T08:00:00Z', 'facility': _at}], 'meta': {'total': 1}}),
    'GET public/services': (_) => json({'data': [{'service': {'id': 's', 'name': 'Comprehensive metabolic panel and full blood count', 'category': 'laboratory', 'description': 'Blood from the arm.', 'price_from_minor': 1250000000, 'prep_instructions': 'Do not eat for eight hours before.', 'turnaround_hours': 72}, 'facility': _at}], 'meta': {'total': 1}}),
    'GET patient/prescriptions': (_) => json(records([
          {'number': 'RX-3', 'status': 'issued', 'hospital': _name, 'prescribed_by': _doctor, 'date': '2030-01-02', 'valid_until': '2030-02-01', 'items': [
            {'medicine': 'Artemether 20 mg and lumefantrine 120 mg dispersible tablets', 'dose': '4 tablets', 'route': 'oral', 'frequency': 'twice a day', 'duration_days': 3, 'quantity': 24, 'instructions': 'After food, with a full glass of water'},
            {'medicine': 'Aspirin 75 mg', 'dose': '1 tablet', 'route': 'oral', 'frequency': 'once a day', 'duration_days': 30, 'quantity': 30, 'instructions': null, 'stopped_at': '2030-01-04T10:00:00Z'},
          ]},
        ], hospitals: hospitals)),
    'GET patient/bills': (_) => json(records([
          {'number': 'INV-0000007', 'hospital': _name, 'date': '2030-01-02', 'currency': 'NGN', 'total_minor': 1250000000, 'credited_minor': 100000, 'insurer_minor': 200000000, 'paid_minor': 300000, 'balance_minor': 1049600000,
           'items': [{'description': 'Comprehensive antenatal consultation with ultrasound', 'quantity': 2, 'total_minor': 1250000000}], 'payments': [{'method': 'bank_transfer', 'amount_minor': 300000, 'paid_at': '2030-01-02T09:00:00Z'}]},
        ], hospitals: hospitals)),
    'GET patient/lab-results': (_) => json(records([
          {'number': 'LAB-1', 'test': 'Comprehensive metabolic panel and full blood count', 'hospital': _name, 'requested_at': '2030-01-01T08:00:00Z', 'released_at': '2030-01-02T08:00:00Z', 'message': 'Please come and see me this week, and bring this result with you.', 'culture': null, 'results': [
            {'name': 'Mean corpuscular haemoglobin concentration', 'value': '29.1', 'unit': 'g/dL', 'usual_range': '32.0 - 36.0', 'outside_range': true},
            {'name': 'White cells', 'value': '6.2', 'unit': '10^9/L', 'usual_range': '4.0 - 11.0', 'outside_range': false},
          ]},
        ], hospitals: hospitals)),
    'POST patient/connect-code': (_) => json({'data': {'code': 'ABCD-2345', 'expires_at': '2030-01-07T09:10:00Z'}}),
  });
}

/// Opens every screen with data in it, long names included. Tall enough that everything on it is laid out; anything too wide fails the test.
Future<void> everyScreen(WidgetTester t, Size size, double text, Future<void> Function(String name) check) async {
  final p = Phone(token: 'T1', size: size);
  _data(p.server);
  Future<void> look(String name) async {
    expect(t.takeException(), isNull, reason: '"$name" at ${size.width.toInt()} wide, text x$text');
    expect(find.textContaining('No route in test'), findsNothing, reason: '"$name" must be checked with data in it');
    await check(name);
  }

  await p.start(t, textScale: text);
  await look('home');
  for (final tab in ['Appointments', 'My records', 'Account']) {
    await t.tab(tab);
    await look(tab);
  }
  final navigator = t.state<NavigatorState>(find.byType(Navigator).first);
  Future<void> show(String name, Widget screen, [Future<void> Function()? then]) async {
    navigator.push(MaterialPageRoute<void>(builder: (_) => screen)).ignore();
    await t.pumpAndSettle();
    await look(name);
    if (then != null) await then();
    navigator.popUntil((r) => r.isFirst);
    await t.pumpAndSettle();
  }

  for (final kind in FindKind.values) {
    await show('search ${kind.name}', FindScreen(kind: kind), () async {
      await t.enterText(find.byType(TextField).first, 'para');
      await t.testTextInput.receiveAction(TextInputAction.search);
      await t.pumpAndSettle();
      await look('search ${kind.name}, answered');
    });
  }
  for (final (i, name) in ['prescriptions', 'bills', 'lab results'].indexed) {
    await show(name, Scaffold(body: RecordsScreen(first: i)));
  }
  for (final reference in ['BK-UNPAID22', 'BK-NEW22222', 'BK-SURE2222', 'BK-NOTIME22', 'BK-DONE2222']) {
    await show('booking $reference', BookingScreen(reference: reference));
  }
  await show('connect', const ConnectScreen(), () async {
    await t.tapText('Get a code');
    await look('connect, with a code');
  });
  await show('phone number', const ChangePhoneScreen(current: '08031234567'));
  await show('password', const ChangePasswordScreen());
  await show('close the account', const CloseAccountScreen());
  await show('sign in', const SignInScreen(why: 'Sign in or create an account to book.'));
  await show('register', const RegisterScreen(), () async {
    await t.tapOn(find.widgetWithText(FilledButton, 'Create account'));
    await look('register, with mistakes');
  });
  await show('hospital', const FacilityScreen(slug: 'grace', name: _name), () async {
    await t.tapText('Book a time');
    await look('book: time');
    await t.tapText('10:00');
    await t.tapText('Continue');
    await look('book: reason');
    await t.tapText('Blood test');
    await t.tapText('Continue');
    await look('book: check');
  });
  await t.pumpWidget(const SizedBox());
}

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'helpers.dart';

Future<void> fillRegistration(WidgetTester t, {String pass = password}) async {
  await t.type('First name', 'Ngozi');
  await t.type('Last name', 'Tryout');
  await t.type('Email address', 'ngozi@example.test');
  await t.type('Mobile number', '0803 123 4567');
  await t.type('Password', pass);
  await t.tapOn(find.text('Date of birth'));
  await t.enterText(find.descendant(of: find.byType(Dialog), matching: find.byType(TextField)), '17/05/1990');
  await t.tapText('OK');
}

void main() {
  testWidgets('personal tabs ask for a sign-in, and nothing personal is requested before it', (t) async {
    final p = Phone();
    await p.start(t);
    for (final tab in ['Appointments', 'My records', 'Account']) {
      await t.tab(tab);
      expect(find.text('Create an account'), findsOneWidget);
    }
    expect(p.server.requests.where((r) => r.url.path.contains('/patient/')), isEmpty);
  });

  testWidgets('signing in keeps the token and shows the tab; a wrong password is explained', (t) async {
    final p = Phone();
    await p.start(t);
    await t.tab('Appointments');
    await t.tapText('Sign in');
    p.server.routes['POST patient/login'] = (_) => json({'error': {'code': 'invalid_credentials', 'message': 'The email address or password is wrong.'}}, 401);
    await t.type('Email address', 'ngozi@example.test');
    await t.type('Password', 'wrong');
    await t.tapOn(find.widgetWithText(FilledButton, 'Sign in'));
    expect(find.text('The email address or password is wrong.'), findsOneWidget);
    expect(p.store.token, isNull);

    p.server.routes['POST patient/login'] = (_) => json(opened);
    await t.type('Password', password);
    await t.tapOn(find.widgetWithText(FilledButton, 'Sign in'));
    expect(p.store.token, 'T1');
    expect(find.text('Coming up'), findsOneWidget);
    expect(p.server.last('GET patient/appointments').headers['Authorization'], 'Bearer T1');
  });

  testWidgets('registration checks the form first, then sends exactly what the API wants', (t) async {
    final p = Phone(size: const Size(400, 1400));
    await p.start(t);
    await t.tab('Account');
    await t.tapText('Create an account');
    await fillRegistration(t, pass: 'short');
    await t.tapText('Create account');
    expect(find.textContaining('Use at least 10 characters'), findsOneWidget);
    await t.type('Password', password);
    await t.tapText('Create account');
    expect(find.text('Choose your sex.'), findsOneWidget);
    await t.tapText('Female');
    await t.tapText('Create account');
    expect(find.textContaining('Please agree'), findsOneWidget);
    expect(p.asked('POST patient/register'), isFalse);

    await t.tapText('Read the privacy notice');
    expect(p.openedPages.single.path, '/privacy');
    await t.tapOn(find.byType(Checkbox));
    await t.tapText('Create account');
    expect(bodyOf(p.server, 'POST patient/register'), {
      'first_name': 'Ngozi', 'last_name': 'Tryout', 'email': 'ngozi@example.test', 'phone': '08031234567', 'date_of_birth': '1990-05-17', 'sex': 'female', 'password': password, 'consent': true, 'device_name': 'Salora app',
    });
    expect(find.text('Ngozi Tryout'), findsOneWidget);
  });

  testWidgets('someone under 18 cannot pick their date of birth', (t) async {
    final p = Phone(size: const Size(400, 1400));
    await p.start(t);
    await t.tab('Account');
    await t.tapText('Create an account');
    await t.tapOn(find.text('Date of birth'));
    await t.enterText(find.descendant(of: find.byType(Dialog), matching: find.byType(TextField)), '01/01/${DateTime.now().year - 10}');
    await t.tapText('OK');
    expect(find.textContaining('at least 18'), findsOneWidget);
  });

  testWidgets('a refused token signs the person out and closes the open screen', (t) async {
    final p = Phone(token: 'old');
    await p.start(t);
    await t.tab('Account');
    await t.tapText('Connect a hospital');
    p.server.routes['POST patient/connect-code'] = (_) => json({'error': {'code': 'unauthenticated', 'message': 'Unauthenticated.'}}, 401);
    await t.tapText('Get a code');
    expect(find.text('Get a code'), findsNothing);
    expect(find.text('Please sign in again.'), findsOneWidget);
    expect(p.store.token, isNull);
  });

  testWidgets('without a connection the person stays signed in and can try again', (t) async {
    final p = Phone(token: 'T1');
    p.server.slowRoutes['GET patient/me'] = (_) async => throw Exception('no network');
    await p.start(t);
    await t.tab('Account');
    expect(find.textContaining('Cannot reach the server'), findsOneWidget);
    expect(p.store.token, 'T1');
    p.server.slowRoutes.clear();
    await t.tapText('Try again');
    expect(find.text('Ngozi Tryout'), findsOneWidget);
  });

  testWidgets('the connect code is shown with the time it ends', (t) async {
    final p = Phone(token: 'T1')..server.routes['POST patient/connect-code'] = (_) => json({'data': {'code': 'ABCD-2345', 'expires_at': '2030-01-07T09:10:00Z'}});
    await p.start(t);
    await t.tab('Account');
    await t.tapText('Connect a hospital');
    await t.tapText('Get a code');
    expect(find.text('ABCD-2345'), findsOneWidget);
    expect(find.text('Works until 10:10'), findsOneWidget);
  });

  testWidgets('phone, password, sign out and closing the account', (t) async {
    final p = Phone(token: 'T1', size: const Size(400, 1200));
    p.server.routes['PATCH patient/me'] = (_) => json({'data': account});
    p.server.routes['POST patient/password'] = (_) => json({'data': {}});
    p.server.routes['POST patient/close-account'] = (_) => json({'error': {'code': 'has_bookings', 'message': 'Cancel your upcoming bookings first.'}}, 409);
    await p.start(t);
    await t.tab('Account');
    await t.tapText('Change mobile number');
    await t.type('Mobile number', '+234 805 000 0000');
    await t.tapText('Save');
    expect(bodyOf(p.server, 'PATCH patient/me'), {'phone': '08050000000'});

    await t.tapText('Change password');
    await t.type('Current password', password);
    await t.type('New password', 'another-made-up-2');
    await t.tapOn(find.widgetWithText(FilledButton, 'Change password'));
    expect(bodyOf(p.server, 'POST patient/password'), {'current_password': password, 'password': 'another-made-up-2'});

    await t.tapText('Close my account');
    await t.type('Your password', password);
    await t.tapText('Close my account for good');
    expect(find.text('Cancel your upcoming bookings first.'), findsOneWidget);
    expect(p.store.token, 'T1');
    p.server.routes['POST patient/close-account'] = (_) => json({'data': {}});
    await t.tapText('Close my account for good');
    expect(p.store.token, isNull);
    expect(find.text('Create an account'), findsOneWidget);
  });

  testWidgets('signing out works without a connection', (t) async {
    final p = Phone(token: 'T1', size: const Size(400, 1200))..server.slowRoutes['POST patient/logout'] = (_) async => throw Exception('no network');
    await p.start(t);
    await t.tab('Account');
    await t.tapText('Sign out');
    expect(p.store.token, isNull);
    expect(find.text('Create an account'), findsOneWidget);
  });
}

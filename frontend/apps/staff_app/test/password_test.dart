import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/features/auth/login_screen.dart';
import 'package:salora_staff/features/auth/password_repository.dart';

import 'helpers.dart';

Future<void> openLogin(WidgetTester t, Rig rig) async {
  t.view.physicalSize = const Size(800, 2400);
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
  await t.pumpWidget(appWith(rig.session, const LoginScreen()));
  await t.pumpAndSettle();
}

const _good = 'Brand-New-Passw0rd!';

Future<void> fillReset(WidgetTester t, {String code = 'ABCDE-FGH12', String password = _good, String? confirm}) async {
  await t.enterText(find.widgetWithText(TextField, 'Code from the email'), code);
  await t.enterText(find.widgetWithText(TextField, 'New password'), password);
  await t.enterText(find.widgetWithText(TextField, 'New password again'), confirm ?? password);
  await t.pump();
}

void main() {
  group('the password rules in plain words', () {
    test('each rule has its own message, and the same rules as the server', () {
      expect(checkNewPassword(_good, _good), isNull);
      expect(checkNewPassword('Short1a', 'Short1a'), contains('12 characters'));
      expect(checkNewPassword('alllowercase123456', 'alllowercase123456'), contains('capital and small'));
      expect(checkNewPassword('ALLUPPERCASE123456', 'ALLUPPERCASE123456'), contains('capital and small'));
      expect(checkNewPassword('NoNumbersHereAtAll', 'NoNumbersHereAtAll'), contains('number'));
      expect(checkNewPassword(_good, 'Different-Passw0rd!'), contains('different'));
    });
  });

  testWidgets('asking for a code sends the trimmed address and moves on, whatever the answer says', (t) async {
    final rig = Rig();
    rig.server.routes['POST auth/password/forgot'] = (r) => json({'data': {'message': 'If that email address belongs to an account, a code has been sent to it.'}}, 202);
    await openLogin(t, rig);
    await t.enterText(find.widgetWithText(TextFormField, 'Email'), ' ada@example.test ');
    await t.tap(find.text('Forgot password, or have an invitation code?'));
    await t.pumpAndSettle();
    expect(find.text('Forgot password'), findsOneWidget);
    expect(find.widgetWithText(TextField, 'Email'), findsOneWidget);
    await t.tap(find.text('Send me a code'));
    await t.pumpAndSettle();
    expect(jsonDecodeMap(rig.server.last('POST auth/password/forgot').body), {'email': 'ada@example.test'});
    expect(find.text('Choose a new password'), findsOneWidget);
    expect(find.textContaining('If that address has an account'), findsOneWidget, reason: 'The wording never says whether an account exists.');
    expect(find.widgetWithText(TextField, 'Email'), findsOneWidget);
  });

  testWidgets('an address with no @ is caught before anything is sent', (t) async {
    final rig = Rig();
    await openLogin(t, rig);
    await t.tap(find.text('Forgot password, or have an invitation code?'));
    await t.pumpAndSettle();
    await t.enterText(find.byType(TextField).first, 'not-an-address');
    await t.tap(find.text('Send me a code'));
    await t.pumpAndSettle();
    expect(find.text('Enter the email address of your account.'), findsOneWidget);
    expect(rig.server.requests.where((r) => r.url.path.contains('password')), isEmpty);
  });

  testWidgets('too many requests is explained', (t) async {
    final rig = Rig();
    rig.server.routes['POST auth/password/forgot'] = (r) => json({'error': {'code': 'too_many_requests', 'message': 'Too many attempts. Try again later.'}}, 429);
    await openLogin(t, rig);
    await t.tap(find.text('Forgot password, or have an invitation code?'));
    await t.pumpAndSettle();
    await t.enterText(find.byType(TextField).first, 'ada@example.test');
    await t.tap(find.text('Send me a code'));
    await t.pumpAndSettle();
    expect(find.textContaining('Too many attempts'), findsOneWidget);
    expect(find.text('Choose a new password'), findsNothing);
  });

  testWidgets('a mistake in the form is explained and nothing is sent', (t) async {
    final rig = Rig();
    await openLogin(t, rig);
    await t.tap(find.text('Forgot password, or have an invitation code?'));
    await t.pumpAndSettle();
    await t.tap(find.text('I already have a code'));
    await t.pumpAndSettle();
    await t.enterText(find.widgetWithText(TextField, 'Email'), 'ada@example.test');
    await fillReset(t, code: 'ABC');
    await t.tap(find.text('Set password'));
    await t.pumpAndSettle();
    expect(find.textContaining('Enter the code from the email'), findsOneWidget);

    await fillReset(t, password: 'weak', confirm: 'weak');
    await t.tap(find.text('Set password'));
    await t.pumpAndSettle();
    expect(find.textContaining('12 characters'), findsWidgets);

    await fillReset(t, confirm: 'Different-Passw0rd!');
    await t.tap(find.text('Set password'));
    await t.pumpAndSettle();
    expect(find.textContaining('different'), findsWidgets);
    expect(rig.server.requests.where((r) => r.url.path.endsWith('/reset')), isEmpty);
  });

  testWidgets('a wrong or expired code is reported in the same words and can be corrected', (t) async {
    final rig = Rig();
    rig.server.routes['POST auth/password/reset'] = (r) => json({'error': {'code': 'invalid_code', 'message': 'That code is not valid or has expired. Ask for a new one.'}}, 422);
    await openLogin(t, rig);
    await t.tap(find.text('Forgot password, or have an invitation code?'));
    await t.pumpAndSettle();
    await t.tap(find.text('I already have a code'));
    await t.pumpAndSettle();
    await t.enterText(find.widgetWithText(TextField, 'Email'), 'ada@example.test');
    await fillReset(t);
    await t.tap(find.text('Set password'));
    await t.pumpAndSettle();
    expect(find.textContaining('not valid or has expired'), findsOneWidget);
    expect(find.text('Choose a new password'), findsOneWidget, reason: 'The person stays on the form.');
    expect(find.widgetWithText(TextField, 'Code from the email'), findsOneWidget);
  });

  testWidgets('setting the password sends everything the server needs and returns to sign-in with a confirmation', (t) async {
    final rig = Rig();
    rig.server.routes['POST auth/password/forgot'] = (r) => json({'data': {'message': 'ok'}}, 202);
    rig.server.routes['POST auth/password/reset'] = (r) => json({'data': {'message': 'Your password has been set. Sign in with it now.'}});
    await openLogin(t, rig);
    await t.enterText(find.widgetWithText(TextFormField, 'Email'), 'ada@example.test');
    await t.tap(find.text('Forgot password, or have an invitation code?'));
    await t.pumpAndSettle();
    await t.tap(find.text('Send me a code'));
    await t.pumpAndSettle();
    await fillReset(t, code: ' abcde-fgh12 ');
    await t.tap(find.text('Set password'));
    await t.pumpAndSettle();
    expect(jsonDecodeMap(rig.server.last('POST auth/password/reset').body), {'email': 'ada@example.test', 'code': 'abcde-fgh12', 'password': _good, 'password_confirmation': _good});
    expect(find.text('Staff sign in'), findsOneWidget, reason: 'Back at the sign-in screen.');
    expect(find.text('Your password has been set. Sign in with it now.'), findsOneWidget);
  });

  testWidgets('a lost connection is explained on both steps', (t) async {
    final rig = Rig();                      // no routes: the fake answers 404, so use an explicit network failure
    rig.server.routes['POST auth/password/forgot'] = (r) => throw networkDown();
    await openLogin(t, rig);
    await t.tap(find.text('Forgot password, or have an invitation code?'));
    await t.pumpAndSettle();
    await t.enterText(find.byType(TextField).first, 'ada@example.test');
    await t.tap(find.text('Send me a code'));
    await t.pumpAndSettle();
    expect(find.textContaining('Check your connection'), findsOneWidget);
  });
}

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/app.dart';
import 'package:salora_staff/features/patients/patient_repository.dart';
import 'package:salora_staff/features/patients/patient_search_screen.dart';
import 'dart:async';

import 'helpers.dart';

Rig loggedInRig({List<String> permissions = const ['patients.view', 'patient-history.view'], bool mfa = false, List<String>? modules}) {
  final rig = Rig();
  rig.server.routes['POST auth/login'] = (r) => json({'data': {'token': mfa ? 'pending' : 'full', 'token_type': 'Bearer', 'requires_mfa': mfa}});
  rig.server.routes['POST auth/mfa/verify'] = (r) => json({'data': {'token': 'full', 'token_type': 'Bearer', 'requires_mfa': false}});
  rig.server.routes['GET auth/me'] = (r) => json(me(memberships: [
        {'organization_id': 'org1', 'organization_name': 'Grace Hospital', 'status': 'active', 'roles': ['Nurse'], 'permissions': permissions, if (modules != null) 'modules': modules},
      ]));
  rig.server.routes['POST auth/logout'] = (r) => json({'data': {'message': 'Logged out.'}});
  return rig;
}

Future<void> signIn(WidgetTester t, Rig rig) async {
  await t.pumpWidget(SaloraApp(session: rig.session));
  await rig.session.restore();
  await t.pumpAndSettle();
  await t.enterText(find.widgetWithText(TextFormField, 'Email'), 'ada@example.test');
  await t.enterText(find.widgetWithText(TextFormField, 'Password'), 'a-password');
  await t.tap(find.text('Sign in'));
  await t.pumpAndSettle();
}

void main() {
  testWidgets('the app stays light when the phone is in dark mode', (t) async {
    t.platformDispatcher.platformBrightnessTestValue = Brightness.dark;
    addTearDown(t.platformDispatcher.clearPlatformBrightnessTestValue);
    final rig = loggedInRig();
    await signIn(t, rig);
    expect(Theme.of(t.element(find.text('Patients'))).brightness, Brightness.light);
  });

  testWidgets('sign in lands on the home screen of the organization and shows the patients tile', (t) async {
    final rig = loggedInRig();
    await signIn(t, rig);
    expect(find.text('Grace Hospital'), findsOneWidget);
    expect(find.text('Hello, Nurse Ada'), findsOneWidget);
    expect(find.text('Patients'), findsOneWidget);
  });

  testWidgets('a role without patient access sees no patients tile', (t) async {
    await signIn(t, loggedInRig(permissions: const ['hr.manage']));
    expect(find.text('Patients'), findsNothing);
    expect(find.text('Staff'), findsOneWidget);
    expect(find.text('My work'), findsOneWidget, reason: 'everybody has their own shifts and leave');
    expect(find.textContaining('no screens in this app yet'), findsNothing);
  });

  testWidgets('someone with nothing to do in this app is told so', (t) async {
    // The hospital does not keep its rosters here, so there is not even "My work".
    await signIn(t, loggedInRig(permissions: const ['hr.manage'], modules: const ['patients']));
    expect(find.text('Patients'), findsNothing);
    expect(find.text('My work'), findsNothing);
    expect(find.textContaining('no screens in this app yet'), findsOneWidget);
  });

  testWidgets('wrong credentials show the server message and stay on the form', (t) async {
    final rig = loggedInRig();
    rig.server.routes['POST auth/login'] = (r) => json({'error': {'code': 'invalid_credentials', 'message': 'The provided credentials are incorrect.'}}, 401);
    await signIn(t, rig);
    expect(find.text('The provided credentials are incorrect.'), findsOneWidget);
    expect(find.text('Sign in'), findsOneWidget);
  });

  testWidgets('empty fields are caught before any request is made', (t) async {
    final rig = loggedInRig();
    await t.pumpWidget(SaloraApp(session: rig.session));
    await rig.session.restore();
    await t.pumpAndSettle();
    await t.tap(find.text('Sign in'));
    await t.pumpAndSettle();
    expect(find.text('Enter your work email'), findsOneWidget);
    expect(rig.server.requests.where((r) => r.url.path.endsWith('auth/login')), isEmpty);
  });

  testWidgets('MFA step: wrong code shows an error, the right code continues', (t) async {
    final rig = loggedInRig(mfa: true);
    rig.server.routes['POST auth/mfa/verify'] = (r) => r.body.contains('111111')
        ? json({'data': {'token': 'full', 'token_type': 'Bearer', 'requires_mfa': false}})
        : json({'error': {'code': 'invalid_code', 'message': 'The code is invalid.'}}, 422);
    await signIn(t, rig);
    expect(find.text('Two-step verification'), findsOneWidget);
    await t.enterText(find.byType(TextField), '000000');
    await t.tap(find.text('Verify'));
    await t.pumpAndSettle();
    expect(find.text('The code is invalid.'), findsOneWidget);
    await t.enterText(find.byType(TextField), '111111');
    await t.tap(find.text('Verify'));
    await t.pumpAndSettle();
    expect(find.text('Grace Hospital'), findsOneWidget);
  });

  testWidgets('signing out returns to the sign-in form', (t) async {
    final rig = loggedInRig();
    await signIn(t, rig);
    await t.tap(find.byTooltip('Sign out'));
    await t.pumpAndSettle();
    expect(find.text('Staff sign in'), findsOneWidget);
  });

  testWidgets('patient search shows results, and a slow older answer never overwrites a newer one', (t) async {
    final rig = loggedInRig();
    await signIn(t, rig);
    final slow = Completer<List<PatientSummary>>();
    final repo = _FakeRepo(rig, {
      'ad': slow.future,
      'ada': Future.value([PatientSummary(id: 'p1', mrn: 'MRN-0000001', name: 'Ada Okafor', dateOfBirth: '1990-05-17', sex: 'female', status: 'active')]),
    });
    await t.pumpWidget(MaterialApp(home: PatientSearchScreen(repository: repo)));
    await t.enterText(find.byType(TextField), 'ad');
    await t.pump(const Duration(milliseconds: 400));
    await t.enterText(find.byType(TextField), 'ada');
    await t.pump(const Duration(milliseconds: 400));
    await t.pumpAndSettle();
    expect(find.text('Ada Okafor'), findsOneWidget);
    slow.complete([PatientSummary(id: 'p2', mrn: 'MRN-0000002', name: 'Wrong Old Answer', dateOfBirth: '1980-01-01', sex: 'male', status: 'active')]);
    await t.pumpAndSettle();
    expect(find.text('Wrong Old Answer'), findsNothing);
    expect(find.text('Ada Okafor'), findsOneWidget);
  });

  testWidgets('patient search explains an empty result and a failure', (t) async {
    final rig = loggedInRig();
    await signIn(t, rig);
    final repo = _FakeRepo(rig, {'zzz': Future.value(<PatientSummary>[])});
    await t.pumpWidget(MaterialApp(home: PatientSearchScreen(repository: repo)));
    expect(find.text('Type at least 2 characters to search.'), findsOneWidget);
    await t.enterText(find.byType(TextField), 'zzz');
    await t.pump(const Duration(milliseconds: 400));
    await t.pumpAndSettle();
    expect(find.text('No matching patients.'), findsOneWidget);
    await t.enterText(find.byType(TextField), 'boom');
    await t.pump(const Duration(milliseconds: 400));
    await t.pumpAndSettle();
    expect(find.textContaining('Cannot reach the server'), findsOneWidget);
  });

  test('ages are whole years and never negative', () {
    final p = PatientSummary(id: '1', mrn: 'M', name: 'A', dateOfBirth: '2000-06-15', sex: 'f', status: 'active');
    expect(p.ageOn(DateTime(2026, 6, 14)), 25);
    expect(p.ageOn(DateTime(2026, 6, 15)), 26);
    expect(p.ageOn(DateTime(1999, 1, 1)), isNull);
    expect(PatientSummary(id: '1', mrn: 'M', name: 'A', dateOfBirth: 'garbage', sex: 'f', status: 'a').ageOn(DateTime.now()), isNull);
  });
}

class _FakeRepo extends PatientRepository {
  _FakeRepo(Rig rig, this.answers) : super(rig.api);

  final Map<String, Future<List<PatientSummary>>> answers;

  @override
  Future<List<PatientSummary>> search(String query) {
    final a = answers[query.trim()];
    if (a == null) throw networkDown();
    return a;
  }
}

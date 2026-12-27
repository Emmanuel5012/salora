import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_patient/app.dart';
import 'package:salora_patient/models.dart';
import 'package:salora_patient/motion.dart';
import 'package:salora_patient/words.dart';

import 'helpers.dart';

void main() {
  testWidgets('a visitor sees what they can look for and the verified places, and nothing personal is asked for', (t) async {
    final p = Phone(size: const Size(400, 2000));
    await p.start(t);
    for (final s in ['Hospitals and clinics', 'Doctors', 'Medicines', 'Tests and scans', 'In an emergency, call 112', 'Grace Hospital', 'How booking works']) {
      expect(find.text(s), findsOneWidget, reason: s);
    }
    expect(p.server.last('GET public/facilities').url.queryParameters['verified'], '1');
    expect(p.server.requests.where((r) => r.url.path.contains('/patient/')), isEmpty);
    expect(find.text('Prescriptions'), findsNothing);
    await t.tapText('Medicines');
    expect(find.text('Which medicine do you need?'), findsOneWidget);
    await t.pageBack();
    await t.pumpAndSettle();
    await t.tapText('Sign in or create an account');
    expect(find.text('Your health in one place'), findsOneWidget);
  });

  testWidgets('the next visit comes first, without saying what it is for', (t) async {
    final p = Phone(token: 'T1', size: const Size(400, 2000));
    p.server.routes['GET patient/appointments'] = (_) => json(records([visit('confirmed', at: '2030-03-01T09:00:00Z'), visit('confirmed'), visit('completed', at: '2020-01-01T09:00:00Z')]));
    await p.start(t);
    expect(find.text('Your next visit'), findsOneWidget);
    expect(find.text('Monday, 7 January at 10:00'), findsOneWidget);
    expect(find.text('Friday, 1 March at 10:00'), findsNothing);
    expect(find.textContaining('General consultation'), findsNothing, reason: 'Somebody may be looking over a shoulder.');
    await t.tapText('Lab results');
    expect(find.text('No hospital is connected yet'), findsOneWidget);
    expect(p.asked('GET patient/lab-results'), isTrue);
    await t.tab('Home');
    await t.tapText('See all');
    expect(find.byType(NavigationBar), findsNothing, reason: 'The last "See all" is the one for places.');
  });

  testWidgets('signing out takes the visit off the home page', (t) async {
    final p = Phone(token: 'T1', size: const Size(400, 2000));
    p.server.routes['GET patient/appointments'] = (_) => json(records([visit('confirmed')]));
    await p.start(t);
    expect(find.text('Your next visit'), findsOneWidget);
    await t.tab('Account');
    await t.tapText('Sign out');
    await t.tab('Home');
    expect(find.text('Your next visit'), findsNothing);
    expect(find.text('Sign in or create an account'), findsOneWidget);
  });

  testWidgets('a visit that cannot be loaded is said, not passed over as if there were none', (t) async {
    final p = Phone(token: 'T1', size: const Size(400, 2000));
    p.server.slowRoutes['GET patient/appointments'] = (_) async => throw Exception('no network');
    await p.start(t);
    expect(find.text('Your next visit could not be loaded.'), findsOneWidget);
    p.server.slowRoutes.clear();
    p.server.routes['GET patient/appointments'] = (_) => json(records([visit('confirmed')]));
    await t.tapText('Try again');
    expect(find.text('Your next visit'), findsOneWidget);
  });

  testWidgets('the page stays at its top while the answers come in one after the other', (t) async {
    for (final visitFirst in [true, false]) {
      final p = Phone(token: 'T1', size: const Size(375, 812));
      Future<void> after(int ms) => Future.delayed(Duration(milliseconds: ms));
      p.server.slowRoutes['GET patient/appointments'] = (_) => after(visitFirst ? 300 : 900).then((_) => json(records([visit('confirmed')])));
      p.server.slowRoutes['GET public/facilities'] = (_) => after(visitFirst ? 900 : 300).then((_) => json({'data': [card], 'meta': {'total': 1}}));
      t.view.physicalSize = const Size(375, 812);
      t.view.devicePixelRatio = 1;
      addTearDown(t.view.reset);
      await t.pumpWidget(PatientApp(key: UniqueKey(), session: p.session));
      await p.session.restore();
      final offsets = <double>{};
      for (var i = 0; i < 30; i++) {
        await t.pump(const Duration(milliseconds: 50));
        offsets.add(t.state<ScrollableState>(find.byType(Scrollable).first).position.pixels);
      }
      expect(offsets, {0.0}, reason: 'visitFirst: $visitFirst');
      expect(find.text('Your next visit'), findsOneWidget);
    }
  });

  testWidgets('a phone that asks for less movement gets none, and everything is there at once', (t) async {
    t.platformDispatcher.accessibilityFeaturesTestValue = const FakeAccessibilityFeatures(disableAnimations: true);
    final p = Phone(size: const Size(400, 2000));
    await p.start(t);
    await t.tap(find.text('Grace Hospital'));
    await t.pump();
    await t.pump();
    final fades = t.widgetList<FadeTransition>(find.descendant(of: find.byType(Arrive), matching: find.byType(FadeTransition)));
    expect(fades.every((f) => f.opacity.value == 1), isTrue);
    await t.pumpAndSettle();
    await t.tapText('Book a time');
    expect(find.text('Welcome back'), findsOneWidget);
  });

  testWidgets('what slides under the clock and the battery is covered, so that they stay readable', (t) async {
    final p = Phone(size: const Size(375, 700));
    t.view.padding = const FakeViewPadding(top: 40);
    await p.start(t);
    final cover = find.byKey(const ValueKey('status bar'));
    expect(cover, findsNothing, reason: 'At the top of the page its own colour is there already.');
    await t.drag(find.byType(ListView).first, const Offset(0, -300));
    await t.pumpAndSettle();
    expect(t.getSize(cover), const Size(375, 40));
    await t.drag(find.byType(ListView).first, const Offset(0, 600));
    await t.pumpAndSettle();
    expect(cover, findsNothing);
  });

  testWidgets('a tablet shows four kinds in a row and keeps lines readable', (t) async {
    final p = Phone(token: 'T1', size: const Size(1024, 1366));
    p.server.routes['GET patient/appointments'] = (_) => json(records([visit('confirmed')]));
    await p.start(t);
    final tops = {for (final s in ['Hospitals and clinics', 'Doctors', 'Medicines', 'Tests and scans']) t.getTopLeft(find.text(s)).dy};
    expect(tops, hasLength(1));
    expect(t.getSize(find.widgetWithText(Card, 'Grace Hospital').first).width, lessThanOrEqualTo(720));
    await t.tab('Appointments');
    expect(t.getSize(find.byType(Card).first).width, lessThanOrEqualTo(752));
  });

  test('a visit from this morning is not the next one this evening', () {
    final v = Visit.fromJson(visit('confirmed', at: '2030-01-07T08:00:00Z'));
    expect([isOver(v, DateTime.utc(2030, 1, 7, 11)), isOver(v, DateTime.utc(2030, 1, 7, 20))], [false, true]);
    expect(isOver(Visit.fromJson(visit('cancelled'))), isTrue);
  });

  test('a prescription says what became of it in words a patient knows', () {
    expect([for (final s in ['issued', 'verified', 'completed', 'rejected', 'expired', 'cancelled']) prescriptionStatus(s).$1], [
      'Written by your doctor', 'Checked by the pharmacy', 'Given out by the pharmacy', 'Not accepted by the pharmacy: ask your doctor', 'Out of date: ask your doctor for a new one', 'Cancelled: do not use it',
    ]);
    expect(['2030-01-07T09:00:00Z', '2030-01-07T11:00:00Z', '2030-01-07T17:00:00Z'].map(partOfDay), ['Morning', 'Afternoon', 'Evening']);
  });
}

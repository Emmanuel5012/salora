import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/app.dart';
import 'package:salora_staff/features/offline/offline_screen.dart';
import 'package:salora_staff/features/offline/outbox_screen.dart';
import 'package:salora_staff/offline/offline_manager.dart';

import 'helpers.dart';
import 'offline_helpers.dart';

Future<void> show(WidgetTester t, OfflineRig o) async {
  t.view.physicalSize = const Size(800, 2600);
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
  await t.pumpWidget(appWith(o.rig.session, OfflineScreen(manager: o.manager)));
  await t.pumpAndSettle();
}

Future<OfflineRig> readyRig() async {
  final o = await signedInOfflineRig(permissions: const ['patients.view', 'vitals.record']);
  o.rig.server.routes['GET facilities'] = (r) => json({'data': [{'id': 'f1', 'name': 'Main Hospital'}]});
  await o.manager.init();
  await o.manager.requestDevice(name: 'Ward phone', facilityId: 'f1');
  o.deviceStatus = 'approved';
  await o.manager.checkApproval();
  await o.manager.setPin('482915');
  await o.manager.syncNow();
  return o;
}

void main() {
  testWidgets('the whole set-up, on screen: request, wait, approve, choose a PIN, today\'s patients appear', (t) async {
    final o = await signedInOfflineRig();
    o.rig.server.routes['GET facilities'] = (r) => json({'data': [{'id': 'f1', 'name': 'Main Hospital'}]});
    await show(t, o);
    expect(find.text('Work without a connection'), findsOneWidget);
    expect(find.text('Main Hospital'), findsOneWidget);
    await t.tap(find.text('Ask for approval'));
    await t.pumpAndSettle();
    expect(find.text('Waiting for approval'), findsOneWidget);

    await t.tap(find.text('Check again'));
    await t.pumpAndSettle();
    expect(find.textContaining('Still waiting'), findsOneWidget);

    o.deviceStatus = 'approved';
    await t.tap(find.text('Check again'));
    await t.pumpAndSettle();
    expect(find.text('Choose a PIN'), findsOneWidget);

    await t.enterText(find.widgetWithText(TextField, 'PIN'), '482915');
    await t.enterText(find.widgetWithText(TextField, 'Repeat PIN'), '482916');
    await t.tap(find.textContaining('Save PIN'));
    await t.pumpAndSettle();
    expect(find.text('The two PINs are different.'), findsOneWidget);

    await t.enterText(find.widgetWithText(TextField, 'Repeat PIN'), '482915');
    await t.tap(find.textContaining('Save PIN'));
    await t.pumpAndSettle();
    expect(find.text('Patients on this phone (1)'), findsOneWidget);
    expect(find.text('Ada Okafor'), findsOneWidget);
  });

  testWidgets('recording offline: the reading is saved on the phone, listed as waiting, and the outbox shows it', (t) async {
    final o = await readyRig();
    await show(t, o);
    await t.tap(find.text('Ada Okafor'));
    await t.pumpAndSettle();
    expect(find.textContaining('Offline: readings are saved on this phone'), findsOneWidget);
    await t.enterText(find.widgetWithText(TextFormField, 'Pulse'), '88');
    await t.ensureVisible(find.text('Save vital signs'));
    await t.pump();
    await t.tap(find.text('Save vital signs'));
    await t.pumpAndSettle();
    expect(find.textContaining('It will be sent when you are online'), findsOneWidget);
    expect(find.textContaining('waiting to be sent'), findsOneWidget);
    expect(find.textContaining('Pulse 88'), findsOneWidget);
    expect(o.deviceServer.requests.where((r) => r.method == 'POST' && r.url.path.endsWith('sync/mutations')), isEmpty, reason: 'Recording offline never touches the network.');
    expect(o.manager.unsentCount, 1);

    await t.pageBack();
    await t.pumpAndSettle();
    expect(find.text('1 item(s) waiting to be sent'), findsOneWidget);
    await t.tap(find.text('Sync now'));
    await t.pumpAndSettle();
    expect(find.text('0 item(s) waiting to be sent'), findsOneWidget);
  });

  testWidgets('a patient with no open visit on the phone cannot take a reading, and says why', (t) async {
    final o = await readyRig();
    o.manager.data.encounters.clear();
    await show(t, o);
    await t.tap(find.text('Ada Okafor'));
    await t.pumpAndSettle();
    expect(find.textContaining('no open visit on the phone'), findsOneWidget);
    expect(find.text('Save vital signs'), findsNothing);
  });

  testWidgets('allergies are shown beside the patient while offline', (t) async {
    final o = await readyRig();
    o.manager.data.patients['p1']!['allergies'] = [{'allergen': 'penicillin', 'severity': 'severe'}];
    await show(t, o);
    expect(find.textContaining('ALLERGIES: penicillin'), findsOneWidget);
  });

  testWidgets('a locked phone shows only the PIN box, never patient names; a wrong PIN says how many tries remain', (t) async {
    final o = await readyRig();
    o.manager.lock();
    await show(t, o);
    expect(find.text('Locked'), findsOneWidget);
    expect(find.text('Ada Okafor'), findsNothing);
    await t.enterText(find.byType(TextField), '000111');
    await t.tap(find.text('Unlock'));
    await t.pumpAndSettle();
    expect(find.textContaining('4 tries left'), findsOneWidget);
    await t.enterText(find.byType(TextField), '482915');
    await t.tap(find.text('Unlock'));
    await t.pumpAndSettle();
    expect(find.text('Ada Okafor'), findsOneWidget);
  });

  testWidgets('going to the background for a couple of minutes locks the data', (t) async {
    final o = await readyRig();
    t.view.physicalSize = const Size(800, 2600);
    t.view.devicePixelRatio = 1;
    addTearDown(t.view.reset);
    await t.pumpWidget(SaloraApp(session: o.rig.session, offline: o.manager));
    await t.pumpAndSettle();
    o.manager.appPaused();
    o.clockNow = o.clockNow.add(const Duration(minutes: 1));
    o.manager.appResumed();
    expect(o.manager.state, OfflineState.ready, reason: 'A quick glance at another app does not lock.');
    o.manager.appPaused();
    o.clockNow = o.clockNow.add(const Duration(minutes: 3));
    o.manager.appResumed();
    expect(o.manager.state, OfflineState.locked);
    expect(o.manager.data.patients, isEmpty);
  });

  testWidgets('the outbox explains what went wrong in plain words and lets the person clear handled items', (t) async {
    final o = await readyRig();
    await o.manager.recordVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 70});
    o.deviceServer.routes['POST sync/mutations'] = (r) {
      final id = (jsonDecodeMap(r.body)['mutations'] as List).first['client_mutation_id'];
      return json({'data': [{'client_mutation_id': id, 'status': 'conflict', 'reason': 'encounter_closed', 'conflict_id': 'c1'}]});
    };
    await o.manager.syncNow();
    expect(o.manager.needsAttentionCount, 1);
    t.view.physicalSize = const Size(800, 2600);
    t.view.devicePixelRatio = 1;
    addTearDown(t.view.reset);
    await t.pumpWidget(appWith(o.rig.session, OutboxScreen(manager: o.manager)));
    await t.pumpAndSettle();
    expect(find.textContaining('visit was closed before this reading reached the server'), findsOneWidget);
    expect(find.textContaining('Ada Okafor: Pulse 70'), findsOneWidget);
    await t.tap(find.text('Done'));
    await t.pumpAndSettle();
    await t.tap(find.text('Remove'));
    await t.pumpAndSettle();
    expect(find.text('Nothing is waiting.'), findsOneWidget);
  });

  testWidgets('removing the phone warns about unsent readings and then erases everything', (t) async {
    final o = await readyRig();
    await o.manager.recordVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 70});
    await show(t, o);
    await t.ensureVisible(find.text('Remove from this phone'));
    await t.pump();
    await t.tap(find.text('Remove from this phone'));
    await t.pumpAndSettle();
    expect(find.textContaining('1 reading(s) that have not been accepted'), findsOneWidget);
    await t.tap(find.text('Erase'));
    await t.pumpAndSettle();
    expect(find.text('Work without a connection'), findsOneWidget);
    expect(o.vault.destroyed, true);
    expect(o.secrets.map, isEmpty);
  });

  testWidgets('the web build explains why offline mode is missing', (t) async {
    final o = await signedInOfflineRig(supported: false);
    await show(t, o);
    expect(find.textContaining('only available in the phone app'), findsOneWidget);
  });
}

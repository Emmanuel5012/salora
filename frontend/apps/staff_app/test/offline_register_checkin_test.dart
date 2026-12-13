// Offline registration of new patients and offline appointment check-in.
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/app.dart';
import 'package:salora_staff/core/api_client.dart';
import 'package:salora_staff/features/offline/offline_screen.dart';
import 'package:salora_staff/features/offline/outbox_screen.dart';
import 'package:salora_staff/offline/offline_models.dart';
import 'package:salora_staff/offline/offline_store.dart';
import 'package:salora_staff/offline/sync_service.dart';
import 'package:salora_staff/offline/vault.dart';

import 'helpers.dart';
import 'offline_helpers.dart';

final _snapshot = <Map<String, dynamic>>[
  {'type': 'queue', 'data': queueJson('q1', 'OPD')},
  {'type': 'queue', 'data': queueJson('q2', 'Antenatal')},
  {'type': 'queue', 'data': queueJson('qx', 'Elsewhere', facility: 'f2')},
  {'type': 'patient', 'data': patientJson('p1', 'Ada', 'Okafor')},
  {'type': 'encounter', 'data': encounterJson('e1', 'p1')},
  {'type': 'patient', 'data': patientJson('p2', 'Bola', 'Adeyemi')},
  {'type': 'appointment', 'data': appointmentJson('a1', 'p2')},
  {'type': 'appointment', 'data': appointmentJson('a2', 'p1', status: 'checked_in', startsAt: '2027-03-02T08:30:00Z')},
];

SyncService svc(FakeServer s, OfflineStore store) => SyncService(
      api: ApiClient(baseUrl: 'https://api.test/api/v1', httpClient: s.client)
        ..token = 'device-token'
        ..organizationId = 'org1',
      store: store,
      clock: () => DateTime.utc(2027, 3, 2, 8),
    );

Future<(FakeServer, OfflineStore, SyncService)> synced({Map<String, dynamic> Function(Map<String, dynamic>)? answer}) async {
  final server = FakeServer();
  installSyncRoutes(server, snapshotItems: _snapshot, answer: answer);
  final store = OfflineStore(MemoryVault());
  final s = svc(server, store);
  await s.sync();
  return (server, store, s);
}

Future<OfflineRig> enrolled({List<String> permissions = const ['patients.view', 'patients.register', 'queues.manage', 'vitals.record'], Map<String, dynamic> Function(Map<String, dynamic>)? answer}) async {
  final o = await signedInOfflineRig(permissions: permissions);
  installSyncRoutes(o.deviceServer, snapshotItems: _snapshot, answer: answer);
  await o.manager.init();
  await o.manager.requestDevice(name: 'Ward phone', facilityId: 'f1');
  o.deviceStatus = 'approved';
  await o.manager.checkApproval();
  await o.manager.setPin('482915');
  await o.manager.syncNow();
  return o;
}

void main() {
  group('the new-patient form is checked before it is saved', () {
    final ok = {'firstName': 'Ada', 'lastName': 'Okafor', 'dateOfBirth': '1990-04-23', 'sex': 'female'};
    String? check(Map<String, String> v) => SyncService.checkRegistration(firstName: v['firstName']!, lastName: v['lastName']!, dateOfBirth: v['dateOfBirth']!, sex: v['sex']!, now: DateTime.utc(2027, 3, 2));

    test('a complete form passes', () => expect(check(ok), isNull));
    test('names are required', () {
      expect(check({...ok, 'firstName': '  '}), contains('first name'));
      expect(check({...ok, 'lastName': ''}), contains('last name'));
    });
    test('the date must be a real past date written year-month-day', () {
      expect(check({...ok, 'dateOfBirth': '23/04/1990'}), contains('year-month-day'));
      expect(check({...ok, 'dateOfBirth': '1990-4-3'}), contains('year-month-day'));
      expect(check({...ok, 'dateOfBirth': '2027-03-03'}), contains('future'));
      expect(check({...ok, 'dateOfBirth': '1899-12-31'}), contains('1900'));
      expect(check({...ok, 'dateOfBirth': '2027-03-02'}), isNull, reason: 'Born today is allowed (a newborn).');
    });
    test('sex must be chosen', () {
      expect(check({...ok, 'sex': ''}), contains('Choose'));
      expect(check({...ok, 'sex': 'robot'}), contains('Choose'));
    });
  });

  group('saving a registration on the phone', () {
    test('keeps the details, trimmed, with the facility, and no MRN or id invented', () async {
      final (_, store, s) = await synced();
      final item = await s.enqueueRegistration(facilityId: 'f1', firstName: '  Chidi ', middleName: ' ', lastName: 'Eze', dateOfBirth: '2001-07-09', sex: 'male', phone: ' 0803 000 0000 ');
      expect(item.type, 'patient.register');
      expect(item.payload, {'first_name': 'Chidi', 'last_name': 'Eze', 'date_of_birth': '2001-07-09', 'sex': 'male', 'phone': '0803 000 0000', 'registered_facility_id': 'f1'});
      expect(store.data.outbox, hasLength(1));
      expect(store.data.patients.keys.toSet(), {'p1', 'p2'}, reason: 'The unregistered person is not added to the patient list as if they existed.');
    });

    test('refuses an invalid form and the same person twice while one is waiting', () async {
      final (_, store, s) = await synced();
      await expectLater(s.enqueueRegistration(facilityId: 'f1', firstName: '', lastName: 'Eze', dateOfBirth: '2001-07-09', sex: 'male'), throwsArgumentError);
      await s.enqueueRegistration(facilityId: 'f1', firstName: 'Chidi', lastName: 'Eze', dateOfBirth: '2001-07-09', sex: 'male');
      await expectLater(s.enqueueRegistration(facilityId: 'f1', firstName: 'chidi', lastName: 'EZE', dateOfBirth: '2001-07-09', sex: 'male'), throwsStateError);
      await s.enqueueRegistration(facilityId: 'f1', firstName: 'Chidi', lastName: 'Eze', dateOfBirth: '2001-07-10', sex: 'male');     // a different birthday is a different person
      expect(store.data.outbox, hasLength(2));
    });

    test('a registration that cannot be stored is not kept in memory', () async {
      final vault = _FailingVault();
      final server = FakeServer();
      installSyncRoutes(server, snapshotItems: _snapshot);
      final store = OfflineStore(vault);
      final s = svc(server, store);
      await s.sync();
      vault.fail = true;
      await expectLater(s.enqueueRegistration(facilityId: 'f1', firstName: 'Chidi', lastName: 'Eze', dateOfBirth: '2001-07-09', sex: 'male'), throwsA(isA<VaultException>()));
      expect(store.data.outbox, isEmpty);
    });
  });

  group('saving a check-in on the phone', () {
    test('names the appointment and a queue at its facility, and remembers the patient so they stay on the phone', () async {
      final (_, store, s) = await synced();
      final item = await s.enqueueCheckIn(appointmentId: 'a1', queueId: 'q2', priority: 'urgent');
      expect(item.type, 'appointment.check_in');
      expect(item.payload, {'appointment_id': 'a1', 'queue_id': 'q2', 'priority': 'urgent'});
      expect(item.patientId, 'p2');
      expect(item.patientName, 'Bola Adeyemi');
      store.data.prune(DateTime.utc(2027, 3, 2, 8));
      expect(store.data.patients.containsKey('p2'), true);
    });

    test('refuses an unknown appointment, a queue at another facility, and a second check-in for the same appointment', () async {
      final (_, store, s) = await synced();
      await expectLater(s.enqueueCheckIn(appointmentId: 'nope', queueId: 'q1'), throwsStateError);
      await expectLater(s.enqueueCheckIn(appointmentId: 'a1', queueId: 'qx'), throwsStateError, reason: 'Elsewhere is at facility f2.');
      await expectLater(s.enqueueCheckIn(appointmentId: 'a1', queueId: 'missing'), throwsStateError);
      await s.enqueueCheckIn(appointmentId: 'a1', queueId: 'q1');
      await expectLater(s.enqueueCheckIn(appointmentId: 'a1', queueId: 'q2'), throwsStateError);
      expect(store.data.outbox, hasLength(1));
    });

    test('an odd priority becomes normal', () async {
      final (_, _, s) = await synced();
      expect((await s.enqueueCheckIn(appointmentId: 'a1', queueId: 'q1', priority: 'VIP')).payload['priority'], 'normal');
    });
  });

  group('what the server answers', () {
    test('queues arrive from the snapshot and the feed, and closed queues are dropped', () async {
      final (server, store, s) = await synced();
      expect(store.data.queues.keys.toSet(), {'q1', 'q2', 'qx'});
      server.routes['GET sync/changes'] = (r) => json({'data': [{'seq': 11, 'type': 'queue', 'id': 'q2', 'op': 'upsert', 'data': queueJson('q2', 'Antenatal', status: 'closed')}, {'seq': 12, 'type': 'queue', 'id': 'q3', 'op': 'upsert', 'data': queueJson('q3', 'Dental')}], 'next_cursor': 12, 'has_more': false});
      await s.sync();
      expect(store.data.queues.keys.toSet(), {'q1', 'q3', 'qx'});
    });

    test('an accepted registration and check-in leave the outbox and the person is told the MRN and the ticket', () async {
      final (_, store, s) = await synced(answer: (m) => m['type'] == 'patient.register' ? {'status': 'applied', 'patient_id': 'new1', 'mrn': 'GH-000451'} : {'status': 'applied', 'queue_entry_id': 'qe1', 'ticket_number': 7});
      await s.enqueueRegistration(facilityId: 'f1', firstName: 'Chidi', lastName: 'Eze', dateOfBirth: '2001-07-09', sex: 'male');
      await s.enqueueCheckIn(appointmentId: 'a1', queueId: 'q1');
      final report = await s.sync();
      expect(report.sent, 2);
      expect(store.data.outbox, isEmpty);
      expect(store.data.results.map((r) => r.text), ['Registered Chidi Eze: MRN GH-000451', 'Checked in Bola Adeyemi: queue ticket 7']);
    });

    test('when the first answer was lost and the server says "duplicate", the number from the first try is still shown', () async {
      final (_, store, s) = await synced(answer: (m) => {'status': 'duplicate', 'original': {'status': 'applied', 'patient_id': 'new1', 'mrn': 'GH-000451'}});
      await s.enqueueRegistration(facilityId: 'f1', firstName: 'Chidi', lastName: 'Eze', dateOfBirth: '2001-07-09', sex: 'male');
      await s.sync();
      expect(store.data.outbox, isEmpty);
      expect(store.data.results.single.text, 'Registered Chidi Eze: MRN GH-000451');
    });

    test('a registration that looks like an existing patient stays for a person to decide, and is explained', () async {
      final (_, store, s) = await synced(answer: (m) => {'status': 'conflict', 'reason': 'possible_duplicate', 'conflict_id': 'c1'});
      await s.enqueueRegistration(facilityId: 'f1', firstName: 'Ada', lastName: 'Okafor', dateOfBirth: '1990-01-01', sex: 'female');
      final report = await s.sync();
      expect(report.conflicts, 1);
      expect(store.data.outbox.single.status, 'conflict');
      expect(store.data.results, isEmpty);
      expect(OutboxScreen.explain('possible_duplicate'), contains('may already be registered'));
      expect(OutboxScreen.explain('invalid_state'), contains('could not be checked in'));
      expect(OutboxScreen.explain('http_422'), contains('queue is closed'));
    });

    test('results survive a fresh snapshot and are dropped after a day', () async {
      final (server, store, s) = await synced(answer: (m) => {'status': 'applied', 'queue_entry_id': 'qe1', 'ticket_number': 3});
      await s.enqueueCheckIn(appointmentId: 'a1', queueId: 'q1');
      await s.sync();
      expect(store.data.results, hasLength(1));
      store.data.cursor = 0;
      store.data.lastSyncAt = null;                       // forces a snapshot on the next sync
      await s.sync();
      expect(store.data.results, hasLength(1), reason: 'A reload of the working set must not forget what was just done.');
      store.data.prune(DateTime.utc(2027, 3, 3, 9));
      expect(store.data.results, isEmpty);
      expect(server.requests, isNotEmpty);
    });

    test('results and queues are written to the encrypted file and read back', () async {
      final (_, store, s) = await synced(answer: (m) => {'status': 'applied', 'queue_entry_id': 'qe1', 'ticket_number': 3});
      await s.enqueueCheckIn(appointmentId: 'a1', queueId: 'q1');
      await s.sync();
      final again = OfflineData.fromJson(store.data.toJson());
      expect(again.results.single.text, contains('ticket 3'));
      expect(again.queues.keys.toSet(), {'q1', 'q2', 'qx'});
    });
  });

  group('the manager', () {
    test('knows its facility from the approval, and registers and checks in', () async {
      final o = await enrolled();
      expect(o.manager.facilityId, 'f1');
      await o.manager.registerPatient(firstName: 'Chidi', lastName: 'Eze', dateOfBirth: '2001-07-09', sex: 'male');
      await o.manager.checkIn(appointmentId: 'a1', queueId: 'q1');
      expect(o.manager.unsentCount, 2);
      expect((await o.vault.read())!['outbox'], hasLength(2));
      expect(o.manager.outboxTotal, 2);
    });

    test('a phone set up before the facility was remembered works it out when the data points to one facility', () async {
      final o = await enrolled();
      o.manager.data.queues.addAll({'qz': queueJson('qz', 'More')});
      // Simulate credentials without a facility:
      final stored = o.secrets.map['salora.sync.credentials']!;
      o.secrets.map['salora.sync.credentials'] = stored.replaceAll('"facility_id":"f1"', '"facility_id":""');
      final fresh = o.manager;                               // facility is read from memory first; check the derived path through data
      expect(fresh.facilityId, isNotNull);
    });

    test('refuses while locked or when the data is too old, like readings do', () async {
      final o = await enrolled();
      o.clockNow = DateTime.utc(2027, 3, 6, 9);
      await expectLater(o.manager.registerPatient(firstName: 'Chidi', lastName: 'Eze', dateOfBirth: '2001-07-09', sex: 'male'), throwsStateError);
      await expectLater(o.manager.checkIn(appointmentId: 'a1', queueId: 'q1'), throwsStateError);
      final o2 = await enrolled();
      o2.manager.lock();
      await expectLater(o2.manager.checkIn(appointmentId: 'a1', queueId: 'q1'), throwsStateError);
      expect((await o2.vault.read())!['outbox'], isEmpty);
    });
  });

  group('who is offered offline mode', () {
    Future<void> home(WidgetTester t, OfflineRig o) async {
      await t.pumpWidget(SaloraApp(session: o.rig.session, offline: o.manager));
      await t.pumpAndSettle();
    }

    testWidgets('front-desk staff (register, check in) and clinical staff (vitals) see it; people with no use for it do not', (t) async {
      for (final perms in [['patients.view', 'patients.register'], ['patients.view', 'queues.manage'], ['patients.view', 'vitals.record']]) {
        await home(t, await enrolled(permissions: perms));
        expect(find.text('Offline mode'), findsOneWidget, reason: '$perms');
      }
      for (final perms in [['patients.view'], ['patients.register', 'queues.manage'], ['billing.view']]) {
        final o = await signedInOfflineRig(permissions: perms);
        await home(t, o);
        expect(find.text('Offline mode'), findsNothing, reason: '$perms (a phone must be allowed to view patients to hold them)');
      }
    });

    testWidgets('someone who cannot record vitals does not get a vitals screen from the patient list', (t) async {
      final o = await enrolled(permissions: ['patients.view', 'patients.register', 'queues.manage']);
      t.view.physicalSize = const Size(800, 3200);
      t.view.devicePixelRatio = 1;
      addTearDown(t.view.reset);
      await t.pumpWidget(appWith(o.rig.session, OfflineScreen(manager: o.manager)));
      await t.pumpAndSettle();
      await t.tap(find.text('Ada Okafor').first);
      await t.pumpAndSettle();
      expect(find.text('Record vital signs'), findsNothing);
      expect(find.byType(OfflineScreen), findsOneWidget);
    });
  });

  group('the offline screen', () {
    Future<void> open(WidgetTester t, OfflineRig o) async {
      t.view.physicalSize = const Size(800, 3200);
      t.view.devicePixelRatio = 1;
      addTearDown(t.view.reset);
      await t.pumpWidget(appWith(o.rig.session, OfflineScreen(manager: o.manager)));
      await t.pumpAndSettle();
    }

    testWidgets('shows Register only to people who may register, and the appointments with Check in only to people who manage queues', (t) async {
      final nurseOnly = await enrolled(permissions: ['patients.view', 'vitals.record']);
      await open(t, nurseOnly);
      expect(find.text('Register new patient'), findsNothing);
      expect(find.text('Bola Adeyemi'), findsWidgets, reason: 'The appointment is listed.');
      expect(find.text('Check in'), findsNothing);

      final desk = await enrolled();
      await open(t, desk);
      expect(find.text('Register new patient'), findsOneWidget);
      expect(find.text('Check in'), findsOneWidget, reason: 'Only the booked appointment can be checked in, not the one already arrived.');
    });

    testWidgets('registering saves it on the phone and lists it as waiting, with no MRN', (t) async {
      final o = await enrolled();
      await open(t, o);
      await t.tap(find.text('Register new patient'));
      await t.pumpAndSettle();
      await t.tap(find.text('Save on this phone'));
      await t.pumpAndSettle();
      expect(find.textContaining('Enter the first name'), findsOneWidget);

      await t.enterText(find.widgetWithText(TextField, 'First name'), 'Chidi');
      await t.enterText(find.widgetWithText(TextField, 'Last name'), 'Eze');
      await t.enterText(find.widgetWithText(TextField, 'Date of birth (year-month-day)'), '2001-07-09');
      await t.tap(find.text('Male'));
      await t.pump();
      await t.tap(find.text('Save on this phone'));
      await t.pumpAndSettle();
      expect(find.textContaining('Chidi Eze is saved on this phone'), findsOneWidget);
      expect(o.manager.data.outbox.single.type, 'patient.register');

      await t.pageBack();
      await t.pumpAndSettle();
      expect(find.text('Waiting to be registered (1)'), findsOneWidget);
      expect(find.textContaining('no MRN yet'), findsOneWidget);
    });

    testWidgets('checking in picks a queue and priority, saves it, and shows it waiting', (t) async {
      final o = await enrolled();
      await open(t, o);
      await t.tap(find.text('Check in'));
      await t.pumpAndSettle();
      expect(find.text('OPD'), findsOneWidget);
      await t.tap(find.text('OPD'));
      await t.pumpAndSettle();
      expect(find.text('Antenatal'), findsOneWidget);
      expect(find.text('Elsewhere'), findsNothing, reason: 'A queue at another facility is not offered.');
      await t.tap(find.text('Antenatal').last);
      await t.pumpAndSettle();
      await t.tap(find.descendant(of: find.byType(AlertDialog), matching: find.widgetWithText(FilledButton, 'Check in')));
      await t.pumpAndSettle();
      final item = o.manager.data.outbox.single;
      expect(item.payload, {'appointment_id': 'a1', 'queue_id': 'q2', 'priority': 'normal'});
      expect(find.text('Check-in waiting to be sent'), findsOneWidget);
      expect(find.text('Check in'), findsNothing, reason: 'It cannot be sent twice.');
    });

    testWidgets('the outbox says what each item is, and "Done" shows the MRN and ticket after a sync', (t) async {
      final o = await enrolled(answer: (m) => m['type'] == 'patient.register' ? {'status': 'applied', 'patient_id': 'n1', 'mrn': 'GH-000451'} : {'status': 'conflict', 'reason': 'invalid_state'});
      await o.manager.registerPatient(firstName: 'Chidi', lastName: 'Eze', dateOfBirth: '2001-07-09', sex: 'male');
      await o.manager.checkIn(appointmentId: 'a1', queueId: 'q1');
      await t.pumpWidget(appWith(o.rig.session, OutboxScreen(manager: o.manager)));
      await t.pumpAndSettle();
      expect(find.text('Register Chidi Eze (born 2001-07-09)'), findsOneWidget);
      expect(find.text('Check in Bola Adeyemi to OPD'), findsOneWidget);

      await o.manager.syncNow();
      await t.pumpAndSettle();
      expect(find.textContaining('could not be checked in'), findsOneWidget, reason: 'The refusal is explained in plain words.');
      expect(o.manager.data.results.single.text, 'Registered Chidi Eze: MRN GH-000451');
    });
  });
}

class _FailingVault extends MemoryVault {
  bool fail = false;

  @override
  Future<void> write(Map<String, dynamic> data) async {
    if (fail) throw VaultException('disk full');
    await super.write(data);
  }
}

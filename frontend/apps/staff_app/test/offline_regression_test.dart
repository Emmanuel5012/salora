// Regression tests for the problems found by the independent review of the offline client.
import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:salora_staff/app.dart';
import 'package:salora_staff/core/api_client.dart';
import 'package:salora_staff/core/session.dart';
import 'package:salora_staff/features/offline/outbox_screen.dart';
import 'package:salora_staff/offline/offline_manager.dart';
import 'package:salora_staff/offline/offline_models.dart';
import 'package:salora_staff/offline/offline_store.dart';
import 'package:salora_staff/offline/pin_lock.dart';
import 'package:salora_staff/offline/sync_service.dart';
import 'package:salora_staff/offline/vault.dart';

import 'helpers.dart';
import 'offline_helpers.dart';

Future<OfflineRig> enrolled({DateTime? now}) async {
  final o = await signedInOfflineRig(now: now);
  await o.manager.init();
  await o.manager.requestDevice(name: 'Ward phone', facilityId: 'f1');
  o.deviceStatus = 'approved';
  await o.manager.checkApproval();
  await o.manager.setPin('482915');
  await o.manager.syncNow();
  return o;
}

SyncService svc(FakeServer s, OfflineStore store, [DateTime? now]) => SyncService(
      api: ApiClient(baseUrl: 'https://api.test/api/v1', httpClient: s.client)
        ..token = 'device-token'
        ..organizationId = 'org1',
      store: store,
      clock: () => now ?? DateTime.utc(2027, 3, 2, 8),
    );

class SlowVault extends MemoryVault {
  int writes = 0;

  @override
  Future<void> write(Map<String, dynamic> data) async {
    writes++;
    await Future<void>.delayed(Duration(milliseconds: 5 * (writes % 3 + 1)));
    await super.write(data);
  }
}

class FailingVault extends MemoryVault {
  bool failWrites = false;

  @override
  Future<void> write(Map<String, dynamic> data) async {
    if (failWrites) throw VaultException('disk full');
    await super.write(data);
  }
}

class ExplodingSecrets extends MemorySecretValues {
  @override
  Future<String?> read(String key) async => throw StateError('keystore unavailable');
}

void main() {
  group('locking, erasing and syncing at the same time', () {
    test('locking while a sync is in flight does not bypass the PIN and does not lose the outbox', () async {
      final o = await enrolled();
      final m = o.manager;
      await m.recordVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 70});
      final gate = Completer<http.Response>();
      o.deviceServer.slowRoutes['GET sync/changes'] = (r) => gate.future;
      o.deviceServer.routes['POST sync/mutations'] = (r) => json({'data': [{'client_mutation_id': 'x', 'status': 'retry'}]});

      final syncing = m.syncNow();
      await Future<void>.delayed(const Duration(milliseconds: 20));
      m.lock();
      gate.complete(json({'data': [], 'next_cursor': 11, 'has_more': false}));
      await syncing;

      expect(m.state, OfflineState.locked, reason: 'A finishing sync must never turn "locked" back into "ready".');
      expect(m.data.patients, isEmpty);
      final onDisk = await o.vault.read();
      expect(onDisk!['outbox'], hasLength(1), reason: 'The unsent reading is still safely stored.');
      expect((onDisk['patients'] as Map).keys, ['p1']);
    });

    test('erasing while a sync is in flight leaves nothing behind afterwards', () async {
      final o = await enrolled();
      final gate = Completer<http.Response>();
      o.deviceServer.slowRoutes['GET sync/changes'] = (r) => gate.future;
      final syncing = o.manager.syncNow();
      await Future<void>.delayed(const Duration(milliseconds: 20));
      await o.manager.wipeAll(reason: 'signed out');
      gate.complete(json({'data': [{'seq': 11, 'type': 'patient', 'id': 'p2', 'op': 'upsert', 'data': patientJson('p2', 'Late', 'Arrival')}], 'next_cursor': 11, 'has_more': false}));
      await syncing;
      expect(await o.vault.read(), isNull, reason: 'The vault must not be re-created with the old account\'s data.');
      expect(o.manager.state, OfflineState.notSetUp);
      expect(o.secrets.map, isEmpty);
    });

    test('a fresh enrolment never loads what a previous one left behind', () async {
      final o = await enrolled();
      await o.manager.wipeAll();
      await o.vault.write({'patients': {'old': {'id': 'old', 'first_name': 'Previous', 'last_name': 'Person'}}, 'outbox': [], 'cursor': 5});
      await o.manager.init();
      await o.manager.requestDevice(name: 'Ward phone', facilityId: 'f1');
      o.deviceStatus = 'approved';
      await o.manager.checkApproval();
      await o.manager.setPin('482915');
      expect(o.manager.data.patients, isEmpty);
      expect(await o.vault.read(), isNull);
    });

    test('saves are written one at a time and the file always matches memory', () async {
      final vault = SlowVault();
      final store = OfflineStore(vault);
      final server = FakeServer();
      installSyncRoutes(server);
      final s = svc(server, store);
      await s.sync();
      final futures = <Future<void>>[];
      for (var i = 0; i < 8; i++) {
        futures.add(s.enqueueVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 60 + i}).then((_) {}));
        if (i % 3 == 0) futures.add(store.save());
      }
      await Future.wait(futures);
      await store.save();
      final onDisk = await vault.read();
      expect((onDisk!['outbox'] as List).length, 8);
      expect(onDisk['outbox'], store.data.toJson()['outbox']);
    });

    test('a reading that could not be stored is not kept in memory, so a second tap cannot duplicate it', () async {
      final vault = FailingVault();
      final store = OfflineStore(vault);
      final server = FakeServer();
      installSyncRoutes(server);
      final s = svc(server, store);
      await s.sync();
      vault.failWrites = true;
      await expectLater(s.enqueueVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 70}), throwsA(isA<VaultException>()));
      expect(store.data.outbox, isEmpty);
      vault.failWrites = false;
      await s.enqueueVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 70});
      expect(store.data.outbox, hasLength(1));
    });

    test('actions on the outbox while locked change nothing and never overwrite the stored data', () async {
      final o = await enrolled();
      await o.manager.recordVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 70});
      o.manager.lock();
      await o.manager.dismissOutboxItem('whatever');
      await expectLater(o.manager.recordVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 72}), throwsStateError);
      final onDisk = await o.vault.read();
      expect(onDisk!['outbox'], hasLength(1), reason: 'Locked data is exactly as it was.');
      expect((onDisk['patients'] as Map), isNotEmpty);
    });
  });

  group('the 72 hour rule', () {
    test('setting the phone clock back does not stretch it', () async {
      final o = await enrolled();
      expect(o.manager.expired, false);
      o.clockNow = DateTime.utc(2027, 3, 1, 8);                // a day EARLIER than the last sync
      expect(o.manager.expired, true);
      o.manager.checkExpiry();
      expect(o.manager.state, OfflineState.mustSync);
      await expectLater(o.manager.recordVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 70}), throwsStateError);
    });

    test('a phone left open past 72 hours stops accepting data without being locked first', () async {
      final o = await enrolled();
      o.clockNow = DateTime.utc(2027, 3, 5, 9);
      await expectLater(o.manager.recordVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 70}), throwsStateError);
      expect(o.manager.state, OfflineState.mustSync);
      expect(o.manager.message, contains('more than 72 hours'));
      o.manager.appPaused();
      o.manager.appResumed();
      expect(o.manager.state, OfflineState.mustSync);
    });
  });

  group('what is kept on the phone', () {
    test('a corrected (entered in error) reading disappears instead of showing as valid', () async {
      final server = FakeServer();
      installSyncRoutes(server, snapshotItems: [
        {'type': 'patient', 'data': patientJson('p1', 'Ada', 'Okafor')},
        {'type': 'encounter', 'data': encounterJson('e1', 'p1')},
        {'type': 'vital_sign', 'data': {'id': 'v1', 'patient_id': 'p1', 'pulse_bpm': 80, 'recorded_at': '2027-03-02T07:00:00Z'}},
      ]);
      final store = OfflineStore(MemoryVault());
      final s = svc(server, store);
      await s.sync();
      expect(store.data.vitals.keys, ['v1']);
      server.routes['GET sync/changes'] = (r) => json({'data': [{'seq': 11, 'type': 'vital_sign', 'id': 'v1', 'op': 'upsert', 'data': {'id': 'v1', 'patient_id': 'p1', 'pulse_bpm': 80, 'entered_in_error': true}}], 'next_cursor': 11, 'has_more': false});
      await s.sync();
      expect(store.data.vitals, isEmpty);
    });

    test('the working set is trimmed to what is needed: closed visits, old queue entries, idle patients, extra readings', () {
      final now = DateTime.utc(2027, 3, 2, 8);
      final d = OfflineData()
        ..patients = {for (final id in ['active', 'idle', 'queued', 'waitingOnly']) id: patientJson(id, id, 'X')}
        ..encounters = {'e1': encounterJson('e1', 'active'), 'e2': {...encounterJson('e2', 'idle'), 'status': 'completed'}}
        ..queueEntries = {'q1': {'id': 'q1', 'patient_id': 'queued', 'queue_date': '2027-03-02'}, 'q0': {'id': 'q0', 'patient_id': 'idle', 'queue_date': '2027-02-20'}}
        ..appointments = {'a0': {'id': 'a0', 'patient_id': 'idle', 'starts_at': '2027-02-20T08:00:00Z'}}
        ..outbox = [OutboxItem(id: 'o1', type: 'vital.record', payload: {}, createdAt: now, patientId: 'waitingOnly')]
        ..vitals = {
          for (var i = 0; i < 8; i++) 'v$i': {'id': 'v$i', 'patient_id': 'active', 'recorded_at': '2027-03-02T0$i:00:00Z'},
          'vx': {'id': 'vx', 'patient_id': 'idle', 'recorded_at': '2027-03-02T01:00:00Z'},
        };
      d.prune(now);
      expect(d.patients.keys.toSet(), {'active', 'queued', 'waitingOnly'}, reason: 'A patient with a reading waiting to be sent stays even without activity.');
      expect(d.encounters.keys, ['e1']);
      expect(d.queueEntries.keys, ['q1']);
      expect(d.appointments, isEmpty);
      expect(d.vitals.length, 5);
      expect(d.vitals.keys, containsAll(['v7', 'v6', 'v5', 'v4', 'v3']), reason: 'Only the newest five per patient.');
    });
  });

  group('sync results the person must see', () {
    test('a reading the server keeps answering "retry" is reported, and does not block newer ones', () async {
      final server = FakeServer();
      installSyncRoutes(server);
      final store = OfflineStore(MemoryVault());
      final s = svc(server, store);
      await s.sync();
      final stuck = await s.enqueueVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 70});
      server.routes['POST sync/mutations'] = (r) => json({'data': [for (final m in jsonDecodeMap(r.body)['mutations'] as List) {'client_mutation_id': m['client_mutation_id'], 'status': 'retry'}]});
      final first = await s.sync();
      expect(first.retry, 1);
      expect(first.clean, false);
      expect(first.problem, contains('will be tried again'));

      final fresh = await s.enqueueVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 71});
      final orders = <List<String>>[];
      server.routes['POST sync/mutations'] = (r) {
        final order = [for (final m in jsonDecodeMap(r.body)['mutations'] as List) m['client_mutation_id'] as String];
        orders.add(order);
        return json({'data': [for (final id in order) {'client_mutation_id': id, 'status': id == stuck.id ? 'retry' : 'applied'}]});
      };
      await s.sync();
      expect(orders.first, [fresh.id, stuck.id], reason: 'The one that keeps failing goes to the back of the line.');
    });

    test('an answer this version cannot read is reported, not crashed on, and one bad row does not stop the feed', () async {
      final server = FakeServer();
      installSyncRoutes(server);
      final store = OfflineStore(MemoryVault());
      final s = svc(server, store);
      await s.sync();
      server.routes['GET sync/changes'] = (r) => json({'data': [
            {'seq': 11, 'type': 5, 'id': 'bad', 'op': 'upsert', 'data': {}},
            {'seq': 12, 'type': 'patient', 'id': 'p1', 'op': 'upsert', 'data': patientJson('p1', 'Adaeze', 'Okafor')},
          ], 'next_cursor': 12, 'has_more': false});
      final ok = await s.sync();
      expect(ok.pulled, 1);
      expect(store.data.patients['p1']!['first_name'], 'Adaeze');
      expect(store.data.cursor, 12, reason: 'The cursor moves past a row that cannot be read.');

      server.routes['GET sync/changes'] = (r) => json({'data': 'oops'});
      final bad = await s.sync();
      expect(bad.problem, contains('cannot read'));
      expect(bad.wiped, false);
    });
  });

  group('wiping tells the server, signing out warns, accounts do not mix', () {
    test('a deliberate sign-out releases the phone on the server first, then signs out', () async {
      final o = await enrolled();
      o.rig.server.routes['POST sync/devices/d1/revoke'] = (r) => json({'data': {'id': 'd1', 'status': 'revoked'}});
      await o.rig.session.logout();
      final calls = [for (final r in o.rig.server.requests) '${r.method} ${r.url.path.replaceFirst('/api/v1/', '')}'];
      expect(calls.indexOf('POST sync/devices/d1/revoke'), greaterThanOrEqualTo(0));
      expect(calls.indexOf('POST sync/devices/d1/revoke'), lessThan(calls.indexOf('POST auth/logout')));
      expect(o.rig.server.last('POST sync/devices/d1/revoke').body, contains('Removed from the phone'));
    });

    test('when the server already removed the phone, no second removal request is made', () async {
      final o = await enrolled();
      o.deviceServer.routes['POST sync/mutations'] = (r) => json({'error': {'code': 'device_revoked', 'message': 'x', 'details': {'wipe': true}}}, 403);
      await o.manager.recordVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 70});
      await o.manager.syncNow();
      expect(o.rig.server.requests.where((r) => r.url.path.endsWith('/revoke')), isEmpty);
    });

    test('a different account signing in on the same run wipes the earlier account\'s data immediately', () async {
      final o = await enrolled();
      expect(o.manager.state, OfflineState.ready);
      o.rig.session.userEmail = 'bob@example.test';
      o.rig.session.notifyListeners();
      await Future<void>.delayed(const Duration(milliseconds: 50));
      expect(o.manager.state, OfflineState.notSetUp);
      expect(o.manager.data.patients, isEmpty);
    });

    test('keystore failures at start-up reset the feature instead of leaving it stuck', () async {
      final o = await signedInOfflineRig();
      final broken = OfflineManager(
        session: o.rig.session,
        secrets: ExplodingSecrets(),
        pin: PinLock(MemorySecretValues(), iterations: 1000),
        store: OfflineStore(MemoryVault()),
        deviceApi: (t, org) => ApiClient(baseUrl: 'https://api.test/api/v1'),
      );
      await broken.init();
      expect(broken.state, OfflineState.notSetUp);
      expect(broken.message, contains('could not be read'));
    });

    testWidgets('signing out with unsent readings asks first; Cancel keeps everything, Continue erases', (t) async {
      final o = await enrolled();
      await o.manager.recordVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 70});
      o.rig.server.routes['POST sync/devices/d1/revoke'] = (r) => json({'data': {'id': 'd1'}});
      await t.pumpWidget(SaloraApp(session: o.rig.session, offline: o.manager));
      await t.pumpAndSettle();
      await t.tap(find.byTooltip('Sign out'));
      await t.pumpAndSettle();
      expect(find.textContaining('will erase 1 reading(s)'), findsOneWidget);
      await t.tap(find.text('Cancel'));
      await t.pumpAndSettle();
      expect(o.rig.session.status, SessionStatus.ready);
      expect(o.manager.unsentCount, 1);

      await t.tap(find.byTooltip('Sign out'));
      await t.pumpAndSettle();
      await t.tap(find.text('Continue anyway'));
      await t.pumpAndSettle();
      expect(o.rig.session.status, SessionStatus.loggedOut);
      expect(o.vault.destroyed, true);
    });

    testWidgets('signing out with nothing waiting does not ask', (t) async {
      final o = await enrolled();
      o.rig.server.routes['POST sync/devices/d1/revoke'] = (r) => json({'data': {'id': 'd1'}});
      await t.pumpWidget(SaloraApp(session: o.rig.session, offline: o.manager));
      await t.pumpAndSettle();
      await t.tap(find.byTooltip('Sign out'));
      await t.pumpAndSettle();
      expect(find.textContaining('will erase'), findsNothing);
      expect(o.rig.session.status, SessionStatus.loggedOut);
    });
  });

  group('PIN counter', () {
    test('two guesses at the same instant both count', () async {
      final secrets = MemorySecretValues();
      final pin = PinLock(secrets, iterations: 1000, maxAttempts: 5);
      await pin.set('482915');
      await Future.wait([pin.check('000111'), pin.check('000222')]);
      expect(await pin.attemptsLeft(), 3);
    });

    test('a damaged counter counts as used up, never as a fresh start', () async {
      final secrets = MemorySecretValues();
      final pin = PinLock(secrets, iterations: 1000);
      await pin.set('482915');
      secrets.map['salora.pin.tries'] = 'garbage';
      expect(await pin.check('482915'), PinResult.tooManyAttempts);
    });

    test('the try is counted before the slow comparison, so an interrupted check cannot give a free guess', () async {
      final secrets = MemorySecretValues();
      final pin = PinLock(secrets, iterations: 1000);
      await pin.set('482915');
      final pending = pin.check('000111');
      await Future<void>.delayed(Duration.zero);
      expect(int.parse(secrets.map['salora.pin.tries']!), greaterThanOrEqualTo(1));
      await pending;
    });
  });

  testWidgets('the outbox refuses to show an empty list while locked', (t) async {
    final o = await enrolled();
    t.view.physicalSize = const Size(800, 2600);
    t.view.devicePixelRatio = 1;
    addTearDown(t.view.reset);
    o.manager.lock();
    await t.pumpWidget(appWith(o.rig.session, OutboxScreen(manager: o.manager)));
    await t.pumpAndSettle();
    expect(find.textContaining('Locked'), findsOneWidget);
    expect(find.text('Nothing is waiting.'), findsNothing);
  });
}

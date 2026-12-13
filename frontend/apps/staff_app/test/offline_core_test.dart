import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:salora_staff/core/api_client.dart';
import 'package:salora_staff/offline/offline_store.dart';
import 'package:salora_staff/offline/pin_lock.dart';
import 'package:salora_staff/offline/sync_service.dart';
import 'package:salora_staff/offline/vault.dart';

import 'helpers.dart';
import 'offline_helpers.dart';

SyncService serviceFor(FakeServer server, OfflineStore store, {DateTime? now}) =>
    SyncService(api: ApiClient(baseUrl: 'https://api.test/api/v1', httpClient: server.client)..token = 'device-token'..organizationId = 'org1', store: store, clock: () => now ?? DateTime.utc(2027, 3, 2, 8));

void main() {
  group('encrypted vault', () {
    late Directory dir;
    late File file;
    late MemoryKeyStore keys;

    setUp(() async {
      dir = await Directory.systemTemp.createTemp('salora_vault_test');
      file = File('${dir.path}/offline.bin');
      keys = MemoryKeyStore();
    });

    tearDown(() async => dir.delete(recursive: true));

    test('stores data encrypted and reads it back', () async {
      final vault = EncryptedFileVault(file: file, keys: keys);
      await vault.write({'patients': {'p1': {'first_name': 'Zainabu', 'last_name': 'Quxlington'}}});
      final raw = await file.readAsBytes();
      expect(utf8.decode(raw, allowMalformed: true), isNot(contains('Zainabu')), reason: 'Patient names must not sit on disk in clear text.');
      expect(raw.length, greaterThan(28));
      expect((await vault.read())!['patients']['p1']['last_name'], 'Quxlington');
      expect(keys.key, isNotNull);
      expect(keys.key!.length, 32);
    });

    test('a changed file is refused, not half-trusted', () async {
      final vault = EncryptedFileVault(file: file, keys: keys);
      await vault.write({'a': 1});
      final bytes = await file.readAsBytes();
      bytes[bytes.length ~/ 2] ^= 0xff;
      await file.writeAsBytes(bytes);
      await expectLater(vault.read(), throwsA(isA<VaultException>()));
    });

    test('a vanished key makes the data unreadable', () async {
      final vault = EncryptedFileVault(file: file, keys: keys);
      await vault.write({'a': 1});
      keys.key = null;
      await expectLater(vault.read(), throwsA(isA<VaultException>()));
    });

    test('each write uses a fresh nonce, and destroy removes the file and the key', () async {
      final vault = EncryptedFileVault(file: file, keys: keys);
      await vault.write({'a': 1});
      final first = await file.readAsBytes();
      await vault.write({'a': 1});
      expect(await file.readAsBytes(), isNot(equals(first)));
      await vault.destroy();
      expect(await file.exists(), false);
      expect(keys.key, isNull);
      expect(await vault.read(), isNull);
    });

    test('the store wipes unreadable data instead of using it', () async {
      final vault = EncryptedFileVault(file: file, keys: keys);
      final store = OfflineStore(vault);
      store.data.patients['p1'] = {'id': 'p1'};
      await store.save();
      keys.key = List<int>.filled(32, 7);       // wrong key
      final fresh = OfflineStore(EncryptedFileVault(file: file, keys: keys));
      expect(await fresh.load(), false);
      expect(await file.exists(), false);
      expect(fresh.data.patients, isEmpty);
    });
  });

  group('PIN lock', () {
    test('rejects easy PINs and accepts a reasonable one', () {
      expect(PinLock.validate('123456'), isNotNull);
      expect(PinLock.validate('111111'), isNotNull);
      expect(PinLock.validate('654321'), isNotNull);
      expect(PinLock.validate('12345'), isNotNull);
      expect(PinLock.validate('abcdef'), isNotNull);
      expect(PinLock.validate('482915'), isNull);
    });

    test('stores only a salted hash, counts wrong tries and demands a wipe at the limit', () async {
      final secrets = MemorySecretValues();
      final pin = PinLock(secrets, iterations: 1000, maxAttempts: 3);
      await pin.set('482915');
      expect(secrets.map.values.join(), isNot(contains('482915')));
      expect(await pin.check('000111'), PinResult.wrong);
      expect(await pin.attemptsLeft(), 2);
      expect(await pin.check('482915'), PinResult.ok, reason: 'A correct PIN resets the count.');
      expect(await pin.attemptsLeft(), 3);
      expect(await pin.check('111222'), PinResult.wrong);
      expect(await pin.check('111223'), PinResult.wrong);
      expect(await pin.check('111224'), PinResult.tooManyAttempts);
      await pin.clear();
      expect(await pin.isSet, false);
    });

    test('two people with the same PIN get different hashes (salted)', () async {
      final a = MemorySecretValues();
      final b = MemorySecretValues();
      await PinLock(a, iterations: 1000).set('482915');
      await PinLock(b, iterations: 1000).set('482915');
      expect(a.map['salora.pin.hash'], isNot(b.map['salora.pin.hash']));
    });
  });

  group('sync service', () {
    OfflineStore newStore() => OfflineStore(MemoryVault());

    test('uuid4 looks like a version 4 UUID and does not repeat', () {
      final ids = {for (var i = 0; i < 200; i++) uuid4()};
      expect(ids.length, 200);
      expect(ids.first, matches(RegExp(r'^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$')));
    });

    test('the first sync loads the working set page by page and remembers the cursor taken BEFORE reading', () async {
      final server = FakeServer();
      var page = 0;
      server.routes['GET sync/snapshot'] = (r) {
        page++;
        final q = r.url.queryParameters;
        if (page == 1) {
          expect(q.containsKey('cursor'), false, reason: 'The first page asks for the cursor.');
          return json({'data': [{'type': 'patient', 'data': patientJson('p1', 'Ada', 'Okafor')}], 'cursor': 42, 'next_after': 'p1', 'has_more': true});
        }
        expect(q['cursor'], '42', reason: 'Later pages keep the same cursor.');
        expect(q['after'], 'p1');
        return json({'data': [{'type': 'encounter', 'data': encounterJson('e1', 'p1')}, {'type': 'vital_sign', 'data': {'id': 'v1', 'patient_id': 'p1', 'pulse_bpm': 80}}], 'cursor': 42, 'next_after': null, 'has_more': false});
      };
      server.routes['GET sync/changes'] = (r) => json({'data': [], 'next_cursor': 42, 'has_more': false});
      final store = newStore();
      final report = await serviceFor(server, store).sync();
      expect(report.clean, true);
      expect(report.tookSnapshot, true);
      expect(store.data.cursor, 42);
      expect(store.data.patients.keys, ['p1']);
      expect(store.data.openEncountersFor('p1').single['id'], 'e1');
      expect(store.data.vitals.keys, ['v1']);
      expect(store.data.lastSyncAt, DateTime.utc(2027, 3, 2, 8));
    });

    test('a reading recorded offline is sent with its own id and time, and removed once the server has it', () async {
      final server = FakeServer();
      Map<String, dynamic>? pushed;
      installSyncRoutes(server, onPush: (b) => pushed = b);
      final store = newStore();
      final svc = serviceFor(server, store);
      await svc.sync();
      final item = await svc.enqueueVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 88, 'temperature_c': 37.2}, notes: ' at bedside ');
      expect(store.data.outbox.single.status, 'pending');
      expect(item.patientName, 'Ada Okafor');

      final report = await svc.sync();
      expect(report.sent, 1);
      expect(store.data.outbox, isEmpty);
      final m = (pushed!['mutations'] as List).single as Map;
      expect(m['client_mutation_id'], item.id);
      expect(m['type'], 'vital.record');
      expect(m['payload']['recorded_at'], '2027-03-02T08:00:00.000Z', reason: 'The time it was measured, not the time it was sent.');
      expect(m['payload']['pulse_bpm'], 88);
      expect(m['payload']['notes'], 'at bedside');
      expect(DateTime.parse(pushed!['device_time'] as String).isUtc, true);
    });

    test('a retried send that the server had already accepted is treated as done, never sent as new', () async {
      final server = FakeServer();
      installSyncRoutes(server);
      final store = newStore();
      final svc = serviceFor(server, store);
      await svc.sync();
      final item = await svc.enqueueVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 70});
      server.routes['POST sync/mutations'] = (r) => json({'data': [{'client_mutation_id': item.id, 'status': 'duplicate', 'original': {'vital_sign_id': 'v1', 'status': 'applied'}}]});
      final report = await svc.sync();
      expect(report.sent, 1);
      expect(store.data.outbox, isEmpty);
    });

    test('conflicts, rejections and retries are kept visible, not dropped', () async {
      final server = FakeServer();
      installSyncRoutes(server);
      final store = newStore();
      final svc = serviceFor(server, store);
      await svc.sync();
      final a = await svc.enqueueVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 70});
      final b = await svc.enqueueVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 71});
      final c = await svc.enqueueVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 72});
      server.routes['POST sync/mutations'] = (r) => json({'data': [
            {'client_mutation_id': a.id, 'status': 'conflict', 'reason': 'encounter_closed', 'conflict_id': 'c1'},
            {'client_mutation_id': b.id, 'status': 'rejected', 'code': 'validation_failed'},
            {'client_mutation_id': c.id, 'status': 'retry', 'code': 'integrity_race'},
          ]});
      final report = await svc.sync();
      expect([report.conflicts, report.rejected, report.retry], [1, 1, 1]);
      final byId = {for (final o in store.data.outbox) o.id: o};
      expect(byId[a.id]!.status, 'conflict');
      expect(byId[a.id]!.reason, 'encounter_closed');
      expect(byId[b.id]!.status, 'rejected');
      expect(byId[c.id]!.status, 'pending', reason: 'A transient failure keeps its id and is sent again next time.');
      // The conflicted and rejected ones are not sent again.
      var calls = 0;
      server.routes['POST sync/mutations'] = (r) {
        calls++;
        return json({'data': [{'client_mutation_id': c.id, 'status': 'applied'}]});
      };
      await svc.sync();
      expect(calls, 1);
      expect(store.data.outbox.map((o) => o.status).toList()..sort(), ['conflict', 'rejected']);
    });

    test('losing the connection mid-way keeps everything for next time', () async {
      final server = FakeServer();
      installSyncRoutes(server);
      final store = newStore();
      final svc = serviceFor(server, store);
      await svc.sync();
      await svc.enqueueVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 70});
      server.routes['POST sync/mutations'] = (r) => throw http.ClientException('lost');
      final report = await svc.sync();
      expect(report.offline, true);
      expect(report.clean, false);
      expect(store.data.outbox.single.status, 'pending');
    });

    test('the feed is applied in order: upserts replace, deletes remove, unknown types are ignored, and it pages', () async {
      final server = FakeServer();
      installSyncRoutes(server, snapshotItems: [
        {'type': 'patient', 'data': patientJson('p1', 'Ada', 'Okafor')},
        {'type': 'encounter', 'data': encounterJson('e1', 'p1')},
        {'type': 'queue_entry', 'data': {'id': 'q1', 'patient_id': 'p1', 'queue_date': '2027-03-02', 'status': 'waiting'}},
      ]);
      final store = newStore();
      final svc = serviceFor(server, store);
      await svc.sync();
      var calls = 0;
      server.routes['GET sync/changes'] = (r) {
        calls++;
        expect(r.url.queryParameters['cursor'], calls == 1 ? '10' : '15');
        return calls == 1
            ? json({'data': [{'seq': 11, 'type': 'patient', 'id': 'p1', 'op': 'upsert', 'data': patientJson('p1', 'Adaeze', 'Okafor')}, {'seq': 12, 'type': 'hologram', 'id': 'h', 'op': 'upsert', 'data': {'id': 'h'}}], 'next_cursor': 15, 'has_more': true})
            : json({'data': [{'seq': 16, 'type': 'queue_entry', 'id': 'q1', 'op': 'delete', 'data': null}], 'next_cursor': 16, 'has_more': false});
      };
      final report = await svc.sync();
      expect(report.pulled, 3);
      expect(store.data.patients['p1']!['first_name'], 'Adaeze');
      expect(store.data.queueEntries, isEmpty);
      expect(store.data.encounters.keys, ['e1']);
      expect(store.data.cursor, 16);
    });

    test('too far behind: the working set is reloaded but unsent readings are kept', () async {
      final server = FakeServer();
      installSyncRoutes(server);
      final store = newStore();
      final svc = serviceFor(server, store);
      await svc.sync();
      final item = await svc.enqueueVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 70});
      server.routes['POST sync/mutations'] = (r) => json({'data': [{'client_mutation_id': item.id, 'status': 'conflict', 'reason': 'device_offline_too_long'}]});
      server.routes['GET sync/changes'] = (r) => json({'error': {'code': 'full_resync_required', 'message': 'too far behind', 'details': {'wipe': true}}}, 409);
      server.routes['GET sync/snapshot'] = (r) => json({'data': [{'type': 'patient', 'data': patientJson('p9', 'New', 'Person')}, {'type': 'encounter', 'data': encounterJson('e9', 'p9')}], 'cursor': 99, 'next_after': null, 'has_more': false});
      final report = await svc.sync();
      expect(report.tookSnapshot, true);
      expect(store.data.patients.keys, ['p9'], reason: 'The old working set is gone.');
      expect(store.data.cursor, 99);
      expect(store.data.outbox.single.status, 'conflict', reason: 'What the nurse measured is kept for review, not erased.');
    });

    test('a device the server no longer trusts erases everything', () async {
      for (final response in [
        json({'error': {'code': 'device_revoked', 'message': 'wipe', 'details': {'wipe': true}}}, 403),
        json({'error': {'code': 'unauthenticated', 'message': 'Authentication required.'}}, 401),
      ]) {
        final server = FakeServer();
        installSyncRoutes(server);
        final store = newStore();
        final svc = serviceFor(server, store);
        await svc.sync();
        await svc.enqueueVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 70});
        server.routes['POST sync/mutations'] = (r) => response;
        final report = await svc.sync();
        expect(report.wiped, true);
        expect(store.data.patients, isEmpty);
        expect(store.data.outbox, isEmpty);
        expect((store.vault as MemoryVault).destroyed, true);
      }
    });

    test('a wrong phone clock is reported in plain words and nothing is lost', () async {
      final server = FakeServer();
      installSyncRoutes(server);
      final store = newStore();
      final svc = serviceFor(server, store);
      await svc.sync();
      await svc.enqueueVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 70});
      server.routes['POST sync/mutations'] = (r) => json({'error': {'code': 'clock_skew', 'message': 'x', 'details': {'offset_seconds': 3600}}}, 409);
      final report = await svc.sync();
      expect(report.problem, contains('clock'));
      expect(store.data.outbox.single.status, 'pending');
    });
  });
}

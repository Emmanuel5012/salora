import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/offline/offline_manager.dart';
import 'package:salora_staff/offline/offline_store.dart';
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

void main() {
  test('the web build offers no offline mode', () async {
    final o = await signedInOfflineRig(supported: false);
    await o.manager.init();
    expect(o.manager.state, OfflineState.unsupported);
  });

  test('setting up: request, wait for someone else to approve, collect the token, choose a PIN, load the working set', () async {
    final o = await signedInOfflineRig();
    final m = o.manager;
    await m.init();
    expect(m.state, OfflineState.notSetUp);

    await m.requestDevice(name: 'Ward phone', facilityId: 'f1');
    expect(m.state, OfflineState.awaitingApproval);
    expect(o.rig.server.last('POST sync/devices').body, allOf(contains('"facility_ids":["f1"]'), contains('Ward phone')));

    await m.checkApproval();
    expect(m.state, OfflineState.awaitingApproval);
    expect(m.message, contains('Still waiting'));
    expect(o.rig.server.requests.where((r) => r.url.path.endsWith('/token')), isEmpty, reason: 'The token is only collected once approved.');

    o.deviceStatus = 'approved';
    await m.checkApproval();
    expect(m.state, OfflineState.needsPin);
    expect(o.secrets.map['salora.sync.credentials'], contains('dev-token'), reason: 'The token goes to the keystore, never into the data file.');
    expect(await o.vault.read(), isNull);

    await m.setPin('111111');
    expect(m.state, OfflineState.needsPin);
    expect(m.message, contains('too easy'));
    await m.setPin('482915');
    expect(m.state, OfflineState.mustSync);

    final report = await m.syncNow();
    expect(report!.clean, true);
    expect(m.state, OfflineState.ready);
    expect(m.data.patients.keys, ['p1']);
    expect(o.deviceServer.last('GET sync/snapshot').headers['Authorization'], 'Bearer dev-token');
    expect(o.deviceServer.last('GET sync/snapshot').headers['X-Organization'], 'org1');
  });

  test('a request that is turned down starts over, with an explanation', () async {
    final o = await signedInOfflineRig();
    await o.manager.init();
    await o.manager.requestDevice(name: 'Ward phone', facilityId: 'f1');
    o.deviceStatus = 'revoked';
    await o.manager.checkApproval();
    expect(o.manager.state, OfflineState.notSetUp);
    expect(o.manager.message, contains('not approved'));
  });

  test('locking removes patient data from memory; the PIN brings it back; wrong PINs count down and then erase everything', () async {
    final o = await enrolled();
    final m = o.manager;
    m.lock();
    expect(m.state, OfflineState.locked);
    expect(m.data.patients, isEmpty, reason: 'Nothing readable stays in memory while locked.');

    await m.unlock('000111');
    expect(m.state, OfflineState.locked);
    expect(m.message, contains('4 tries left'));
    await m.unlock('482915');
    expect(m.state, OfflineState.ready);
    expect(m.data.patients.keys, ['p1']);

    m.lock();
    for (var i = 0; i < 5; i++) {
      await m.unlock('99888$i');
    }
    expect(m.state, OfflineState.notSetUp);
    expect(m.message, contains('erased'));
    expect(o.vault.destroyed, true);
    expect(o.secrets.map, isEmpty, reason: 'Token and PIN hash are gone too.');
  });

  test('data older than the allowed period cannot be used until the device has connected again', () async {
    final o = await enrolled();
    final m = o.manager;
    expect(m.expired, false);
    expect(m.validUntil, DateTime.utc(2027, 3, 5, 8));
    m.lock();
    o.clockNow = DateTime.utc(2027, 3, 5, 9);        // 73 hours later
    await m.unlock('482915');
    expect(m.state, OfflineState.mustSync);
    expect(m.expired, true);
    await expectLater(m.recordVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 70}), throwsStateError);
    await m.syncNow();
    expect(m.state, OfflineState.ready);
    expect(m.expired, false);
  });

  test('readings are saved on the device, survive a lock, and are sent by the next sync', () async {
    final o = await enrolled();
    final m = o.manager;
    await m.recordVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 91}, notes: 'x');
    expect(m.unsentCount, 1);
    m.lock();
    await m.unlock('482915');
    expect(m.unsentCount, 1, reason: 'Locked data is encrypted on disk and comes back with the PIN.');
    final report = await m.syncNow();
    expect(report!.sent, 1);
    expect(m.unsentCount, 0);
  });

  test('signing out erases the offline data; an expired login does not', () async {
    final o = await enrolled();
    await o.manager.recordVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 91});
    o.rig.server.routes['GET auth/me'] = (r) => json({'error': {'code': 'unauthenticated', 'message': 'x'}}, 401);
    await o.rig.session.restore();                     // simulates an expired login being noticed
    expect(o.manager.state, OfflineState.locked, reason: 'A lapsed login locks the phone data (it stays behind the PIN).');
    expect(o.manager.data.patients, isEmpty, reason: 'Nothing readable stays in memory.');
    expect(o.manager.outboxTotal, 1, reason: 'A lapsed login must not destroy unsent readings, and the phone still knows they exist.');
    expect((await o.vault.read())!['outbox'], hasLength(1));

    o.rig.session.api.token = 't';
    await o.rig.session.logout();
    expect(o.manager.state, OfflineState.notSetUp);
    expect(o.secrets.map, isEmpty);
    expect(o.vault.destroyed, true);
  });

  test('a different account signing in cannot reach the previous person\'s offline data', () async {
    final o = await enrolled();
    final stillThere = await o.vault.read();
    expect(stillThere, isNotNull);
    o.rig.session.userEmail = 'bob@example.test';
    await o.manager.init();
    expect(o.manager.state, OfflineState.notSetUp);
    expect(o.manager.message, contains('different account'));
    expect(await o.vault.read(), isNull);
  });

  test('when the server removes the device, the phone erases itself and says why', () async {
    final o = await enrolled();
    await o.manager.recordVital(patientId: 'p1', encounterId: 'e1', values: {'pulse_bpm': 91});
    o.deviceServer.routes['POST sync/mutations'] = (r) => json({'error': {'code': 'device_revoked', 'message': 'x', 'details': {'wipe': true}}}, 403);
    await o.manager.syncNow();
    expect(o.manager.state, OfflineState.notSetUp);
    expect(o.manager.message, contains('no longer enrolled'));
    expect(o.secrets.map, isEmpty);
    expect(o.vault.destroyed, true);
  });

  test('an unreadable data file is destroyed rather than trusted', () async {
    final broken = _BrokenVault();
    final store = OfflineStore(broken);
    expect(await store.load(), false);
    expect(broken.destroyed, true);
  });
}

class _BrokenVault extends MemoryVault {
  @override
  Future<Map<String, dynamic>?> read() async => throw VaultException('damaged');
}

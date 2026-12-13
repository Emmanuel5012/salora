// Talks to a REAL running API; skipped unless SALORA_LIVE_API (and SALORA_LIVE_PASSWORD, the demo password) are set.
// Run:  flutter test test/live_sync_smoke_test.dart --dart-define=SALORA_LIVE_API=http://127.0.0.1:8000/api/v1 --dart-define=SALORA_LIVE_PASSWORD=...
// Needs a freshly seeded demo organization (php artisan salora:seed-demo) and uses its nurse and administrator accounts.
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/core/api_client.dart';
import 'package:salora_staff/offline/offline_store.dart';
import 'package:salora_staff/offline/sync_service.dart';
import 'package:salora_staff/offline/vault.dart';

const _api = String.fromEnvironment('SALORA_LIVE_API');
const _pw = String.fromEnvironment('SALORA_LIVE_PASSWORD');

Future<ApiClient> login(String role) async {
  final c = ApiClient(baseUrl: _api);
  final res = await c.post('auth/login', body: {'email': 'demo.$role@salora-demo.example.test', 'password': _pw, 'device_name': 'live-smoke'});
  c.token = (res['data'] as Map)['token'] as String;
  final me = await c.get('auth/me');
  c.organizationId = ((me['data'] as Map)['memberships'] as List).first['organization_id'] as String;
  return c;
}

void main() {
  final skip = (_api.isEmpty || _pw.isEmpty) ? 'set SALORA_LIVE_API and SALORA_LIVE_PASSWORD to run against a live API' : null;

  test('the real server and this app agree on the sync protocol, end to end', () async {
    final marker = 'live smoke ${DateTime.now().microsecondsSinceEpoch}';     // unique per run, so reruns on the same data still count correctly
    final nurse = await login('nurse');
    final admin = await login('hospital-administrator');

    // Today's activity: a queue, a walk-in and an open visit for a demo patient.
    final facility = (((await nurse.get('facilities'))['data'] as List).first as Map)['id'] as String;
    final patient = (((await nurse.get('patients', query: {'q': 'Adaeze'}))['data'] as List).first as Map)['id'] as String;
    final queue = ((await nurse.post('queues', body: {'facility_id': facility, 'name': 'Smoke OPD ${DateTime.now().millisecondsSinceEpoch}'}))['data'] as Map)['id'] as String;
    await nurse.post('queues/$queue/walk-in', body: {'patient_id': patient, 'reason': 'Cough'});
    final encounter = ((await nurse.post('encounters', body: {'patient_id': patient, 'facility_id': facility, 'type': 'outpatient'}))['data'] as Map)['id'] as String;

    // Enrol a device: the nurse asks, the administrator approves, the nurse collects the token.
    final device = ((await nurse.post('sync/devices', body: {'name': 'smoke phone', 'platform': 'android', 'facility_ids': [facility]}))['data'] as Map)['id'] as String;
    await admin.post('sync/devices/$device/approve');
    final token = (((await nurse.post('sync/devices/$device/token'))['data'] as Map)['token']) as String;

    final deviceApi = ApiClient(baseUrl: _api)
      ..token = token
      ..organizationId = nurse.organizationId;
    final store = OfflineStore(MemoryVault());
    final svc = SyncService(api: deviceApi, store: store);

    // First sync: snapshot (patient + open visit) then nothing more to pull.
    final first = await svc.sync();
    expect(first.clean, true, reason: first.problem);
    expect(first.tookSnapshot, true);
    expect(store.data.patients.containsKey(patient), true);
    expect(store.data.openEncountersFor(patient).map((e) => e['id']), contains(encounter));
    expect(store.data.cursor, greaterThan(0));

    // Record a reading offline, send it, and see it on the server exactly once even if sent twice.
    final item = await svc.enqueueVital(patientId: patient, encounterId: encounter, values: {'pulse_bpm': 88, 'temperature_c': 37.2, 'systolic_mmhg': 120, 'diastolic_mmhg': 80}, notes: marker);
    final second = await svc.sync();
    expect(second.clean, true, reason: second.problem);
    expect(second.sent, 1);
    expect(store.data.outbox, isEmpty);

    final history = ((await nurse.get('patients/$patient/vital-signs'))['data'] as List).cast<Map<String, dynamic>>();
    expect(history.where((v) => v['notes'] == marker).length, 1);

    // Replaying the same mutation id (a lost reply) must not create a second reading.
    final replay = await deviceApi.post('sync/mutations', body: {'device_time': DateTime.now().toUtc().toIso8601String(), 'mutations': [{'client_mutation_id': item.id, 'type': 'vital.record', 'payload': item.payload}]});
    expect(((replay['data'] as List).first as Map)['status'], 'duplicate');
    final again = ((await nurse.get('patients/$patient/vital-signs'))['data'] as List).cast<Map<String, dynamic>>();
    expect(again.where((v) => v['notes'] == marker).length, 1);

    // The feed reflects the new reading on the next pull (the server holds rows back for a few seconds so late commits are never skipped),
    // and a revoked device is told to erase itself.
    await Future<void>.delayed(const Duration(seconds: 7));
    await svc.sync();
    expect(store.data.vitals.values.any((v) => v['pulse_bpm'] == 88), true);
    await nurse.post('sync/devices/$device/revoke', body: {'reason': 'live smoke test finished'});
    final last = await svc.sync();
    expect(last.wiped, true);
    expect(store.data.patients, isEmpty);
  }, skip: skip);
}

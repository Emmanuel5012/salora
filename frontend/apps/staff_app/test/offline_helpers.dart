import 'package:salora_staff/core/api_client.dart';
import 'package:salora_staff/offline/offline_manager.dart';
import 'package:salora_staff/offline/offline_store.dart';
import 'package:salora_staff/offline/pin_lock.dart';
import 'package:salora_staff/offline/vault.dart';

import 'helpers.dart';

Map<String, dynamic> patientJson(String id, String first, String last) => {'id': id, 'mrn': 'MRN-$id', 'first_name': first, 'last_name': last, 'middle_name': null, 'date_of_birth': '1990-01-01', 'sex': 'female', 'status': 'active', 'allergies': []};

Map<String, dynamic> encounterJson(String id, String patientId) => {'id': id, 'patient_id': patientId, 'facility_id': 'f1', 'type': 'outpatient', 'status': 'open', 'started_at': '2027-03-02T07:00:00Z'};

/// A server that holds a working set and answers the sync routes the way the real one does.
void installSyncRoutes(FakeServer s, {List<Map<String, dynamic>>? snapshotItems, int cursor = 10, void Function(Map<String, dynamic> body)? onPush}) {
  final items = snapshotItems ?? [{'type': 'patient', 'data': patientJson('p1', 'Ada', 'Okafor')}, {'type': 'encounter', 'data': encounterJson('e1', 'p1')}];
  s.routes['GET sync/snapshot'] = (r) => json({'data': items, 'cursor': cursor, 'next_after': null, 'has_more': false});
  s.routes['GET sync/changes'] = (r) => json({'data': [], 'next_cursor': cursor, 'has_more': false});
  s.routes['POST sync/mutations'] = (r) {
    final body = jsonDecodeMap(r.body);
    onPush?.call(body);
    return json({'data': [for (final m in body['mutations'] as List) {'client_mutation_id': m['client_mutation_id'], 'status': 'applied', 'vital_sign_id': 'v-${m['client_mutation_id']}'}]});
  };
}

class OfflineRig {
  OfflineRig({this.supported = true, DateTime? now}) : clockNow = now ?? DateTime.utc(2027, 3, 2, 8) {
    final base = Rig();
    rig = base;
    manager = OfflineManager(
      session: base.session,
      secrets: secrets,
      pin: PinLock(secrets, iterations: 1000, maxAttempts: 5),
      store: OfflineStore(vault),
      deviceApi: (token, org) => ApiClient(baseUrl: 'https://api.test/api/v1', httpClient: deviceServer.client)
        ..token = token
        ..organizationId = org,
      supported: supported,
      clock: () => clockNow,
    );
  }

  late final Rig rig;
  final deviceServer = FakeServer();      // answers device-token (sync) calls
  final secrets = MemorySecretValues();
  final vault = MemoryVault();
  late final OfflineManager manager;
  DateTime clockNow;
  final bool supported;
  String deviceStatus = 'requested';
}

/// A rig whose user is signed in (ada@example.test, Grace Hospital) and whose server supports device enrolment.
Future<OfflineRig> signedInOfflineRig({bool supported = true, DateTime? now}) async {
  final o = OfflineRig(supported: supported, now: now);
  final s = o.rig.server;
  s.routes['POST auth/login'] = (r) => json({'data': {'token': 't', 'token_type': 'Bearer', 'requires_mfa': false}});
  s.routes['GET auth/me'] = (r) => json(me());
  s.routes['POST auth/logout'] = (r) => json({'data': {'message': 'Logged out.'}});
  s.routes['POST sync/devices'] = (r) => json({'data': {'id': 'd1', 'status': 'requested'}}, 201);
  s.routes['GET sync/my-devices'] = (r) => json({'data': [{'id': 'd1', 'status': o.deviceStatus}]});
  s.routes['POST sync/devices/d1/token'] = (r) => json({'data': {'device': {'id': 'd1'}, 'token': 'dev-token'}}, 201);
  installSyncRoutes(o.deviceServer);
  await o.rig.session.login('ada@example.test', 'pw');
  return o;
}

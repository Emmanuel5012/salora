import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:salora_staff/core/api_client.dart';
import 'package:salora_staff/core/config.dart';
import 'package:salora_staff/core/token_store.dart';
import 'package:salora_staff/core/session.dart';

import 'helpers.dart';

Rig rigWithLogin({bool mfa = false, Map<String, dynamic>? profile}) {
  final rig = Rig();
  rig.server.routes['POST auth/login'] = (r) => json({'data': {'token': mfa ? 'pending-token' : 'full-token', 'token_type': 'Bearer', 'requires_mfa': mfa}});
  rig.server.routes['POST auth/mfa/verify'] = (r) => json({'data': {'token': 'full-token', 'token_type': 'Bearer', 'requires_mfa': false}});
  rig.server.routes['GET auth/me'] = (r) => json(profile ?? me());
  rig.server.routes['POST auth/logout'] = (r) => json({'data': {'message': 'Logged out.'}});
  return rig;
}

void main() {
  test('login without MFA stores the token and lands in the only organization', () async {
    final rig = rigWithLogin();
    await rig.session.login(' ada@example.test ', 'pw');
    expect(rig.session.status, SessionStatus.ready);
    expect(rig.session.current!.organizationName, 'Grace Hospital');
    expect(rig.api.organizationId, 'org1');
    expect(await rig.store.readToken(), 'full-token');
    expect(rig.session.can('patients.view'), true);
    expect(rig.session.can('billing.manage'), false);
    final body = rig.server.last('POST auth/login').body;
    expect(body, contains('"email":"ada@example.test"'), reason: 'Trimmed.');
    expect(body, contains('device_name'));
  });

  test('MFA: the pending token is kept in memory only until the code is verified', () async {
    final rig = rigWithLogin(mfa: true);
    await rig.session.login('ada@example.test', 'pw');
    expect(rig.session.status, SessionStatus.mfaRequired);
    expect(await rig.store.readToken(), isNull, reason: 'A half-authenticated token must never be persisted.');
    await rig.session.verifyMfa(' 123456 ');
    expect(rig.session.status, SessionStatus.ready);
    expect(await rig.store.readToken(), 'full-token');
    expect(rig.server.last('POST auth/mfa/verify').body, contains('"code":"123456"'));
  });

  test('a wrong code leaves the person on the MFA step', () async {
    final rig = rigWithLogin(mfa: true);
    rig.server.routes['POST auth/mfa/verify'] = (r) => json({'error': {'code': 'invalid_code', 'message': 'The code is invalid.'}}, 422);
    await rig.session.login('ada@example.test', 'pw');
    await expectLater(rig.session.verifyMfa('000000'), throwsA(isA<ApiException>()));
    expect(rig.session.status, SessionStatus.mfaRequired);
  });

  test('several organizations: choose one; the choice is remembered on restart', () async {
    final profile = me(memberships: [
      {'organization_id': 'org1', 'organization_name': 'Grace Hospital', 'status': 'active', 'roles': ['Nurse'], 'permissions': ['patients.view']},
      {'organization_id': 'org2', 'organization_name': 'Kano Clinic', 'status': 'active', 'roles': ['Doctor'], 'permissions': ['patients.view', 'patient-history.view']},
      {'organization_id': 'org3', 'organization_name': 'Old Org', 'status': 'suspended', 'roles': ['Doctor'], 'permissions': []},
    ]);
    final rig = rigWithLogin(profile: profile);
    await rig.session.login('a@b.test', 'pw');
    expect(rig.session.status, SessionStatus.chooseOrganization);
    expect(rig.session.memberships.map((m) => m.organizationId), ['org1', 'org2'], reason: 'Inactive memberships are not offered.');
    await rig.session.selectOrganization('org2');
    expect(rig.session.can('patient-history.view'), true);
    expect(rig.api.organizationId, 'org2');

    final again = Rig();
    again.store.token = 'full-token';
    again.store.organization = 'org2';
    again.server.routes['GET auth/me'] = (r) => json(profile);
    await again.session.restore();
    expect(again.session.status, SessionStatus.ready);
    expect(again.session.current!.organizationId, 'org2');
  });

  test('an account with no organization is signed out with an explanation', () async {
    final rig = rigWithLogin(profile: me(memberships: []));
    await rig.session.login('a@b.test', 'pw');
    expect(rig.session.status, SessionStatus.loggedOut);
    expect(rig.session.notice, contains('does not belong to an organization'));
    expect(await rig.store.readToken(), isNull);
    final platform = rigWithLogin(profile: me(memberships: [], platform: true));
    await platform.session.login('a@b.test', 'pw');
    expect(platform.session.notice, contains('administration console'));
  });

  test('an expired session signs the person out and says so', () async {
    final rig = rigWithLogin();
    await rig.session.login('ada@example.test', 'pw');
    rig.server.routes['GET patients'] = (r) => json({'error': {'code': 'unauthenticated', 'message': 'Authentication required.'}}, 401);
    await expectLater(rig.api.get('patients'), throwsA(isA<ApiException>()));
    await Future<void>.delayed(Duration.zero);
    expect(rig.session.status, SessionStatus.loggedOut);
    expect(rig.session.notice, contains('session ended'));
    expect(await rig.store.readToken(), isNull);
    expect(rig.api.token, isNull);
  });

  test('restoring while offline keeps the saved token', () async {
    final store = MemoryTokenStore()..token = 'saved';
    final api = ApiClient(baseUrl: 'https://api.test/api/v1', httpClient: MockClient((_) async => throw http.ClientException('offline')));
    final session = Session(api: api, store: store, config: const AppConfig(apiBaseUrl: 'https://api.test/api/v1'));
    await session.restore();
    expect(session.status, SessionStatus.loggedOut);
    expect(session.notice, contains('Cannot reach the server'));
    expect(await store.readToken(), 'saved', reason: 'Being offline is not a reason to forget who was signed in.');
  });

  test('restoring with a rejected token discards it', () async {
    final rig = Rig();
    rig.store.token = 'revoked';
    rig.server.routes['GET auth/me'] = (r) => json({'error': {'code': 'unauthenticated', 'message': 'Authentication required.'}}, 401);
    await rig.session.restore();
    expect(rig.session.status, SessionStatus.loggedOut);
    expect(await rig.store.readToken(), isNull);
  });
  test('logout works even when the server cannot be reached', () async {
    final rig = rigWithLogin();
    await rig.session.login('ada@example.test', 'pw');
    rig.server.routes['POST auth/logout'] = (r) => json({'error': {'code': 'x', 'message': 'down'}}, 500);
    await rig.session.logout();
    expect(rig.session.status, SessionStatus.loggedOut);
    expect(await rig.store.readToken(), isNull);
    expect(rig.session.current, isNull);
  });
}

import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:salora_staff/core/api_client.dart';

import 'helpers.dart';

void main() {
  test('sends the token and organization and parses a good answer', () async {
    final rig = Rig();
    rig.server.routes['GET patients'] = (r) => json({'data': []});
    rig.api
      ..token = 'secret-token'
      ..organizationId = 'org1';
    await rig.api.get('patients', query: {'q': 'ada'});
    final req = rig.server.last('GET patients');
    expect(req.headers['Authorization'], 'Bearer secret-token');
    expect(req.headers['X-Organization'], 'org1');
    expect(req.url.queryParameters['q'], 'ada');
  });

  test('maps the server error envelope to an ApiException', () async {
    final rig = Rig();
    rig.server.routes['POST auth/login'] = (r) => json({'error': {'code': 'invalid_credentials', 'message': 'The provided credentials are incorrect.'}}, 401);
    try {
      await rig.api.post('auth/login', body: {'email': 'a'});
      fail('should throw');
    } on ApiException catch (e) {
      expect(e.code, 'invalid_credentials');
      expect(e.status, 401);
      expect(e.message, contains('incorrect'));
    }
  });

  test('validation details give a readable field message', () async {
    final rig = Rig();
    rig.server.routes['POST x'] = (r) => json({'error': {'code': 'validation_failed', 'message': 'The given data was invalid.', 'details': {'email': ['The email field is required.']}}}, 422);
    try {
      await rig.api.post('x', body: {});
      fail('should throw');
    } on ApiException catch (e) {
      expect(e.firstFieldError, 'The email field is required.');
    }
  });

  test('an unreachable server becomes a network error, not a crash', () async {
    final api = ApiClient(baseUrl: 'https://api.test/api/v1', httpClient: MockClient((_) async => throw http.ClientException('no route')));
    expect(() => api.get('patients'), throwsA(isA<ApiException>().having((e) => e.isNetwork, 'isNetwork', true)));
  });

  test('a slow server times out with a network error', () async {
    final api = ApiClient(baseUrl: 'https://api.test/api/v1', timeout: const Duration(milliseconds: 50), httpClient: MockClient((_) => Completer<http.Response>().future));
    expect(() => api.get('patients'), throwsA(isA<ApiException>().having((e) => e.isNetwork, 'isNetwork', true)));
  });

  test('a proxy error page (not JSON) still gives a clean error', () async {
    final api = ApiClient(baseUrl: 'https://api.test/api/v1', httpClient: MockClient((_) async => http.Response('<html>Bad gateway</html>', 502)));
    expect(() => api.get('patients'), throwsA(isA<ApiException>().having((e) => e.code, 'code', 'http_502')));
  });

  test('401 on an authenticated call notifies the owner; 401 on login does not', () async {
    final rig = Rig();
    var calls = 0;
    rig.api.onUnauthorized = () => calls++;
    rig.server.routes['GET auth/me'] = (r) => json({'error': {'code': 'unauthenticated', 'message': 'Authentication required.'}}, 401);
    rig.server.routes['POST auth/login'] = (r) => json({'error': {'code': 'invalid_credentials', 'message': 'no'}}, 401);

    await expectLater(rig.api.post('auth/login', body: {}), throwsA(isA<ApiException>()));
    expect(calls, 0, reason: 'No token yet: a wrong password is not an expired session.');
    rig.api.token = 'old';
    await expectLater(rig.api.get('auth/me'), throwsA(isA<ApiException>()));
    expect(calls, 1);
  });
}

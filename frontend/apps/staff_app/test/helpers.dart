import 'dart:convert' as convert;
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'dart:convert';

import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:salora_staff/core/api_client.dart';
import 'package:salora_staff/core/config.dart';
import 'package:salora_staff/core/session.dart';
import 'package:salora_staff/core/token_store.dart';

typedef Handler = http.Response Function(http.Request request);

http.Response json(Object body, [int status = 200]) => http.Response(jsonEncode(body), status, headers: {'content-type': 'application/json'});

/// A pretend server: routes are "METHOD path" (path without the base URL), e.g. "POST auth/login".
class FakeServer {
  final Map<String, Handler> routes = {};

  /// Routes that answer later (for example after a test lets another action happen first).
  final Map<String, Future<http.Response> Function(http.Request)> slowRoutes = {};
  final List<http.Request> requests = [];

  MockClient get client => MockClient((request) async {
        requests.add(request);
        final path = request.url.path.replaceFirst('/api/v1/', '');
        final slow = slowRoutes['${request.method} $path'];
        if (slow != null) return slow(request);
        final handler = routes['${request.method} $path'];
        if (handler == null) return json({'error': {'code': 'not_found', 'message': 'No route in test: ${request.method} $path'}}, 404);
        return handler(request);
      });

  http.Request last(String route) => requests.lastWhere((r) => '${r.method} ${r.url.path.replaceFirst('/api/v1/', '')}' == route);
}

Map<String, dynamic> me({List<Map<String, dynamic>>? memberships, bool platform = false}) => {
      'data': {
        'id': 'u1',
        'name': 'Nurse Ada',
        'email': 'ada@example.test',
        'is_platform_staff': platform,
        'memberships': memberships ??
            [
              {'organization_id': 'org1', 'organization_name': 'Grace Hospital', 'status': 'active', 'roles': ['Nurse'], 'permissions': ['patients.view', 'patient-history.view']},
            ],
      },
    };

class Rig {
  Rig() {
    api = ApiClient(baseUrl: 'https://api.test/api/v1', httpClient: server.client);
    session = Session(api: api, store: store, config: const AppConfig(apiBaseUrl: 'https://api.test/api/v1'));
  }

  final server = FakeServer();
  final store = MemoryTokenStore();
  late final ApiClient api;
  late final Session session;
}

/// What the repository throws when the fake has no answer: looks like a lost connection.
ApiException networkDown() => ApiException(status: 0, code: 'network', message: 'Cannot reach the server. Check your connection.');

/// Provides a [Session] the way the app does, for widgets tested outside the full app.
class ChangeNotifierProviderHost extends StatelessWidget {
  const ChangeNotifierProviderHost({super.key, required this.session, required this.child});

  final Session session;
  final Widget child;

  @override
  Widget build(BuildContext context) => ChangeNotifierProvider<Session>.value(value: session, child: child);
}

/// A rig whose session is already signed in with [permissions] in "Grace Hospital".
Future<Rig> readyRig(List<String> permissions) async {
  final rig = Rig();
  rig.server.routes['POST auth/login'] = (r) => json({'data': {'token': 't', 'token_type': 'Bearer', 'requires_mfa': false}});
  rig.server.routes['GET auth/me'] = (r) => json(me(memberships: [
        {'organization_id': 'org1', 'organization_name': 'Grace Hospital', 'status': 'active', 'roles': ['Nurse'], 'permissions': permissions},
      ]));
  await rig.session.login('ada@example.test', 'pw');
  return rig;
}

/// The app shell the way production builds it: the session is provided ABOVE the navigator, so pushed screens can read it too.
Widget appWith(Session session, Widget home) => ChangeNotifierProvider<Session>.value(value: session, child: MaterialApp(home: home));


Map<String, dynamic> jsonDecodeMap(String s) => convert.jsonDecode(s) as Map<String, dynamic>;

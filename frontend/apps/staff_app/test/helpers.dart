import 'dart:convert' as convert;
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import 'package:salora_core/testing.dart';
import 'package:salora_staff/core/api_client.dart';
import 'package:salora_staff/core/config.dart';
import 'package:salora_staff/core/session.dart';
import 'package:salora_staff/core/token_store.dart';

export 'package:salora_core/testing.dart';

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

/// A rig whose session is already signed in with [permissions] in "Grace Hospital", whose plan has [modules] (null: the server does not say).
Future<Rig> readyRig(List<String> permissions, {List<String>? modules}) async {
  final rig = Rig();
  rig.server.routes['POST auth/login'] = (r) => json({'data': {'token': 't', 'token_type': 'Bearer', 'requires_mfa': false}});
  rig.server.routes['GET auth/me'] = (r) => json(me(memberships: [
        {'organization_id': 'org1', 'organization_name': 'Grace Hospital', 'status': 'active', 'roles': ['Nurse'], 'permissions': permissions, if (modules != null) 'modules': modules},
      ]));
  await rig.session.login('ada@example.test', 'pw');
  return rig;
}

/// The app shell the way production builds it: the session is provided ABOVE the navigator, so pushed screens can read it too.
Widget appWith(Session session, Widget home) => ChangeNotifierProvider<Session>.value(value: session, child: MaterialApp(home: home));


Map<String, dynamic> jsonDecodeMap(String s) => convert.jsonDecode(s) as Map<String, dynamic>;

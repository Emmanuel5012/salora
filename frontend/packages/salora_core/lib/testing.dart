import 'dart:convert';

import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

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

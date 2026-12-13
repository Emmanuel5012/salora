import 'package:flutter/material.dart';

import 'app.dart';
import 'core/api_client.dart';
import 'core/config.dart';
import 'core/session.dart';
import 'core/token_store.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  final config = AppConfig.fromEnvironment()..assertSafeForBuildMode();
  final api = ApiClient(baseUrl: config.apiBaseUrl);
  final session = Session(api: api, store: SecureTokenStore(), config: config);
  runApp(SaloraApp(session: session));
  await session.restore();
}

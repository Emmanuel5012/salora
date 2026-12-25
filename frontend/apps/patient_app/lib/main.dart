import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:salora_core/api_client.dart';
import 'package:salora_core/config.dart';
import 'package:salora_core/token_store.dart';

import 'app.dart';
import 'session.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  final config = AppConfig.fromEnvironment(deviceName: 'Salora app')..assertSafeForBuildMode();
  // People agree to the privacy notice when they register, so a released app must be able to show it.
  if (kReleaseMode && !siteUrl.startsWith('https://')) throw StateError('Release builds require the https:// address of the website (SALORA_SITE).');
  final session = PatientSession(api: ApiClient(baseUrl: config.apiBaseUrl), store: SecureTokenStore(), deviceName: config.deviceName);
  runApp(PatientApp(session: session));
  await session.restore();
}

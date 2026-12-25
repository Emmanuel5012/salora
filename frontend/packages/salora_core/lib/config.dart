import 'package:flutter/foundation.dart';

/// Build-time configuration. Nothing secret lives here: pass the server address with
/// `--dart-define=SALORA_API=https://api.example.ng/api/v1` when building.
class AppConfig {
  const AppConfig({required this.apiBaseUrl, this.deviceName = 'Salora Staff App'});

  /// Android emulators reach the host machine at 10.0.2.2.
  static const String _defaultApi = 'http://10.0.2.2:8000/api/v1';

  factory AppConfig.fromEnvironment({String deviceName = 'Salora Staff App'}) {
    const url = String.fromEnvironment('SALORA_API', defaultValue: _defaultApi);
    return AppConfig(apiBaseUrl: url, deviceName: deviceName);
  }

  final String apiBaseUrl;
  final String deviceName;

  /// A release build must never talk to the server in clear text: it would send passwords and patient data unencrypted.
  void assertSafeForBuildMode() {
    if (kReleaseMode && !apiBaseUrl.startsWith('https://')) {
      throw StateError('Release builds require an https:// API address (SALORA_API).');
    }
  }
}

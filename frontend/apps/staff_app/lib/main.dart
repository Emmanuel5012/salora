import 'dart:io';

import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:path_provider/path_provider.dart';

import 'app.dart';
import 'core/api_client.dart';
import 'core/config.dart';
import 'core/session.dart';
import 'core/token_store.dart';
import 'offline/biometric.dart';
import 'offline/offline_manager.dart';
import 'offline/offline_store.dart';
import 'offline/pin_lock.dart';
import 'offline/vault.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  final config = AppConfig.fromEnvironment()..assertSafeForBuildMode();
  final api = ApiClient(baseUrl: config.apiBaseUrl);
  final session = Session(api: api, store: SecureTokenStore(), config: config);
  final secrets = SecureSecretValues();
  OfflineManager? offline;
  if (!kIsWeb) {
    // Patient data kept for offline work lives in one encrypted file in the app's private storage; its key is in the platform keystore.
    final dir = await getApplicationSupportDirectory();
    offline = OfflineManager(
      session: session,
      secrets: secrets,
      pin: PinLock(secrets),
      biometric: LocalBiometricAuth(),
      store: OfflineStore(EncryptedFileVault(file: File('${dir.path}/offline.bin'), keys: SecureKeyStore())),
      deviceApi: (token, org) => ApiClient(baseUrl: config.apiBaseUrl)
        ..token = token
        ..organizationId = org,
    );
  }
  runApp(SaloraApp(session: session, offline: offline));
  await session.restore();
}

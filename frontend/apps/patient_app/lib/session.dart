import 'package:flutter/foundation.dart';
import 'package:salora_core/api_client.dart';
import 'package:salora_core/token_store.dart';

import 'models.dart';

/// Who is signed in on this phone. Searching for a hospital needs no account; booking and records do.
class PatientSession extends ChangeNotifier {
  PatientSession({required this.api, required this.store, this.deviceName = 'Salora app'}) {
    api.onUnauthorized = _expired;
  }

  final ApiClient api;
  final TokenStore store;
  final String deviceName;

  bool restoring = true;

  /// Why the person has to sign in again, when it was not their own choice.
  String? notice;

  /// Goes up each time the server refuses the stored sign-in, so the app can leave screens that need it.
  int expiries = 0;

  bool get signedIn => api.token != null;

  /// Trusts a stored token without asking the server: the first refused request ends the session, and a phone without a connection stays signed in.
  Future<void> restore() async {
    try {
      api.token = await store.readToken();
    } catch (_) {
      await _forget();                 // a keystore that cannot be read (for example after a phone restore) means signing in again
    }
    restoring = false;
    notifyListeners();
  }

  Future<void> signIn(String email, String password) async =>
      _start(await api.post('patient/login', body: {'email': email.trim(), 'password': password, 'device_name': deviceName}));

  Future<void> register(Map<String, Object> details) async => _start(await api.post('patient/register', body: {...details, 'device_name': deviceName}));

  Future<void> _start(Map<String, dynamic> response) async {
    final token = (response['data'] as Map)['token'] as String;
    await store.writeToken(token);
    api.token = token;
    notice = null;
    notifyListeners();
  }

  Future<void> signOut() async {
    try {
      await api.post('patient/logout');
    } on ApiException {
      // Signing out on this phone must work without a connection too.
    }
    await _end(null);
  }

  Future<Account> account() async => Account.fromJson(data(await api.get('patient/me')));

  Future<Account> changePhone(String phone) async => Account.fromJson(data(await api.patch('patient/me', body: {'phone': phone})));

  Future<void> changePassword(String current, String password) => api.post('patient/password', body: {'current_password': current, 'password': password});

  Future<void> closeAccount(String password) async {
    await api.post('patient/close-account', body: {'password': password});
    await _end('Your account is closed.');
  }

  void _expired() {
    if (signedIn) expiries++;
    _end('Please sign in again.');
  }

  Future<void> _end(String? why) async {
    if (!signedIn) return;
    api.token = null;
    notice = why;
    notifyListeners();
    await _forget();
  }

  Future<void> _forget() async {
    try {
      await store.clear();
    } catch (_) {
      // Nothing more can be done; the token is no longer used either way.
    }
  }
}

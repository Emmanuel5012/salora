import 'package:flutter_secure_storage/flutter_secure_storage.dart';

/// Where the session token and the chosen organization are kept between launches.
abstract class TokenStore {
  Future<String?> readToken();
  Future<void> writeToken(String token);
  Future<String?> readOrganization();
  Future<void> writeOrganization(String organizationId);
  Future<void> clear();
}

/// Platform keystore (Android Keystore / iOS Keychain). The token is never written to plain preferences or logs.
class SecureTokenStore implements TokenStore {
  SecureTokenStore([FlutterSecureStorage? storage]) : _s = storage ?? const FlutterSecureStorage();

  final FlutterSecureStorage _s;

  static const _tokenKey = 'salora.token';
  static const _orgKey = 'salora.organization';

  @override
  Future<String?> readToken() => _s.read(key: _tokenKey);

  @override
  Future<void> writeToken(String token) => _s.write(key: _tokenKey, value: token);

  @override
  Future<String?> readOrganization() => _s.read(key: _orgKey);

  @override
  Future<void> writeOrganization(String organizationId) => _s.write(key: _orgKey, value: organizationId);

  @override
  Future<void> clear() async {
    await _s.delete(key: _tokenKey);
    await _s.delete(key: _orgKey);
  }
}

/// For tests.
class MemoryTokenStore implements TokenStore {
  String? token;
  String? organization;

  @override
  Future<String?> readToken() async => token;

  @override
  Future<void> writeToken(String t) async => token = t;

  @override
  Future<String?> readOrganization() async => organization;

  @override
  Future<void> writeOrganization(String o) async => organization = o;

  @override
  Future<void> clear() async {
    token = null;
    organization = null;
  }
}

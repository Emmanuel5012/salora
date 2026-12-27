import 'package:flutter/foundation.dart';

import 'api_client.dart';
import 'config.dart';
import 'token_store.dart';

enum SessionStatus { restoring, loggedOut, mfaRequired, chooseOrganization, ready }

class Membership {
  Membership({required this.organizationId, required this.organizationName, required this.roles, required this.permissions, this.modules});

  factory Membership.fromJson(Map<String, dynamic> j) => Membership(
        organizationId: j['organization_id'] as String,
        organizationName: (j['organization_name'] ?? 'Organization') as String,
        roles: List<String>.from(j['roles'] as List? ?? const []),
        permissions: Set<String>.from(j['permissions'] as List? ?? const []),
        modules: j['modules'] is List ? Set<String>.from(j['modules'] as List) : null,
      );

  final String organizationId;
  final String organizationName;
  final List<String> roles;
  final Set<String> permissions;

  /// The departments of this hospital's plan, or null when the server did not say.
  final Set<String>? modules;
}

/// Who is signed in, in which organization, and what they may do. Screens listen to this and show only what the person can use;
/// that is a convenience, the server checks every request.
class Session extends ChangeNotifier {
  Session({required this.api, required this.store, required this.config}) {
    api.onUnauthorized = _expired;
  }

  final ApiClient api;
  final TokenStore store;
  final AppConfig config;

  SessionStatus status = SessionStatus.restoring;
  String? userName;
  String? userEmail;
  List<Membership> memberships = const [];
  Membership? current;

  /// A message to show on the sign-in screen (for example "Your session ended").
  String? notice;

  /// Run when the person deliberately signs out. The offline feature uses this to erase patient data from the device so the next person to
  /// sign in cannot see it. An EXPIRED login does not run these: a nurse whose 8 hour login lapsed mid-shift must not lose unsent readings
  /// (the offline data stays behind its PIN, and is erased if a different person signs in).
  final List<Future<void> Function()> onSignedOut = [];

  bool can(String permission) => current?.permissions.contains(permission) ?? false;

  /// Whether the hospital has a department at all, such as "radiology". A page for one it does not have would only show a refusal.
  bool has(String module) => current?.modules?.contains(module) ?? true;

  Future<void> restore() async {
    final token = await store.readToken();
    if (token == null) return _set(SessionStatus.loggedOut);
    api.token = token;
    try {
      await _loadProfile(preferred: await store.readOrganization());
    } on ApiException catch (e) {
      if (e.isNetwork) {
        // Keep the token: the person is probably just offline. Ask them to retry rather than signing them out.
        notice = e.message;
        return _set(SessionStatus.loggedOut, keepToken: true);
      }
      await _clear();
      _set(SessionStatus.loggedOut);
    }
  }

  /// Returns normally on success (check [status] for what comes next) and throws [ApiException] on failure.
  Future<void> login(String email, String password) async {
    notice = null;
    final res = await api.post('auth/login', body: {'email': email.trim(), 'password': password, 'device_name': config.deviceName});
    final data = res['data'] as Map<String, dynamic>;
    api.token = data['token'] as String;
    if (data['requires_mfa'] == true) {
      // The short-lived "MFA pending" token is held in memory only and can do nothing except complete the second step.
      return _set(SessionStatus.mfaRequired);
    }
    await store.writeToken(api.token!);
    await _loadProfile();
  }

  Future<void> verifyMfa(String code) async {
    final res = await api.post('auth/mfa/verify', body: {'code': code.trim(), 'device_name': config.deviceName});
    api.token = (res['data'] as Map<String, dynamic>)['token'] as String;
    await store.writeToken(api.token!);
    await _loadProfile();
  }

  Future<void> selectOrganization(String organizationId) async {
    final m = memberships.firstWhere((m) => m.organizationId == organizationId);
    current = m;
    api.organizationId = m.organizationId;
    await store.writeOrganization(m.organizationId);
    _set(SessionStatus.ready);
  }

  void switchOrganization() {
    if (memberships.length > 1) _set(SessionStatus.chooseOrganization);
  }

  Future<void> logout() async {
    // The hooks run FIRST, while the login is still valid, so they can tell the server (for example to release this phone's offline enrolment).
    for (final hook in List.of(onSignedOut)) {
      try {
        await hook();
      } catch (_) {
        // Signing out must always finish.
      }
    }
    try {
      if (api.token != null && status != SessionStatus.mfaRequired) await api.post('auth/logout');
    } on ApiException {
      // Signing out locally must work even without a connection.
    }
    await _clear();
    _set(SessionStatus.loggedOut);
  }

  Future<void> _loadProfile({String? preferred}) async {
    final res = await api.get('auth/me');
    final data = res['data'] as Map<String, dynamic>;
    userName = data['name'] as String?;
    userEmail = data['email'] as String?;
    memberships = (data['memberships'] as List)
        .cast<Map<String, dynamic>>()
        .where((m) => m['status'] == 'active')
        .map(Membership.fromJson)
        .toList();

    if (memberships.isEmpty) {
      await logoutQuietly(data['is_platform_staff'] == true
          ? 'Platform accounts sign in to the administration console, not this app.'
          : 'This account does not belong to an organization yet. Ask your administrator.');
      return;
    }
    if (memberships.length == 1) return selectOrganization(memberships.first.organizationId);
    final match = memberships.where((m) => m.organizationId == preferred);
    if (match.isNotEmpty) return selectOrganization(match.first.organizationId);
    _set(SessionStatus.chooseOrganization);
  }

  Future<void> logoutQuietly(String message) async {
    await _clear();
    notice = message;
    _set(SessionStatus.loggedOut);
  }

  void _expired() {
    if (status == SessionStatus.loggedOut) return;
    _clear().then((_) {
      notice = 'Your session ended. Please sign in again.';
      _set(SessionStatus.loggedOut);
    });
  }

  Future<void> _clear() async {
    api.token = null;
    api.organizationId = null;
    current = null;
    memberships = const [];
    userName = null;
    userEmail = null;
    await store.clear();
  }

  void _set(SessionStatus s, {bool keepToken = false}) {
    if (!keepToken && s == SessionStatus.loggedOut) api.token = null;
    status = s;
    notifyListeners();
  }
}

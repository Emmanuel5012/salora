import '../../core/api_client.dart';

/// Plain-words check of a new password, the same rules the server applies (at least 12 characters, with letters, upper and lower case, and a number).
/// Returns a problem to show, or null when the password is acceptable.
String? checkNewPassword(String password, String confirmation) {
  if (password.length < 12) return 'Use at least 12 characters.';
  if (!RegExp(r'[a-z]').hasMatch(password) || !RegExp(r'[A-Z]').hasMatch(password)) return 'Use both capital and small letters.';
  if (!RegExp(r'\d').hasMatch(password)) return 'Include at least one number.';
  if (password != confirmation) return 'The two passwords are different.';
  return null;
}

class PasswordRepository {
  PasswordRepository(this.api);

  final ApiClient api;

  /// Asks for a one-time code to be emailed. The server answers the same whether or not the address has an account.
  Future<String> requestCode(String email) async {
    final res = await api.post('auth/password/forgot', body: {'email': email.trim()});
    return ((res['data'] as Map?)?['message'] ?? 'If that email address belongs to an account, a code has been sent to it.') as String;
  }

  /// Sets the password with the code from the email (also how an invited person sets their first password).
  Future<void> reset({required String email, required String code, required String password, required String confirmation}) async {
    await api.post('auth/password/reset', body: {'email': email.trim(), 'code': code.trim(), 'password': password, 'password_confirmation': confirmation});
  }
}

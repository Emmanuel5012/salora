import 'dart:convert';
import 'dart:math';

import 'package:cryptography/cryptography.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

abstract class SecretValues {
  Future<String?> read(String key);
  Future<void> write(String key, String value);
  Future<void> delete(String key);
}

class SecureSecretValues implements SecretValues {
  SecureSecretValues([FlutterSecureStorage? s]) : _s = s ?? const FlutterSecureStorage();

  final FlutterSecureStorage _s;

  @override
  Future<String?> read(String key) => _s.read(key: key);

  @override
  Future<void> write(String key, String value) => _s.write(key: key, value: value);

  @override
  Future<void> delete(String key) => _s.delete(key: key);
}

class MemorySecretValues implements SecretValues {
  final Map<String, String> map = {};

  @override
  Future<String?> read(String key) async => map[key];

  @override
  Future<void> write(String key, String value) async => map[key] = value;

  @override
  Future<void> delete(String key) async => map.remove(key);
}

enum PinResult { ok, wrong, tooManyAttempts }

/// A short PIN that unlocks offline data on this device. It is stored only as a salted, slow hash, and too many wrong tries tell the
/// caller to WIPE the offline data (a lost phone must not be guessable at leisure).
class PinLock {
  PinLock(this.secrets, {this.iterations = 120000, this.maxAttempts = 5});

  final SecretValues secrets;
  final int iterations;
  final int maxAttempts;

  static const _hashKey = 'salora.pin.hash';
  static const _triesKey = 'salora.pin.tries';

  static String? validate(String pin) {
    if (!RegExp(r'^\d{6}$').hasMatch(pin)) return 'Use exactly 6 digits.';
    if (RegExp(r'^(\d)\1{5}$').hasMatch(pin) || '0123456789012'.contains(pin) || '9876543210987'.contains(pin)) return 'That PIN is too easy to guess.';
    return null;
  }

  Future<bool> get isSet async => await secrets.read(_hashKey) != null;

  Future<List<int>> _derive(String pin, List<int> salt) async {
    final algo = Pbkdf2(macAlgorithm: Hmac.sha256(), iterations: iterations, bits: 256);
    return (await algo.deriveKeyFromPassword(password: pin, nonce: salt)).extractBytes();
  }

  Future<void> set(String pin) async {
    final problem = validate(pin);
    if (problem != null) throw ArgumentError(problem);
    final r = Random.secure();
    final salt = List<int>.generate(16, (_) => r.nextInt(256));
    await secrets.write(_hashKey, '${base64Encode(salt)}:${base64Encode(await _derive(pin, salt))}');
    await secrets.write(_triesKey, '0');
  }

  Future<void> _queue = Future<void>.value();

  /// One PIN check at a time: a double tap cannot slip two guesses through one counter update.
  Future<T> _serial<T>(Future<T> Function() body) {
    final run = _queue.then((_) => body());
    _queue = run.then<void>((_) {}, onError: (Object _) {});
    return run;
  }

  Future<PinResult> check(String pin) => _serial(() => _check(pin));

  Future<PinResult> _check(String pin) async {
    final stored = await secrets.read(_hashKey);
    if (stored == null) return PinResult.tooManyAttempts;
    // The try is counted BEFORE the slow comparison, so killing the app mid-check cannot hand out a free guess.
    // A damaged counter counts as used up.
    final before = int.tryParse(await secrets.read(_triesKey) ?? '');
    if (before == null || before < 0) return PinResult.tooManyAttempts;
    final used = before + 1;
    await secrets.write(_triesKey, '$used');
    final parts = stored.split(':');
    final candidate = await _derive(pin, base64Decode(parts[0]));
    final expected = base64Decode(parts[1]);
    var diff = candidate.length ^ expected.length;
    for (var i = 0; i < candidate.length && i < expected.length; i++) {
      diff |= candidate[i] ^ expected[i];     // constant time
    }
    if (diff == 0) {
      await secrets.write(_triesKey, '0');
      return PinResult.ok;
    }
    return used >= maxAttempts ? PinResult.tooManyAttempts : PinResult.wrong;
  }

  Future<int> attemptsLeft() async => maxAttempts - (int.tryParse(await secrets.read(_triesKey) ?? '') ?? maxAttempts);

  Future<void> clear() async {
    await secrets.delete(_hashKey);
    await secrets.delete(_triesKey);
  }
}

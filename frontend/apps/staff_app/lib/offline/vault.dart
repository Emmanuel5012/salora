import 'dart:convert';
import 'dart:io';
import 'dart:math';
import 'dart:typed_data';

import 'package:cryptography/cryptography.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

/// Where the offline working set lives between launches. The real one is encrypted; tests use memory.
abstract class Vault {
  Future<Map<String, dynamic>?> read();
  Future<void> write(Map<String, dynamic> data);

  /// Removes the data AND whatever protects it.
  Future<void> destroy();
}

class VaultException implements Exception {
  VaultException(this.message);

  final String message;

  @override
  String toString() => 'VaultException($message)';
}

class MemoryVault implements Vault {
  Map<String, dynamic>? _data;
  bool destroyed = false;

  @override
  Future<Map<String, dynamic>?> read() async => _data == null ? null : jsonDecode(jsonEncode(_data)) as Map<String, dynamic>;

  @override
  Future<void> write(Map<String, dynamic> data) async => _data = jsonDecode(jsonEncode(data)) as Map<String, dynamic>;

  @override
  Future<void> destroy() async {
    _data = null;
    destroyed = true;
  }
}

/// Holds the vault's encryption key. In the app this is the platform keystore (Android Keystore / iOS Keychain); the key is never in the
/// data file and never leaves the device.
abstract class KeyStore {
  Future<List<int>?> read();
  Future<void> write(List<int> key);
  Future<void> delete();
}

class SecureKeyStore implements KeyStore {
  SecureKeyStore([FlutterSecureStorage? storage]) : _s = storage ?? const FlutterSecureStorage();

  final FlutterSecureStorage _s;
  static const _key = 'salora.vault.key';

  @override
  Future<List<int>?> read() async {
    final v = await _s.read(key: _key);
    return v == null ? null : base64Decode(v);
  }

  @override
  Future<void> write(List<int> key) => _s.write(key: _key, value: base64Encode(key));

  @override
  Future<void> delete() => _s.delete(key: _key);
}

class MemoryKeyStore implements KeyStore {
  List<int>? key;

  @override
  Future<List<int>?> read() async => key;

  @override
  Future<void> write(List<int> k) async => key = k;

  @override
  Future<void> delete() async => key = null;
}

/// One encrypted file (AES-256-GCM: confidential AND tamper-evident). A file that was altered, or that no longer matches the key
/// (for example the keystore was cleared), is reported as a [VaultException] so the caller discards it instead of trusting it.
class EncryptedFileVault implements Vault {
  EncryptedFileVault({required this.file, required this.keys});

  final File file;
  final KeyStore keys;
  final _algo = AesGcm.with256bits();

  Future<SecretKey> _key({required bool create}) async {
    var bytes = await keys.read();
    if (bytes == null) {
      if (!create) throw VaultException('The encryption key is missing.');
      final r = Random.secure();
      bytes = List<int>.generate(32, (_) => r.nextInt(256));
      await keys.write(bytes);
    }
    return SecretKey(bytes);
  }

  @override
  Future<Map<String, dynamic>?> read() async {
    if (!await file.exists()) return null;
    try {
      final bytes = await file.readAsBytes();
      final box = SecretBox.fromConcatenation(bytes, nonceLength: 12, macLength: 16);
      final clear = await _algo.decrypt(box, secretKey: await _key(create: false));
      return jsonDecode(utf8.decode(clear)) as Map<String, dynamic>;
    } on VaultException {
      rethrow;
    } catch (_) {
      throw VaultException('The offline data could not be read (changed, damaged or its key is gone).');
    }
  }

  @override
  Future<void> write(Map<String, dynamic> data) async {
    final box = await _algo.encrypt(utf8.encode(jsonEncode(data)), secretKey: await _key(create: true));
    final tmp = File('${file.path}.tmp');
    await tmp.writeAsBytes(Uint8List.fromList(box.concatenation()), flush: true);
    await tmp.rename(file.path);             // never leave a half-written file behind
  }

  @override
  Future<void> destroy() async {
    if (await file.exists()) await file.delete();
    final tmp = File('${file.path}.tmp');
    if (await tmp.exists()) await tmp.delete();
    await keys.delete();
  }
}

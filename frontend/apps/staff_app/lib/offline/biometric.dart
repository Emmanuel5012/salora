import 'package:flutter/services.dart';
import 'package:local_auth/local_auth.dart';

/// Unlocking with a fingerprint or face instead of typing the PIN. The phone's own biometric check does the matching: this app never sees or stores a
/// fingerprint or face. It only learns "yes, the owner confirmed" or "no".
abstract class BiometricAuth {
  /// True when the phone has biometrics set up and the app may use them.
  Future<bool> get available;

  /// Asks the phone to confirm the owner. False on a failed, cancelled or unavailable check (never throws).
  Future<bool> authenticate(String reason);
}

class NoBiometricAuth implements BiometricAuth {
  const NoBiometricAuth();

  @override
  Future<bool> get available async => false;

  @override
  Future<bool> authenticate(String reason) async => false;
}

class LocalBiometricAuth implements BiometricAuth {
  LocalBiometricAuth([LocalAuthentication? auth]) : _auth = auth ?? LocalAuthentication();

  final LocalAuthentication _auth;

  @override
  Future<bool> get available async {
    try {
      if (!await _auth.isDeviceSupported()) return false;
      final kinds = await _auth.getAvailableBiometrics();
      return kinds.isNotEmpty;
    } on PlatformException {
      return false;
    }
  }

  @override
  Future<bool> authenticate(String reason) async {
    try {
      // biometricOnly: the phone's screen-lock PIN is not accepted here, so this is a different factor from the app PIN, not a weaker second way in.
      return await _auth.authenticate(localizedReason: reason, options: const AuthenticationOptions(biometricOnly: true, stickyAuth: true));
    } on PlatformException {
      return false;
    }
  }
}

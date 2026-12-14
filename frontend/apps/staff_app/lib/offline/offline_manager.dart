import 'dart:convert';

import 'package:flutter/foundation.dart';

import '../core/api_client.dart';
import '../core/session.dart';
import 'biometric.dart';
import 'offline_models.dart';
import 'offline_store.dart';
import 'pin_lock.dart';
import 'sync_service.dart';

enum OfflineState {
  unsupported,       // for example the web build: no safe place to keep patient data
  notSetUp,
  awaitingApproval,  // a device was requested; someone else must approve it
  needsPin,          // approved and collected; choose a PIN before any data arrives
  locked,
  mustSync,          // unlocked, but the data is older than the allowed offline period (or the clock looks wrong): connect first
  ready,
}

/// Owns the offline feature's lifecycle on this device: enrolment, PIN, lock, sync. The rules (72 hours, wipe on removal,
/// wipe after too many wrong PINs, wipe on deliberate sign-out, lock when the login lapses) live here so every screen behaves the same.
class OfflineManager extends ChangeNotifier {
  OfflineManager({
    required this.session,
    required this.secrets,
    required this.pin,
    required this.store,
    required this.deviceApi,
    this.biometric = const NoBiometricAuth(),
    this.supported = true,
    this.maxOffline = const Duration(hours: 72),
    DateTime Function()? clock,
  }) : _clock = clock ?? DateTime.now {
    session.onSignedOut.add(_onDeliberateSignOut);
    session.addListener(_onSessionChanged);
  }

  final Session session;
  final SecretValues secrets;
  final PinLock pin;
  final OfflineStore store;

  /// Optional fingerprint or face unlock. It never replaces the PIN: the PIN is still needed to set up, and after a restart of the phone's lock it stays the way in.
  final BiometricAuth biometric;

  /// Builds a client that talks with the device token (the login client must never be used for sync routes).
  final ApiClient Function(String token, String organizationId) deviceApi;
  final bool supported;
  final Duration maxOffline;
  final DateTime Function() _clock;

  static const _credsKey = 'salora.sync.credentials';
  static const _pendingFacilityKey = 'salora.sync.pending_facility';
  static const _pendingKey = 'salora.sync.pending_device';
  static const _countKey = 'salora.offline.outbox_count';
  static const _biometricKey = 'salora.offline.biometric';

  OfflineState state = OfflineState.notSetUp;
  String? message;
  SyncReport? lastReport;
  bool busy = false;

  Map<String, String>? _creds;      // token, organization_id, device_id, user_email
  int _knownOutbox = 0;             // readings the server has not accepted, remembered even while the data is locked
  bool _initialised = false;

  OfflineData get data => store.data;

  DateTime? get validUntil => data.lastSyncAt?.add(maxOffline);

  /// True when the data is older than allowed, or when this phone's clock has been set BACK past what it showed while holding the data
  /// (the 72 hour rule must not be stretched by changing the date).
  bool get expired {
    final until = validUntil;
    if (until == null) return true;
    final now = _clock();
    if (!now.isBefore(until)) return true;
    final hw = data.clockHighWater;
    return hw != null && now.isBefore(hw.subtract(const Duration(minutes: 5)));
  }

  int get unsentCount => data.outbox.where((o) => o.status == 'pending').length;

  int get needsAttentionCount => data.outbox.where((o) => o.status != 'pending').length;

  /// Everything on the phone the server has not accepted, even while locked (warns before sign-out or a switch of organization).
  int get outboxTotal => (state == OfflineState.ready || state == OfflineState.mustSync) ? data.outbox.length : _knownOutbox;

  // ---------------------------------------------------------------- start-up

  /// Safe to call every time the offline screen opens: the first call works out the state; later calls only re-check who is signed in.
  Future<void> init() async {
    if (!supported) return _set(OfflineState.unsupported);
    try {
      final raw = await secrets.read(_credsKey);
      _knownOutbox = int.tryParse(await secrets.read(_countKey) ?? '') ?? 0;
      if (raw != null) {
        _creds = Map<String, String>.from(jsonDecode(raw) as Map);
        if (_mismatch()) {
          _initialised = false;
          return wipeAll(reason: 'Offline data from a different account was removed from this phone.');
        }
        if (_initialised) return;
        _initialised = true;
        return _set(await pin.isSet ? OfflineState.locked : OfflineState.needsPin);
      }
      if (_initialised && state != OfflineState.notSetUp && state != OfflineState.awaitingApproval) return;
      _initialised = true;
      _set(await secrets.read(_pendingKey) != null ? OfflineState.awaitingApproval : OfflineState.notSetUp);
    } catch (_) {
      // The keystore or the saved credentials cannot be read (for example after a restore from backup): start clean rather than stay stuck.
      await wipeAll(reason: 'The saved offline set-up could not be read, so it was removed. Set it up again.');
    }
  }

  bool _mismatch() => _creds != null && (_creds!['user_email'] != session.userEmail || _creds!['organization_id'] != session.current?.organizationId);

  /// Reacts to the login changing: a login that lapsed locks the data (it stays on the phone behind the PIN); a different account or
  /// organization erases it.
  void _onSessionChanged() {
    if (_creds == null) return;
    if (session.status == SessionStatus.ready && _mismatch()) {
      wipeAll(reason: 'Offline data from a different account was removed from this phone.');
    } else if (session.status == SessionStatus.loggedOut) {
      lock();
    }
  }

  // ---------------------------------------------------------------- enrolment (uses the normal login)

  Future<void> requestDevice({required String name, required String facilityId}) async {
    await _guard(() async {
      final res = await session.api.post('sync/devices', body: {'name': name, 'platform': defaultTargetPlatform == TargetPlatform.iOS ? 'ios' : 'android', 'facility_ids': [facilityId]});
      await secrets.write(_pendingKey, (res['data'] as Map<String, dynamic>)['id'] as String);
      await secrets.write(_pendingFacilityKey, facilityId);
      message = 'Requested. Ask your administrator to approve this device, then check again.';
      _set(OfflineState.awaitingApproval);
    });
  }

  /// Asks whether the pending device was approved and, if so, collects its token (shown once by the server).
  Future<void> checkApproval() async {
    await _guard(() async {
      final id = await secrets.read(_pendingKey);
      if (id == null) return _set(OfflineState.notSetUp);
      final list = ((await session.api.get('sync/my-devices'))['data'] as List).cast<Map<String, dynamic>>();
      final mine = list.where((d) => d['id'] == id);
      final status = mine.isEmpty ? 'revoked' : mine.first['status'];
      if (status == 'requested') {
        message = 'Still waiting for approval.';
        return notifyListeners();
      }
      if (status != 'approved') {
        await secrets.delete(_pendingKey);
        message = 'The request was not approved. You can ask again.';
        return _set(OfflineState.notSetUp);
      }
      final res = await session.api.post('sync/devices/$id/token');
      final token = (res['data'] as Map<String, dynamic>)['token'] as String;
      _creds = {'token': token, 'organization_id': session.current!.organizationId, 'device_id': id, 'user_email': session.userEmail ?? '', 'facility_id': await secrets.read(_pendingFacilityKey) ?? ''};
      await secrets.write(_credsKey, jsonEncode(_creds));
      await secrets.delete(_pendingKey);
      await secrets.delete(_pendingFacilityKey);
      message = 'Approved. Choose a PIN to protect patient data on this phone.';
      _set(OfflineState.needsPin);
    });
  }

  // ---------------------------------------------------------------- PIN and lock

  Future<void> setPin(String value) async {
    final problem = PinLock.validate(value);
    if (problem != null) {
      message = problem;
      return notifyListeners();
    }
    await pin.set(value);
    await store.wipe();                    // a fresh enrolment starts empty: nothing left over from before may be loaded
    await _remember();
    message = null;
    _set(OfflineState.mustSync);           // nothing is on the device yet: the first sync loads it
  }

  /// Whether this phone has fingerprint/face unlock switched on for the offline data.
  Future<bool> get biometricEnabled async => await secrets.read(_biometricKey) == '1';

  /// Switches on biometric unlock. Needs the data to be unlocked now, biometrics to exist on the phone, and the owner to confirm once.
  Future<bool> enableBiometric() async {
    if (state != OfflineState.ready && state != OfflineState.mustSync) return false;
    if (!await biometric.available) {
      message = 'This phone has no fingerprint or face set up.';
      notifyListeners();
      return false;
    }
    if (!await biometric.authenticate('Confirm it is you to use fingerprint or face for the offline data')) {
      message = 'Not confirmed, so fingerprint/face unlock stays off.';
      notifyListeners();
      return false;
    }
    await secrets.write(_biometricKey, '1');
    message = null;
    notifyListeners();
    return true;
  }

  Future<void> disableBiometric() async {
    await secrets.delete(_biometricKey);
    notifyListeners();
  }

  /// Unlocks with the phone's biometric check. A failed check does NOT count towards the wrong-PIN limit (the phone limits its own attempts), and never erases anything.
  Future<void> unlockWithBiometric() async {
    if (state != OfflineState.locked || !await biometricEnabled) return;
    if (!await biometric.available || !await biometric.authenticate('Unlock the offline patient data')) {
      message = 'Fingerprint or face was not recognised. Use your PIN.';
      return notifyListeners();
    }
    await _finishUnlock();
  }

  Future<void> unlock(String value) async {
    if (state != OfflineState.locked) return;
    final result = await pin.check(value);
    if (result == PinResult.tooManyAttempts) {
      await wipeAll(reason: 'Too many wrong PINs: the offline data on this phone was erased.');
      return;
    }
    if (result == PinResult.wrong) {
      message = 'Wrong PIN. ${await pin.attemptsLeft()} tries left before the offline data is erased.';
      return notifyListeners();
    }
    await _finishUnlock();
  }

  Future<void> _finishUnlock() async {
    if (!await store.load()) {
      await wipeAll(reason: 'The offline data could not be read, so it was removed. Set the device up again.');
      return;
    }
    await _remember();
    message = null;
    _set(expired ? OfflineState.mustSync : OfflineState.ready);
  }

  /// Drops patient data from memory (the encrypted copy stays on disk) until the PIN is entered again. A sync running right now is cancelled.
  void lock() {
    if (state != OfflineState.ready && state != OfflineState.mustSync) return;
    store.discard();
    _set(OfflineState.locked);
  }

  DateTime? _pausedAt;

  /// Called when the app goes to the background; coming back after [awayLimit] requires the PIN again.
  void appPaused() => _pausedAt = _clock();

  void appResumed({Duration awayLimit = const Duration(minutes: 2)}) {
    final at = _pausedAt;
    _pausedAt = null;
    if (at != null && _clock().difference(at) >= awayLimit) lock();
    checkExpiry();
  }

  /// Takes the data out of use once it is older than allowed (called on resume and by a timer while the offline screen is open).
  void checkExpiry() {
    if (state == OfflineState.ready && expired) {
      message = 'The data on this phone is more than ${maxOffline.inHours} hours old (or the clock looks wrong). Connect and sync to continue.';
      _set(OfflineState.mustSync);
    }
  }

  // ---------------------------------------------------------------- sync and entry

  Future<SyncReport?> syncNow() async {
    final creds = _creds;
    if (creds == null || busy || (state != OfflineState.ready && state != OfflineState.mustSync)) return null;
    SyncReport? report;
    await _guard(() async {
      final service = SyncService(api: deviceApi(creds['token']!, creds['organization_id']!), store: store, clock: _clock);
      report = await service.sync();
      if (report!.aborted) return;             // locked or erased while syncing: leave the state exactly as that left it
      lastReport = report;
      if (report!.wiped) {
        await wipeAll(reason: report!.problem, serverAlreadyRemoved: true);
        return;
      }
      message = report!.problem;
      await _remember();
      if (store.data.hasWorkingSet && !expired) _set(OfflineState.ready);
    });
    return report;
  }

  /// Every action on the device's data needs it unlocked, current, and the phone's clock believable.
  void _requireUsable() {
    if (state != OfflineState.ready) throw StateError('Offline data is not available.');
    if (expired) {
      checkExpiry();
      throw StateError('The offline data is too old. Connect and sync first.');
    }
    final now = _clock().toUtc();
    if (data.clockHighWater == null || now.isAfter(data.clockHighWater!)) data.clockHighWater = now;
  }

  SyncService get _service => SyncService(api: deviceApi('', ''), store: store, clock: _clock);

  /// The facility this phone was approved for (one facility per phone). Phones set up before this was remembered work it out from the
  /// data they hold, when that is unambiguous.
  String? get facilityId {
    final saved = _creds?['facility_id'];
    if (saved != null && saved.isNotEmpty) return saved;
    final seen = <String>{
      for (final q in data.queues.values) '${q['facility_id']}',
      for (final e in data.encounters.values) '${e['facility_id']}',
      for (final a in data.appointments.values) '${a['facility_id']}',
    }..remove('null');
    return seen.length == 1 ? seen.first : null;
  }

  /// Saves a reading on the device. Refused unless the data is unlocked, current and the phone's clock is believable.
  Future<void> recordVital({required String patientId, required String encounterId, required Map<String, Object?> values, String? notes}) async {
    _requireUsable();
    await _service.enqueueVital(patientId: patientId, encounterId: encounterId, values: values, notes: notes);
    await _remember();
    notifyListeners();
  }

  /// Saves a new patient on the device; the MRN is given by the server when it accepts the registration.
  Future<void> registerPatient({required String firstName, String? middleName, required String lastName, required String dateOfBirth, required String sex, String? phone}) async {
    _requireUsable();
    final facility = facilityId;
    if (facility == null) throw StateError('This phone does not know its facility yet. Sync once while online, then try again.');
    await _service.enqueueRegistration(facilityId: facility, firstName: firstName, middleName: middleName, lastName: lastName, dateOfBirth: dateOfBirth, sex: sex, phone: phone);
    await _remember();
    notifyListeners();
  }

  /// Saves "this appointment arrived" on the device.
  Future<void> checkIn({required String appointmentId, required String queueId, String priority = 'normal'}) async {
    _requireUsable();
    await _service.enqueueCheckIn(appointmentId: appointmentId, queueId: queueId, priority: priority);
    await _remember();
    notifyListeners();
  }
  Future<void> dismissOutboxItem(String id) async {
    if (state != OfflineState.ready) return;           // never write while locked: the in-memory data is empty then
    store.data.outbox.removeWhere((o) => o.id == id && o.status != 'pending');
    await store.save();
    await _remember();
    notifyListeners();
  }

  Future<void> _remember() async {
    _knownOutbox = store.data.outbox.length;
    await secrets.write(_countKey, '$_knownOutbox');
  }

  // ---------------------------------------------------------------- removal

  Future<void> _onDeliberateSignOut() => wipeAll();

  /// Erases everything on this phone. Unless the server already removed the device, it is also told (best effort) so the enrolment slot is
  /// freed and its token stops working.
  Future<void> wipeAll({String? reason, bool serverAlreadyRemoved = false}) async {
    final deviceId = _creds?['device_id'] ?? await _safeRead(_pendingKey);
    if (!serverAlreadyRemoved && deviceId != null && session.api.token != null) {
      try {
        await session.api.post('sync/devices/$deviceId/revoke', body: {'reason': 'Removed from the phone by the user'});
      } catch (_) {
        // Offline or already gone: the local erase must still happen.
      }
    }
    await store.wipe();
    await pin.clear();
    await secrets.delete(_credsKey);
    await secrets.delete(_pendingKey);
    await secrets.delete(_pendingFacilityKey);
    await secrets.delete(_countKey);
    await secrets.delete(_biometricKey);          // a wiped phone starts with biometric unlock off
    _creds = null;
    _knownOutbox = 0;
    _initialised = false;
    message = reason;
    _set(supported ? OfflineState.notSetUp : OfflineState.unsupported);
  }

  Future<String?> _safeRead(String key) async {
    try {
      return await secrets.read(key);
    } catch (_) {
      return null;
    }
  }

  Future<void> _guard(Future<void> Function() body) async {
    busy = true;
    notifyListeners();
    try {
      await body();
    } on ApiException catch (e) {
      message = e.isNetwork ? 'No connection. Try again when you are online.' : e.message;
    } finally {
      busy = false;
      notifyListeners();
    }
  }

  void _set(OfflineState s) {
    state = s;
    notifyListeners();
  }

  @override
  void dispose() {
    session.onSignedOut.remove(_onDeliberateSignOut);
    session.removeListener(_onSessionChanged);
    super.dispose();
  }
}

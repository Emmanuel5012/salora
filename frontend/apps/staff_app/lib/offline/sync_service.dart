import 'dart:math';

import '../core/api_client.dart';
import 'offline_models.dart';
import 'offline_store.dart';

String uuid4([Random? random]) {
  final r = random ?? Random.secure();
  final b = List<int>.generate(16, (_) => r.nextInt(256));
  b[6] = (b[6] & 0x0f) | 0x40;
  b[8] = (b[8] & 0x3f) | 0x80;
  final h = b.map((x) => x.toRadixString(16).padLeft(2, '0')).join();
  return '${h.substring(0, 8)}-${h.substring(8, 12)}-${h.substring(12, 16)}-${h.substring(16, 20)}-${h.substring(20)}';
}

class SyncReport {
  int sent = 0;
  int conflicts = 0;
  int rejected = 0;
  int retry = 0;
  int pulled = 0;
  bool offline = false;
  bool wiped = false;
  bool tookSnapshot = false;

  /// The phone was locked or erased while this sync ran: its result must not touch the state.
  bool aborted = false;

  /// Something a person must read (never swallowed).
  String? problem;

  bool get clean => problem == null && !offline && !wiped && !aborted && retry == 0;
}

class _Aborted implements Exception {}

/// The device's side of the sync protocol (see documentation/OFFLINE_SYNCHRONIZATION.md):
/// push the outbox, pull the change feed, reload the working set when the server says the device is too far behind.
/// The server decides everything; this class only moves data and records what the server answered.
///
/// A sync captures the store's generation when it starts. If the phone is locked, signed out or erased meanwhile, the generation changes
/// and the sync stops touching anything (it can neither bring locked data back nor write over a real outbox).
class SyncService {
  SyncService({required this.api, required this.store, DateTime Function()? clock}) : _clock = clock ?? DateTime.now;

  final ApiClient api;
  final OfflineStore store;
  final DateTime Function() _clock;
  late int _gen;

  OfflineData get _d => store.data;

  void _alive() {
    if (store.generation != _gen) throw _Aborted();
  }

  Future<void> _save() async {
    _alive();
    await store.save();
  }

  /// Records a reading on the device. It becomes real only when the server accepts it. If it cannot be stored, it is not kept in memory
  /// either, so a second tap cannot create a duplicate.
  Future<OutboxItem> enqueueVital({required String patientId, required String encounterId, required Map<String, Object?> values, String? notes}) async {
    final patient = store.data.patients[patientId];
    final item = OutboxItem(
      id: uuid4(),
      type: 'vital.record',
      payload: {
        'encounter_id': encounterId,
        // The moment it was measured, from this device's clock. The server refuses a clock that is far off.
        'recorded_at': _clock().toUtc().toIso8601String(),
        ...values,
        if (notes != null && notes.trim().isNotEmpty) 'notes': notes.trim(),
      },
      createdAt: _clock().toUtc(),
      patientId: patientId,
      patientName: patient == null ? null : '${patient['first_name'] ?? ''} ${patient['last_name'] ?? ''}'.trim(),
    );
    store.data.outbox.add(item);
    try {
      await store.save();
    } catch (_) {
      store.data.outbox.remove(item);
      rethrow;
    }
    return item;
  }

  /// Checks a new-patient form the way the server will, so mistakes are caught while the person is still with the patient.
  /// Returns a plain-words problem, or null when it is fine.
  static String? checkRegistration({required String firstName, required String lastName, required String dateOfBirth, required String sex, DateTime? now}) {
    if (firstName.trim().isEmpty) return 'Enter the first name.';
    if (lastName.trim().isEmpty) return 'Enter the last name.';
    final dob = DateTime.tryParse(dateOfBirth.trim());
    if (dob == null || dateOfBirth.trim().length != 10) return 'Enter the date of birth as year-month-day, for example 1990-04-23.';
    if (dob.isAfter(now ?? DateTime.now())) return 'The date of birth cannot be in the future.';
    if (dob.year < 1900) return 'Check the date of birth: it is before 1900.';
    if (!const ['male', 'female', 'other', 'unknown'].contains(sex)) return 'Choose male, female, other or unknown.';
    return null;
  }

  /// Saves a new patient on the device. The server gives the MRN only when it accepts the registration, and it never creates a patient that
  /// looks like an existing one without a person deciding: that case comes back as something needing attention.
  Future<OutboxItem> enqueueRegistration({required String facilityId, required String firstName, String? middleName, required String lastName, required String dateOfBirth, required String sex, String? phone}) async {
    final problem = checkRegistration(firstName: firstName, lastName: lastName, dateOfBirth: dateOfBirth, sex: sex, now: _clock());
    if (problem != null) throw ArgumentError(problem);
    final f = firstName.trim(), l = lastName.trim(), dob = dateOfBirth.trim();
    final waiting = _d.outbox.any((o) => o.type == 'patient.register' && o.status == 'pending' && '${o.payload['first_name']}'.toLowerCase() == f.toLowerCase() && '${o.payload['last_name']}'.toLowerCase() == l.toLowerCase() && o.payload['date_of_birth'] == dob);
    if (waiting) throw StateError('$f $l is already waiting to be registered on this phone.');
    final item = OutboxItem(
      id: uuid4(),
      type: 'patient.register',
      payload: {
        'first_name': f,
        if (middleName != null && middleName.trim().isNotEmpty) 'middle_name': middleName.trim(),
        'last_name': l,
        'date_of_birth': dob,
        'sex': sex,
        if (phone != null && phone.trim().isNotEmpty) 'phone': phone.trim(),
        'registered_facility_id': facilityId,
      },
      createdAt: _clock().toUtc(),
      patientName: '$f $l',
    );
    return _enqueue(item);
  }

  /// Saves "this appointment arrived" on the device. The queue must be one at the appointment's facility; the server checks that again.
  Future<OutboxItem> enqueueCheckIn({required String appointmentId, required String queueId, String priority = 'normal'}) async {
    final appt = _d.appointments[appointmentId];
    final queue = _d.queues[queueId];
    if (appt == null) throw StateError('That appointment is no longer on this phone.');
    if (queue == null || queue['facility_id'] != appt['facility_id']) throw StateError('Choose a queue at the appointment\'s facility.');
    if (_d.outbox.any((o) => o.type == 'appointment.check_in' && o.status == 'pending' && o.payload['appointment_id'] == appointmentId)) {
      throw StateError('This check-in is already waiting to be sent.');
    }
    final patient = _d.patients['${appt['patient_id']}'];
    final item = OutboxItem(
      id: uuid4(),
      type: 'appointment.check_in',
      payload: {'appointment_id': appointmentId, 'queue_id': queueId, 'priority': const ['normal', 'urgent', 'emergency'].contains(priority) ? priority : 'normal'},
      createdAt: _clock().toUtc(),
      patientId: '${appt['patient_id']}',
      patientName: patient == null ? null : '${patient['first_name'] ?? ''} ${patient['last_name'] ?? ''}'.trim(),
    );
    return _enqueue(item);
  }

  Future<OutboxItem> _enqueue(OutboxItem item) async {
    store.data.outbox.add(item);
    try {
      await store.save();
    } catch (_) {
      store.data.outbox.remove(item);
      rethrow;
    }
    return item;
  }

  Future<SyncReport> sync() async {
    _gen = store.generation;
    final report = SyncReport();
    try {
      if (!_d.hasWorkingSet) await _snapshot(report);
      await _push(report);
      await _pull(report);
      if (report.retry > 0 && report.problem == null) {
        report.problem = '${report.retry} reading(s) could not be accepted yet and will be tried again. They are safe on this phone.';
      }
    } on _Aborted {
      report.aborted = true;
    } on ApiException catch (e) {
      await _handle(e, report);
    } on TypeError {
      report.problem = 'The server sent something this version of the app cannot read. Nothing was lost; update the app if this keeps happening.';
    } on FormatException {
      report.problem = 'The server sent something this version of the app cannot read. Nothing was lost; update the app if this keeps happening.';
    }
    return report;
  }

  Future<void> _handle(ApiException e, SyncReport report) async {
    if (e.isNetwork) {
      report.offline = true;
    } else if (e.isUnauthorized || e.code == 'device_revoked' || e.code == 'device_unknown') {
      // The server no longer trusts this device (or its token is gone): nothing clinical may stay on it.
      if (store.generation == _gen) await store.wipe();
      report
        ..wiped = true
        ..problem = 'This device is no longer enrolled, so its offline data was removed. Set it up again if you still need it.';
    } else if (e.code == 'clock_skew') {
      report.problem = 'This phone\'s clock is wrong, so readings cannot be sent safely. Correct the date and time, then sync again.';
    } else {
      report.problem = e.message;
    }
  }

  // ---------------------------------------------------------------- push

  Future<void> _push(SyncReport report) async {
    while (true) {
      _alive();
      // Items the server keeps asking to retry go to the back, so they cannot block newer readings.
      final pending = _d.outbox.where((o) => o.status == 'pending').toList()
        ..sort((a, b) => a.attempts != b.attempts ? a.attempts.compareTo(b.attempts) : a.createdAt.compareTo(b.createdAt));
      final batch = pending.take(50).toList();
      if (batch.isEmpty) return;
      final res = await api.post('sync/mutations', body: {
        'device_time': _clock().toUtc().toIso8601String(),
        'mutations': [for (final o in batch) {'client_mutation_id': o.id, 'type': o.type, 'payload': o.payload}],
      });
      _alive();
      final byId = {for (final r in (res['data'] as List).cast<Map<String, dynamic>>()) r['client_mutation_id'] as String: r};
      var progressed = false;
      for (final o in batch) {
        final r = byId[o.id];
        if (r == null) continue;
        switch (r['status']) {
          case 'applied':
          case 'duplicate':
            _d.outbox.remove(o);          // the server has it (a duplicate means an earlier try got through)
            _remember(o, r['status'] == 'duplicate' ? Map<String, dynamic>.from((r['original'] as Map?) ?? const {}) : r);
            report.sent++;
            progressed = true;
          case 'conflict':
            o
              ..status = 'conflict'
              ..reason = (r['reason'] ?? 'conflict').toString();
            report.conflicts++;
            progressed = true;
          case 'rejected':
            o
              ..status = 'rejected'
              ..reason = (r['code'] ?? 'rejected').toString();
            report.rejected++;
            progressed = true;
          default:
            o.attempts++;                  // 'retry': stays pending, the same id is sent again later
        }
      }
      await _save();
      if (!progressed) {                  // only retries left: do not spin
        report.retry = _d.outbox.where((o) => o.status == 'pending').length;
        return;
      }
    }
  }

  /// Keeps what the server answered when it is something the person needs (an MRN, a queue ticket).
  void _remember(OutboxItem o, Map<String, dynamic> r) {
    final who = o.patientName ?? 'Patient';
    final text = switch (o.type) {
      'patient.register' => r['mrn'] == null ? null : 'Registered $who: MRN ${r['mrn']}',
      'appointment.check_in' => r['ticket_number'] == null ? null : 'Checked in $who: queue ticket ${r['ticket_number']}',
      _ => null,
    };
    if (text != null) _d.results.add(OfflineResult(at: _clock().toUtc(), text: text));
  }

  // ---------------------------------------------------------------- pull
  Future<void> _pull(SyncReport report) async {
    try {
      while (true) {
        _alive();
        final res = await api.get('sync/changes', query: {'cursor': '${_d.cursor}', 'limit': '200'});
        _alive();
        for (final c in (res['data'] as List).cast<Map<String, dynamic>>()) {
          try {
            _apply(c['type'] as String, c['op'] as String, (c['id'] ?? '') as String, c['data'] as Map<String, dynamic>?);
            report.pulled++;
          } on TypeError {
            // One malformed row must not stop the cursor for ever: skip it.
          }
        }
        _d.cursor = (res['next_cursor'] as num).toInt();
        _d.prune(_clock());
        await _save();
        if (res['has_more'] != true) break;
      }
    } on ApiException catch (e) {
      if (e.code != 'full_resync_required') rethrow;
      await _snapshot(report);             // too far behind: start from a fresh working set (the outbox is kept)
      return;
    }
    _touch();
    await _save();
  }

  void _touch() {
    final now = _clock().toUtc();
    _d.lastSyncAt = now;
    final hw = _d.clockHighWater;
    if (hw == null || now.isAfter(hw)) _d.clockHighWater = now;
  }

  void _apply(String type, String op, String id, Map<String, dynamic>? data, [OfflineData? into]) {
    final d = into ?? _d;
    final target = switch (type) {
      'patient' => d.patients,
      'encounter' => d.encounters,
      'appointment' => d.appointments,
      'queue_entry' => d.queueEntries,
      'queue' => d.queues,
      'vital_sign' => d.vitals,
      _ => null,
    };
    if (target == null) return;           // a type this app version does not know: ignore, never crash
    if (op == 'delete') {
      target.remove(id);
    } else if (data != null) {
      final key = (data['id'] ?? id) as String;
      if (type == 'vital_sign' && data['entered_in_error'] == true) {
        target.remove(key);               // a corrected reading must not be shown as a valid one
      } else {
        target[key] = Map<String, dynamic>.from(data);
      }
    }
  }

  // ---------------------------------------------------------------- snapshot

  Future<void> _snapshot(SyncReport report) async {
    final fresh = OfflineData();
    String? after;
    int? cursor;
    while (true) {
      _alive();
      final res = await api.get('sync/snapshot', query: {if (after != null) 'after': after, if (cursor != null) 'cursor': '$cursor', 'limit': '25'});
      _alive();
      cursor ??= (res['cursor'] as num).toInt();
      for (final i in (res['data'] as List).cast<Map<String, dynamic>>()) {
        try {
          _apply(i['type'] as String, 'upsert', '', i['data'] as Map<String, dynamic>, fresh);
        } on TypeError {
          // skip a malformed item
        }
      }
      if (res['has_more'] != true) break;
      after = res['next_after'] as String?;
      if (after == null) break;
    }
    _alive();
    fresh
      ..cursor = cursor
      ..outbox = _d.outbox                   // unsent readings survive a reload
      ..results = _d.results
      ..clockHighWater = _d.clockHighWater
      ..lastSyncAt = _clock().toUtc();
    final hw = fresh.clockHighWater;
    if (hw == null || fresh.lastSyncAt!.isAfter(hw)) fresh.clockHighWater = fresh.lastSyncAt;
    fresh.prune(_clock());
    store.data = fresh;
    await _save();
    report.tookSnapshot = true;
  }
}

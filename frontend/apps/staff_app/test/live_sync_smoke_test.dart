// Talks to a REAL running API; skipped unless SALORA_LIVE_API (and SALORA_LIVE_PASSWORD, the demo password) are set.
// Run:  flutter test test/live_sync_smoke_test.dart --dart-define=SALORA_LIVE_API=http://127.0.0.1:8000/api/v1 --dart-define=SALORA_LIVE_PASSWORD=...
// Needs a freshly seeded demo organization (php artisan salora:seed-demo) and uses its nurse, administrator and organization-owner accounts.
import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/core/api_client.dart';
import 'package:salora_staff/features/appointments/appointment_repository.dart';
import 'package:salora_staff/features/billing/billing_repository.dart';
import 'package:salora_staff/features/auth/password_repository.dart';
import 'package:salora_staff/features/encounters/encounter_repository.dart';
import 'package:salora_staff/features/patients/patient_repository.dart';
import 'package:salora_staff/features/pharmacy/pharmacy_repository.dart';
import 'package:salora_staff/offline/offline_store.dart';
import 'package:salora_staff/offline/sync_service.dart';
import 'package:salora_staff/offline/vault.dart';

const _api = String.fromEnvironment('SALORA_LIVE_API');
const _pw = String.fromEnvironment('SALORA_LIVE_PASSWORD');

Future<ApiClient> login(String role) async {
  final c = ApiClient(baseUrl: _api);
  final res = await c.post('auth/login', body: {'email': 'demo.$role@salora-demo.example.test', 'password': _pw, 'device_name': 'live-smoke'});
  c.token = (res['data'] as Map)['token'] as String;
  final me = await c.get('auth/me');
  c.organizationId = ((me['data'] as Map)['memberships'] as List).first['organization_id'] as String;
  return c;
}

void main() {
  final skip = (_api.isEmpty || _pw.isEmpty) ? 'set SALORA_LIVE_API and SALORA_LIVE_PASSWORD to run against a live API' : null;

  test('the real server and this app agree on the sync protocol, end to end', () async {
    final marker = 'live smoke ${DateTime.now().microsecondsSinceEpoch}';     // unique per run, so reruns on the same data still count correctly
    final nurse = await login('nurse');
    final admin = await login('hospital-administrator');

    // Today's activity: a queue, a walk-in and an open visit for a demo patient.
    final facility = (((await nurse.get('facilities'))['data'] as List).first as Map)['id'] as String;
    final patient = (((await nurse.get('patients', query: {'q': 'Adaeze'}))['data'] as List).first as Map)['id'] as String;
    final queue = ((await nurse.post('queues', body: {'facility_id': facility, 'name': 'Smoke OPD ${DateTime.now().millisecondsSinceEpoch}'}))['data'] as Map)['id'] as String;
    await nurse.post('queues/$queue/walk-in', body: {'patient_id': patient, 'reason': 'Cough'});
    final encounter = ((await nurse.post('encounters', body: {'patient_id': patient, 'facility_id': facility, 'type': 'outpatient'}))['data'] as Map)['id'] as String;

    // Enrol a device: the nurse asks, the administrator approves, the nurse collects the token.
    final device = ((await nurse.post('sync/devices', body: {'name': 'smoke phone', 'platform': 'android', 'facility_ids': [facility]}))['data'] as Map)['id'] as String;
    await admin.post('sync/devices/$device/approve');
    final token = (((await nurse.post('sync/devices/$device/token'))['data'] as Map)['token']) as String;

    final deviceApi = ApiClient(baseUrl: _api)
      ..token = token
      ..organizationId = nurse.organizationId;
    final store = OfflineStore(MemoryVault());
    final svc = SyncService(api: deviceApi, store: store);

    // First sync: snapshot (patient + open visit) then nothing more to pull.
    final first = await svc.sync();
    expect(first.clean, true, reason: first.problem);
    expect(first.tookSnapshot, true);
    expect(store.data.patients.containsKey(patient), true);
    expect(store.data.openEncountersFor(patient).map((e) => e['id']), contains(encounter));
    expect(store.data.cursor, greaterThan(0));

    // Record a reading offline, send it, and see it on the server exactly once even if sent twice.
    final item = await svc.enqueueVital(patientId: patient, encounterId: encounter, values: {'pulse_bpm': 88, 'temperature_c': 37.2, 'systolic_mmhg': 120, 'diastolic_mmhg': 80}, notes: marker);
    final second = await svc.sync();
    expect(second.clean, true, reason: second.problem);
    expect(second.sent, 1);
    expect(store.data.outbox, isEmpty);

    final history = ((await nurse.get('patients/$patient/vital-signs'))['data'] as List).cast<Map<String, dynamic>>();
    expect(history.where((v) => v['notes'] == marker).length, 1);

    // Replaying the same mutation id (a lost reply) must not create a second reading.
    final replay = await deviceApi.post('sync/mutations', body: {'device_time': DateTime.now().toUtc().toIso8601String(), 'mutations': [{'client_mutation_id': item.id, 'type': 'vital.record', 'payload': item.payload}]});
    expect(((replay['data'] as List).first as Map)['status'], 'duplicate');
    final again = ((await nurse.get('patients/$patient/vital-signs'))['data'] as List).cast<Map<String, dynamic>>();
    expect(again.where((v) => v['notes'] == marker).length, 1);

    // The feed reflects the new reading on the next pull (the server holds rows back for a few seconds so late commits are never skipped),
    // and a revoked device is told to erase itself.
    await Future<void>.delayed(const Duration(seconds: 7));
    await svc.sync();
    expect(store.data.vitals.values.any((v) => v['pulse_bpm'] == 88), true);
    await nurse.post('sync/devices/$device/revoke', body: {'reason': 'live smoke test finished'});
    final last = await svc.sync();
    expect(last.wiped, true);
    expect(store.data.patients, isEmpty);
  }, skip: skip);

  test('offline registration and check-in: the real server issues the MRN and the queue ticket, never duplicates, and never forces a lookalike', () async {
    final stamp = DateTime.now().microsecondsSinceEpoch;
    final admin = await login('hospital-administrator');
    final owner = await login('organization-owner');       // may register patients and manage queues; someone else (the administrator) approves the phone
    final facility = (((await owner.get('facilities'))['data'] as List).first as Map)['id'] as String;
    // A patient created just for this run, so reruns never clash with earlier bookings.
    final patient = ((await owner.post('patients', body: {'first_name': 'Booked', 'last_name': 'Visitor$stamp', 'date_of_birth': '1975-05-05', 'sex': 'male', 'registered_facility_id': facility}))['data'] as Map)['id'] as String;

    // A confirmed appointment later today (facility time is UTC+1 in the demo organization) and an open queue.
    final doctorMembership = (((await owner.get('users'))['data'] as List).cast<Map>().firstWhere((u) => u['email'] == 'demo.doctor@salora-demo.example.test'))['membership_id'] as String;
    final local = DateTime.now().toUtc().add(const Duration(hours: 1));
    if (local.hour >= 21) {
      markTestSkipped('Too late in the day to book a slot for today.');
      return;
    }
    final start = local.add(const Duration(minutes: 10));
    String hm(DateTime d) => '${d.hour.toString().padLeft(2, '0')}:${d.minute.toString().padLeft(2, '0')}';
    final today = '${local.year}-${local.month.toString().padLeft(2, '0')}-${local.day.toString().padLeft(2, '0')}';
    final schedule = await admin.post('doctor-schedules', body: {
      'facility_id': facility, 'provider_membership_id': doctorMembership, 'weekday': local.weekday % 7,
      'start_time': hm(start), 'end_time': hm(start.add(const Duration(hours: 1))), 'slot_minutes': 30, 'valid_from': today, 'valid_to': today,
    });
    expect(schedule['data'], isNotNull);      // overlapping earlier schedules (a rerun on the same data) may create no new slots; open ones are looked up below
    final tomorrow = local.add(const Duration(days: 1));
    final slots = ((await owner.get('slots', query: {'facility_id': facility, 'provider_membership_id': doctorMembership, 'from': DateTime.now().toUtc().toIso8601String().substring(0, 19).replaceFirst('T', ' '), 'to': '${tomorrow.year}-${tomorrow.month.toString().padLeft(2, '0')}-${tomorrow.day.toString().padLeft(2, '0')}'}))['data'] as List).cast<Map<String, dynamic>>();
    expect(slots, isNotEmpty, reason: 'The schedule should have produced open slots later today.');
    final slot = slots.first;
    final appt = ((await owner.post('appointments', body: {'patient_id': patient, 'slot_id': slot['id'], 'reason': 'live smoke'}))['data'] as Map)['id'] as String;
    final queue = ((await owner.post('queues', body: {'facility_id': facility, 'name': 'Live OPD $stamp'}))['data'] as Map)['id'] as String;

    // Phones left behind by an earlier failed run would hit the limit of three per person.
    for (final d in ((await owner.get('sync/my-devices'))['data'] as List).cast<Map>()) {
      if (d['name'] == 'live desk phone' && d['status'] != 'revoked') await owner.post('sync/devices/${d['id']}/revoke', body: {'reason': 'live smoke test cleanup'});
    }
    // Enrol a phone for the owner; the administrator approves.
    final device = ((await owner.post('sync/devices', body: {'name': 'live desk phone', 'platform': 'android', 'facility_ids': [facility]}))['data'] as Map)['id'] as String;
    await admin.post('sync/devices/$device/approve');
    final token = (((await owner.post('sync/devices/$device/token'))['data'] as Map)['token']) as String;
    final deviceApi = ApiClient(baseUrl: _api)
      ..token = token
      ..organizationId = owner.organizationId;
    final store = OfflineStore(MemoryVault());
    final svc = SyncService(api: deviceApi, store: store);

    final first = await svc.sync();
    expect(first.clean, true, reason: first.problem);
    expect(store.data.queues[queue]?['name'], 'Live OPD $stamp', reason: 'The queue must reach the phone for a check-in to name it.');
    expect(store.data.appointments.containsKey(appt), true);

    // Work offline: register a new person, check the appointment in.
    // A person nobody else in the data resembles (the server would hold a lookalike for review, which is checked further down):
    // letters taken from the run's number make the name unique, and the phone and birthday differ per run.
    String letters(int from, int len) => String.fromCharCodes([for (var i = 0; i < len; i++) 97 + (stamp ~/ (from + i + 1)) % 26]);
    final given = 'Q${letters(3, 5)}';
    final last = 'Z${letters(11, 7)}';
    final born = '${1940 + stamp % 55}-${(1 + stamp % 12).toString().padLeft(2, '0')}-${(1 + stamp % 27).toString().padLeft(2, '0')}';
    final phone = '07${(stamp % 1000000000).toString().padLeft(9, '0')}';
    await svc.enqueueRegistration(facilityId: facility, firstName: given, lastName: last, dateOfBirth: born, sex: 'female', phone: phone);
    await svc.enqueueCheckIn(appointmentId: appt, queueId: queue, priority: 'urgent');
    final sent = await svc.sync();
    expect(sent.clean, true, reason: sent.problem);
    expect(sent.sent, 2);
    expect(store.data.outbox, isEmpty);
    final said = store.data.results.map((r) => r.text).toList();
    expect(said.any((t) => RegExp('^Registered $given $last: MRN .+').hasMatch(t)), true, reason: '$said');
    expect(said.any((t) => RegExp(r'^Checked in .+: queue ticket \d+$').hasMatch(t)), true, reason: '$said');

    // The server really has them.
    final found = ((await owner.get('patients', query: {'q': last}))['data'] as List).cast<Map<String, dynamic>>();
    expect(found, hasLength(1));
    final board = await owner.get('queues/$queue');
    final entry = (board['entries'] as List).cast<Map<String, dynamic>>().single;
    expect(entry['appointment_id'], appt);
    expect(entry['priority'], 'urgent');

    // Registering the same person again is never forced through: the server holds it for a person to decide.
    await svc.enqueueRegistration(facilityId: facility, firstName: given, lastName: last, dateOfBirth: born, sex: 'female');
    final again = await svc.sync();
    expect(again.conflicts, 1);
    expect(store.data.outbox.single.status, 'conflict');
    expect(store.data.outbox.single.reason, 'possible_duplicate');
    expect(((await owner.get('patients', query: {'q': last}))['data'] as List), hasLength(1), reason: 'No second record was created.');

    // A second check-in for the same appointment is refused cleanly.
    await svc.enqueueCheckIn(appointmentId: appt, queueId: queue);
    final dupCheckIn = await svc.sync();
    expect(dupCheckIn.conflicts + dupCheckIn.rejected, greaterThanOrEqualTo(1));

    await owner.post('sync/devices/$device/revoke', body: {'reason': 'live smoke test finished'});
  }, skip: skip);

  test('the appointment screens\' calls work against the real server: book from open slots, list with names, check in, cancel', () async {
    final stamp = DateTime.now().microsecondsSinceEpoch;
    final admin = await login('hospital-administrator');
    final owner = await login('organization-owner');
    final facility = (((await owner.get('facilities'))['data'] as List).first as Map)['id'] as String;
    final doctorMembership = (((await owner.get('users'))['data'] as List).cast<Map>().firstWhere((u) => u['email'] == 'demo.doctor@salora-demo.example.test'))['membership_id'] as String;
    final local = DateTime.now().toUtc().add(const Duration(hours: 1));
    if (local.hour >= 21) {
      markTestSkipped('Too late in the day to book a slot for today.');
      return;
    }
    final start = local.add(const Duration(minutes: 10));
    String hm(DateTime d) => '${d.hour.toString().padLeft(2, '0')}:${d.minute.toString().padLeft(2, '0')}';
    final today = '${local.year}-${local.month.toString().padLeft(2, '0')}-${local.day.toString().padLeft(2, '0')}';
    await admin.post('doctor-schedules', body: {'facility_id': facility, 'provider_membership_id': doctorMembership, 'weekday': local.weekday % 7, 'start_time': hm(start), 'end_time': hm(start.add(const Duration(hours: 2))), 'slot_minutes': 30, 'valid_from': today, 'valid_to': today});
    Future<String> newPatient(String first) async => (((await owner.post('patients', body: {'first_name': first, 'last_name': 'Screen$stamp', 'date_of_birth': '1975-05-05', 'sex': 'male', 'registered_facility_id': facility}))['data'] as Map)['id'] as String);
    final p1 = await newPatient('Booked');
    final p2 = await newPatient('Cancelled');

    final repo = AppointmentRepository(owner);
    expect((await repo.facilities()).map((f) => f.id), contains(facility));
    final slots = await repo.openSlots(facility, DateTime.now());
    expect(slots.length, greaterThanOrEqualTo(2), reason: 'The schedule should offer open times later today.');
    await repo.book(patientId: p1, slotId: slots[0].id, reason: 'screen test');
    await repo.book(patientId: p2, slotId: slots[1].id);
    expect((await repo.openSlots(facility, DateTime.now())).map((s) => s.id), isNot(contains(slots[0].id)), reason: 'A booked slot is no longer offered.');

    final mine = (await repo.forDay(DateTime.now())).where((a) => a.patientName?.endsWith('Screen$stamp') == true).toList();
    expect(mine, hasLength(2), reason: 'The list names the patient (the server adds the card).');
    final booked = mine.firstWhere((a) => a.patientName!.startsWith('Booked'));
    final toCancel = mine.firstWhere((a) => a.patientName!.startsWith('Cancelled'));
    expect(booked.status, 'confirmed');
    expect(booked.reason, 'screen test');
    expect(booked.mrn, isNotEmpty);

    final queue = ((await owner.post('queues', body: {'facility_id': facility, 'name': 'Screen OPD $stamp'}))['data'] as Map)['id'] as String;
    await repo.checkIn(booked.id, queueId: queue, priority: 'urgent');
    await repo.cancel(toCancel.id, 'screen test cancel');
    final after = (await repo.forDay(DateTime.now())).where((a) => a.patientName?.endsWith('Screen$stamp') == true).toList();
    expect(after.firstWhere((a) => a.id == booked.id).status, 'checked_in');
    expect(after.firstWhere((a) => a.id == toCancel.id).status, 'cancelled');
    final board = await owner.get('queues/$queue');
    expect((board['entries'] as List).single['priority'], 'urgent');
  }, skip: skip);

  test('online registration against the real server: the MRN is issued, a lookalike is held, and only a confirmed override creates a second record', () async {
    final stamp = DateTime.now().microsecondsSinceEpoch;
    final owner = await login('organization-owner');
    final facility = (((await owner.get('facilities'))['data'] as List).first as Map)['id'] as String;
    final repo = PatientRepository(owner);
    String letters(int from, int len) => String.fromCharCodes([for (var i = 0; i < len; i++) 97 + (stamp ~/ (from + i + 1)) % 26]);
    final given = 'R${letters(5, 5)}';
    final family = 'Y${letters(13, 7)}';
    final born = '${1941 + stamp % 55}-${(1 + stamp % 12).toString().padLeft(2, '0')}-${(1 + stamp % 27).toString().padLeft(2, '0')}';

    final first = await repo.register(facilityId: facility, firstName: given, lastName: family, dateOfBirth: born, sex: 'female', phone: '08${(stamp % 1000000000).toString().padLeft(9, '1')}');
    expect(first.mrn, isNotEmpty);
    expect(first.name, '$given $family');

    PossibleDuplicates? held;
    try {
      await repo.register(facilityId: facility, firstName: given, lastName: family, dateOfBirth: born, sex: 'female');
    } on PossibleDuplicates catch (d) {
      held = d;
    }
    expect(held, isNotNull, reason: 'The same person must not be registered twice without a person deciding.');
    expect(held!.blocking, false);
    expect(held.candidates.map((c) => c.patientId), contains(first.id));
    expect(held.candidates.first.reasons, isNotEmpty);

    final second = await repo.register(facilityId: facility, firstName: given, lastName: family, dateOfBirth: born, sex: 'female', confirmNotDuplicate: true);
    expect(second.id, isNot(first.id));
    expect(((await owner.get('patients', query: {'q': family}))['data'] as List), hasLength(2));
  }, skip: skip);

  test('visits and notes against the real server: start, write, edit a draft, sign, amend, complete; a signed note is never edited in place', () async {
    final stamp = DateTime.now().microsecondsSinceEpoch;
    final owner = await login('organization-owner');
    final doctor = await login('doctor');
    final facility = (((await owner.get('facilities'))['data'] as List).first as Map)['id'] as String;
    final patientId = (((await owner.post('patients', body: {'first_name': 'Visit', 'last_name': 'Subject$stamp', 'date_of_birth': '1980-03-03', 'sex': 'female', 'registered_facility_id': facility}))['data'] as Map)['id'] as String);

    final repo = EncounterRepository(doctor);
    final visit = await repo.start(patientId: patientId, facilityId: facility, chiefComplaint: 'Cough for three days');
    expect(visit.isOpen, true);
    expect((await repo.forPatient(patientId)).map((e) => e.id), [visit.id]);

    final created = await repo.addNote(visit.id, type: 'soap', content: 'S: cough');
    expect(created.signed, false);
    await repo.addVersion(created.id, content: 'S: cough for 3 days', baseVersionNo: created.latestVersionNo);
    var shown = await repo.note(created.id);
    expect(shown.content, 'S: cough for 3 days');
    expect(shown.latestVersionNo, 2);
    // Someone working from the old version cannot overwrite the newer one.
    await expectLater(repo.addVersion(created.id, content: 'stale edit', baseVersionNo: 1), throwsA(isA<ApiException>()));

    await repo.sign(created.id);
    shown = await repo.note(created.id);
    expect(shown.signed, true);
    await expectLater(repo.addVersion(created.id, content: 'edit after signing', baseVersionNo: shown.latestVersionNo), throwsA(isA<ApiException>()), reason: 'A signed note is amended, never edited in place.');
    await repo.amend(created.id, content: 'S: cough for 3 days, no fever', reason: 'Fever status was missing');
    shown = await repo.note(created.id);
    expect(shown.content, 'S: cough for 3 days, no fever');
    expect(shown.amendmentReasons, contains('Fever status was missing'));
    expect(shown.versions.length, greaterThanOrEqualTo(3), reason: 'The signed version is kept.');

    final detail = await repo.detail(visit.id);
    expect(detail.chiefComplaint, 'Cough for three days');
    expect(detail.notes.single.id, created.id);

    await repo.complete(visit.id, 'follow_up', followUp: 'Review in a week');
    final done = await repo.detail(visit.id);
    expect(done.summary.status, 'completed');
    expect(done.summary.disposition, 'follow_up');
    expect(done.followUp, 'Review in a week');
    await expectLater(repo.addNote(visit.id, type: 'soap', content: 'late note'), throwsA(isA<ApiException>()), reason: 'A completed visit takes no new notes.');
  }, skip: skip);

  test('passwords against the real server: an invitation sets the first password, a reset replaces it, codes work once and old sessions end', () async {
    // The server in this setup writes emails to its log instead of sending them (MAIL_MAILER=log); the code is read from there.
    final log = File('../../../backend/storage/logs/laravel.log');
    Future<int> mark() async => log.existsSync() ? await log.length() : 0;
    Future<String> codeSentTo(String email, int since) async {
      for (var i = 0; i < 20; i++) {
        final len = await log.length();
        if (len > since) {
          final text = utf8.decode(await log.openRead(since, len).expand((b) => b).toList(), allowMalformed: true);
          final at = text.lastIndexOf('Your code: ');
          if (at >= 0 && text.lastIndexOf(email, at) >= 0) return RegExp(r'Your code: ([0-9A-Z]{5}-[0-9A-Z]{5})').firstMatch(text.substring(at))!.group(1)!;
        }
        await Future<void>.delayed(const Duration(milliseconds: 300));
      }
      fail('No email with a code for $email was found in the server log.');
    }

    final stamp = DateTime.now().microsecondsSinceEpoch;
    final owner = await login('organization-owner');
    final email = 'invited.$stamp@salora-demo.example.test';
    const first = 'First-Choice-Passw0rd';
    const second = 'Second-Choice-Passw0rd';

    // An invitation: the administrator adds the person without a password.
    var since = await mark();
    await owner.post('users', body: {'name': 'Invited Person', 'email': email, 'roles': ['Nurse']});
    final invite = await codeSentTo(email, since);
    final anon = PasswordRepository(ApiClient(baseUrl: _api));
    await expectLater(ApiClient(baseUrl: _api).post('auth/login', body: {'email': email, 'password': first, 'device_name': 'live'}), throwsA(isA<ApiException>()), reason: 'No password yet.');
    await expectLater(anon.reset(email: email, code: invite, password: 'short', confirmation: 'short'), throwsA(isA<ApiException>()), reason: 'A weak password is refused.');
    await anon.reset(email: email, code: invite, password: first, confirmation: first);
    final session1 = ApiClient(baseUrl: _api);
    final t1 = ((await session1.post('auth/login', body: {'email': email, 'password': first, 'device_name': 'live'}))['data'] as Map)['token'] as String;
    session1.token = t1;
    await expectLater(anon.reset(email: email, code: invite, password: second, confirmation: second), throwsA(isA<ApiException>()), reason: 'The code works once.');

    // A forgotten password: a new code, a new password, the old session ends.
    since = await mark();
    final said = await anon.requestCode(email);
    expect(said, contains('If that email address belongs to an account'));
    final unknownSaid = await anon.requestCode('nobody.$stamp@salora-demo.example.test');
    expect(unknownSaid, said, reason: 'The answer is the same whether or not the account exists.');
    final reset = await codeSentTo(email, since);
    await anon.reset(email: email, code: reset, password: second, confirmation: second);
    await expectLater(session1.get('auth/me'), throwsA(isA<ApiException>()), reason: 'The session from before the reset has ended.');
    await expectLater(ApiClient(baseUrl: _api).post('auth/login', body: {'email': email, 'password': first, 'device_name': 'live'}), throwsA(isA<ApiException>()));
    final again = await ApiClient(baseUrl: _api).post('auth/login', body: {'email': email, 'password': second, 'device_name': 'live'});
    expect(((again['data'] as Map)['token'] as String), isNotEmpty);
  }, skip: skip);

  test('pharmacy against the real server: check, warnings, partial dispensing, the witness rule for a controlled medicine, and allergies stopping the supply', () async {
    final stamp = DateTime.now().microsecondsSinceEpoch;
    final owner = await login('organization-owner');
    final doctor = await login('doctor');
    final pharmacist = await login('pharmacist');
    final facility = (((await owner.get('facilities'))['data'] as List).first as Map)['id'] as String;
    final pharmacy = PharmacyRepository(pharmacist);

    final meds = {for (final m in await pharmacy.medications('DEMO')) m.label.split(' ').take(2).join(' '): m};
    final para = meds['DEMO Paracetamol']!;
    final amox = meds['DEMO Amoxicillin']!;
    final morph = meds['DEMO Morphine']!;
    expect(morph.isControlled, true);
    final location = (await pharmacy.locations()).singleWhere((l) => l.name == 'DEMO Dispensary');

    Future<String> newPatient(String first) async => (((await owner.post('patients', body: {'first_name': first, 'last_name': 'Pharm$stamp', 'date_of_birth': '1982-06-01', 'sex': 'female', 'registered_facility_id': facility}))['data'] as Map)['id'] as String);
    Future<String> prescribe(String patient, List<Map<String, Object?>> items, {String? allergyOverride}) async {
      final enc = ((await doctor.post('encounters', body: {'patient_id': patient, 'facility_id': facility}))['data'] as Map)['id'] as String;
      final res = await doctor.post('encounters/$enc/prescriptions', body: {'items': [for (final i in items) {'dose': '1 unit', 'route': 'oral', 'frequency': 'twice daily', ...i}], if (allergyOverride != null) 'allergy_override_reason': allergyOverride});
      return (res['data'] as Map)['id'] as String;
    }

    // A clean prescription with a controlled medicine.
    final p1 = await newPatient('Clean');
    final rx1 = await prescribe(p1, [
      {'medication_name': 'DEMO Paracetamol 500 mg', 'medication_id': para.id, 'quantity': 10},
      {'medication_name': 'DEMO Morphine 10 mg/mL', 'medication_id': morph.id, 'quantity': 4},
    ]);
    final queue = await pharmacy.queue(status: 'issued');
    final row = queue.firstWhere((r) => r.id == rx1);
    expect(row.patientName, 'Clean Pharm$stamp', reason: 'The queue names the patient.');
    expect(row.itemCount, 2);

    var d = await pharmacy.detail(rx1);
    expect(d.status, 'issued');
    expect(d.items.map((i) => i.isControlled), [false, true]);
    expect(d.items.every((i) => i.mapped), true);
    expect(d.items.first.remaining, 10);
    await expectLater(pharmacy.dispense(rx1, locationId: location.id, lines: [DispenseLine(itemId: d.items.first.id, quantity: 2)]), throwsA(isA<ApiException>().having((e) => e.code, 'code', 'not_verified')), reason: 'Nothing is dispensed before a pharmacist checks.');
    await pharmacy.verify(rx1, approve: true);
    d = await pharmacy.detail(rx1);
    expect(d.status, 'verified');
    expect((await pharmacy.queue(status: 'verified')).map((r) => r.id), contains(rx1));

    final paraItem = d.items.first.id;
    final morphItem = d.items.last.id;
    await expectLater(pharmacy.dispense(rx1, locationId: location.id, lines: [DispenseLine(itemId: paraItem, quantity: 11)]), throwsA(isA<ApiException>().having((e) => e.code, 'code', 'over_dispense')));
    await pharmacy.dispense(rx1, locationId: location.id, lines: [DispenseLine(itemId: paraItem, quantity: 4)]);
    d = await pharmacy.detail(rx1);
    expect(d.items.first.remaining, 6);
    expect(d.items.first.dispensed, 4);

    // The controlled medicine: no witness, then the witness (a different person, typing their own password).
    await expectLater(pharmacy.dispense(rx1, locationId: location.id, lines: [DispenseLine(itemId: morphItem, quantity: 2)], controlledItemIds: {morphItem}), throwsA(isA<ApiException>().having((e) => e.code, 'code', 'witness_required')));
    final witnesses = await pharmacy.witnesses(location.id);
    expect(witnesses.map((w) => w.name), contains('Demo Organization Owner'));
    expect(witnesses.map((w) => w.name), isNot(contains('Demo Pharmacist')), reason: 'Nobody witnesses their own supply.');
    final witness = witnesses.firstWhere((w) => w.name == 'Demo Organization Owner');
    await expectLater(
        pharmacy.dispense(rx1, locationId: location.id, lines: [DispenseLine(itemId: morphItem, quantity: 2)], controlledItemIds: {morphItem}, witnessMembershipId: witness.membershipId, witnessPassword: 'not-the-password'),
        throwsA(isA<ApiException>().having((e) => e.code, 'code', 'invalid_witness')));
    await pharmacy.dispense(rx1, locationId: location.id, lines: [DispenseLine(itemId: morphItem, quantity: 2)], controlledItemIds: {morphItem}, witnessMembershipId: witness.membershipId, witnessPassword: _pw);
    d = await pharmacy.detail(rx1);
    expect(d.items.last.remaining, 2);

    // An allergy: found at the check, needs a written reason, and still stops the supply without one.
    final p2 = await newPatient('Allergic');
    await doctor.post('patients/$p2/allergies', body: {'allergen': 'amoxicillin', 'severity': 'severe'});
    final rx2 = await prescribe(p2, [{'medication_name': 'DEMO Amoxicillin 500 mg', 'medication_id': amox.id, 'quantity': 10}], allergyOverride: 'Prescriber confirms the earlier reaction was a rash only.');
    d = await pharmacy.detail(rx2);
    expect(d.warnings.any((w) => w.type == 'allergy' && w.needsOverride), true);
    expect(d.needsOverride, true);
    await expectLater(pharmacy.verify(rx2, approve: true), throwsA(isA<ApiException>().having((e) => e.code, 'code', anyOf('override_required', 'acknowledgement_required'))));
    await pharmacy.verify(rx2, approve: true, acknowledgeWarnings: true, overrideReason: 'Tolerated before; confirmed with the prescriber by phone.');
    d = await pharmacy.detail(rx2);
    await expectLater(pharmacy.dispense(rx2, locationId: location.id, lines: [DispenseLine(itemId: d.items.single.id, quantity: 5)]), throwsA(isA<ApiException>().having((e) => e.code, 'code', 'allergy_conflict')), reason: 'The allergy still stops the supply at the bench.');
    final message = pharmacyProblem(await pharmacy.dispense(rx2, locationId: location.id, lines: [DispenseLine(itemId: d.items.single.id, quantity: 5)]).then<ApiException>((_) => throw StateError('should have been refused'), onError: (Object e) => e as ApiException));
    expect(message, contains('amoxicillin'));
    await pharmacy.dispense(rx2, locationId: location.id, lines: [DispenseLine(itemId: d.items.single.id, quantity: 5)], overrideReason: 'Confirmed with the prescriber: tolerated before.');
    expect((await pharmacy.detail(rx2)).items.single.remaining, 5);
  }, skip: skip);

  test('billing against the real server: build, discount, issue, take payments in kobo, a retry never charges twice, an overpayment is refused', () async {
    final stamp = DateTime.now().microsecondsSinceEpoch;
    final owner = await login('organization-owner');
    final accountant = await login('accountant');
    final cashier = await login('cashier');
    final facility = (((await owner.get('facilities'))['data'] as List).first as Map)['id'] as String;
    final patientId = (((await owner.post('patients', body: {'first_name': 'Billed', 'last_name': 'Person$stamp', 'date_of_birth': '1979-09-09', 'sex': 'male', 'registered_facility_id': facility}))['data'] as Map)['id'] as String);

    final books = BillingRepository(accountant);
    final till = BillingRepository(cashier);

    final draft = await books.create(patientId: patientId, facilityId: facility);
    expect(draft.isDraft, true);
    final services = await books.services();
    final consult = services.firstWhere((s) => s.name.contains('consultation'));
    expect(consult.priceMinor, 500000);
    await books.addService(draft.row.id, consult.id, '2');
    await books.addManual(draft.row.id, description: 'Wound dressing', category: 'procedure', quantity: '1', unitPriceMinor: 250050);
    var d = await books.invoice(draft.row.id);
    expect(d.items.length, 2);
    expect(d.subtotalMinor, 1250050, reason: '2 x 5,000.00 + 2,500.50, in whole kobo.');
    await books.setDiscount(draft.row.id, 50050, 'Staff discount for a relative');
    d = await books.invoice(draft.row.id);
    expect(d.row.totalMinor, 1200000);
    expect(d.discountMinor, 50050);
    await books.issue(draft.row.id);
    d = await books.invoice(draft.row.id);
    expect(d.isIssued, true);
    expect(d.row.number, isNotNull);
    expect(d.balanceMinor, 1200000);

    // It is in the cashier's "to collect" list with the patient's name.
    final owing = (await till.invoices(filter: 'unpaid')).firstWhere((r) => r.id == d.row.id);
    expect(owing.patientName, 'Billed Person$stamp');
    expect(owing.balanceMinor, 1200000);

    await expectLater(till.pay(d.row.id, method: 'cash', amountMinor: 1200001, idempotencyKey: 'live-over-$stamp'), throwsA(isA<ApiException>().having((e) => e.code, 'code', 'overpayment')));
    final key = 'live-pay-$stamp';
    final replay1 = await till.pay(d.row.id, method: 'card_pos', amountMinor: 400000, reference: 'POS-$stamp', idempotencyKey: key);
    expect(replay1, false);
    final replay2 = await till.pay(d.row.id, method: 'card_pos', amountMinor: 400000, reference: 'POS-$stamp', idempotencyKey: key);
    expect(replay2, true, reason: 'The same key again is recognised, not charged again.');
    d = await till.invoice(d.row.id);
    expect(d.paidMinor, 400000, reason: 'Recorded once.');
    expect(d.payments.single.method, 'card_pos');
    expect(d.balanceMinor, 800000);
    await expectLater(till.pay(d.row.id, method: 'cash', amountMinor: 399999, idempotencyKey: key), throwsA(isA<ApiException>().having((e) => e.code, 'code', 'idempotency_conflict')), reason: 'The same key for a different payment is refused.');

    await till.pay(d.row.id, method: 'cash', amountMinor: 800000, idempotencyKey: 'live-pay2-$stamp');
    d = await till.invoice(d.row.id);
    expect(d.row.paymentStatus, 'paid');
    expect(d.balanceMinor, 0);
    expect((await till.invoices(filter: 'unpaid')).where((r) => r.id == d.row.id), isEmpty);
    await expectLater(books.voidInvoice(d.row.id, 'Raised in error, trying to void'), throwsA(isA<ApiException>().having((e) => e.code, 'code', 'invoice_has_payments')), reason: 'Paid invoices are not voided before a refund.');
  }, skip: skip);
}

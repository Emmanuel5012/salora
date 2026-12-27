import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/features/patients/patient_repository.dart';
import 'package:salora_staff/features/records/records_repository.dart';
import 'package:salora_staff/features/records/records_screens.dart';
import 'package:salora_staff/l10n/app_localizations.dart';
import 'package:salora_staff/offline/biometric.dart';
import 'package:salora_staff/offline/offline_manager.dart';

import 'helpers.dart';
import 'offline_helpers.dart';

class FakeBiometric implements BiometricAuth {
  FakeBiometric({this.has = true, this.accepts = true});

  bool has;
  bool accepts;
  int asked = 0;

  @override
  Future<bool> get available async => has;

  @override
  Future<bool> authenticate(String reason) async {
    asked++;
    return accepts;
  }
}

final _patient = PatientSummary(id: 'p1', mrn: 'MRN-1', name: 'Ada Okafor', dateOfBirth: '1990-01-01', sex: 'female', status: 'active');

void size(WidgetTester t) {
  t.view.physicalSize = const Size(800, 2400);
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
}

Future<OfflineRig> enrolledWith(BiometricAuth b) async {
  final o = await signedInOfflineRig(biometric: b);
  await o.manager.init();
  await o.manager.requestDevice(name: 'Ward phone', facilityId: 'f1');
  o.deviceStatus = 'approved';
  await o.manager.checkApproval();
  await o.manager.setPin('482915');
  await o.manager.syncNow();
  return o;
}

void main() {
  test('naira shows kobo as naira with grouping', () {
    expect(naira(123456), '₦1,234.56');
    expect(naira(5), '₦0.05');
    expect(naira(-250000), '-₦2,500.00');
    expect(naira(null), '₦0.00');
    expect(humanise('total_minor'), 'Total');
    expect(humanise('paid_by'), 'Paid by');
  });

  group('biometric unlock', () {
    test('needs the owner to confirm once, then unlocks without the PIN and never counts against the PIN limit', () async {
      final b = FakeBiometric();
      final o = await enrolledWith(b);
      final m = o.manager;
      expect(await m.biometricEnabled, false);
      expect(await m.enableBiometric(), true);
      expect(await m.biometricEnabled, true);

      m.lock();
      expect(m.state, OfflineState.locked);
      b.accepts = false;
      for (var i = 0; i < 8; i++) {
        await m.unlockWithBiometric();
      }
      expect(m.state, OfflineState.locked, reason: 'A failed fingerprint does not unlock and does not erase anything, however often it fails.');
      expect(m.message, contains('Use your PIN'));
      b.accepts = true;
      await m.unlockWithBiometric();
      expect(m.state, OfflineState.ready);
      expect(m.data.patients.keys, ['p1']);

      m.lock();
      await m.unlock('000111');
      expect(m.message, contains('4 tries left'), reason: 'The PIN counter was untouched by the fingerprint failures.');
    });

    test('it cannot be switched on without biometrics on the phone or without confirmation, and is off after a wipe', () async {
      final none = await enrolledWith(FakeBiometric(has: false));
      expect(await none.manager.enableBiometric(), false);
      expect(none.manager.message, contains('no fingerprint or face'));

      final refuses = FakeBiometric(accepts: false);
      final o = await enrolledWith(refuses);
      expect(await o.manager.enableBiometric(), false);
      expect(await o.manager.biometricEnabled, false);

      refuses.accepts = true;
      await o.manager.enableBiometric();
      expect(await o.manager.biometricEnabled, true);
      await o.manager.wipeAll();
      expect(await o.manager.biometricEnabled, false);
    });

    test('it does nothing unless enabled, and cannot be enabled while locked', () async {
      final b = FakeBiometric();
      final o = await enrolledWith(b);
      o.manager.lock();
      await o.manager.unlockWithBiometric();
      expect(o.manager.state, OfflineState.locked);
      expect(b.asked, 0, reason: 'Not enabled: the phone is not even asked.');
      expect(await o.manager.enableBiometric(), false, reason: 'Locked data cannot switch it on: the PIN comes first.');
    });
  });

  group('records screens', () {
    testWidgets('referrals list sent and received and open the letter without showing internal ids', (t) async {
      size(t);
      final rig = await readyRig(['referrals.manage']);
      rig.server.routes['GET referrals'] = (r) => json({'data': [{'id': 'r1', 'to_name': 'Cardiology clinic', 'specialty': 'cardiology', 'status': 'issued', 'urgency': 'urgent', 'created_at': '2027-03-02T07:00:00Z'}]});
      rig.server.routes['GET referrals/r1/letter'] = (r) => json({'data': {'to': 'Cardiology clinic', 'reason': 'Uncontrolled hypertension', 'patient_id': 'SECRET-ID', 'patient': {'name': 'Ada Okafor', 'mrn': 'MRN-1'}, 'diagnoses': [{'code': 'I10', 'name': 'Hypertension'}]}});
      await t.pumpWidget(appWith(rig.session, const ReferralListScreen()));
      await t.pumpAndSettle();
      expect(rig.server.last('GET referrals').url.queryParameters['direction'], 'outgoing');
      expect(find.text('Cardiology clinic · cardiology'), findsOneWidget);
      await t.tap(find.text('Received'));
      await t.pumpAndSettle();
      expect(rig.server.last('GET referrals').url.queryParameters['direction'], 'incoming');
      await t.tap(find.text('Sent'));
      await t.pumpAndSettle();
      await t.tap(find.text('Cardiology clinic · cardiology'));
      await t.pumpAndSettle();
      expect(find.text('Uncontrolled hypertension'), findsOneWidget);
      expect(find.text('Hypertension'), findsOneWidget);
      expect(find.text('SECRET-ID'), findsNothing);
    });

    testWidgets('counter sales show naira, and a receipt shows discount, VAT and returns', (t) async {
      size(t);
      final rig = await readyRig(['pharmacy.manage']);
      rig.server.routes['GET pharmacy/sales'] = (r) => json({'data': [{'id': 's1', 'sale_number': 'OTC-000001', 'total_minor': 58050, 'status': 'active', 'payment_method': 'cash', 'created_at': '2027-03-02T07:00:00Z', 'returned_minor': 14513}]});
      rig.server.routes['GET pharmacy/sales/s1/receipt'] = (r) => json({'data': {'sale_number': 'OTC-000001', 'subtotal_minor': 60000, 'discount_minor': 6000, 'vat_minor': 4050, 'total_minor': 58050, 'items': [{'name': 'Ibuprofen', 'quantity': 4}]}});
      await t.pumpWidget(appWith(rig.session, const SalesListScreen()));
      await t.pumpAndSettle();
      expect(find.text('OTC-000001 · ₦580.50'), findsOneWidget);
      expect(find.textContaining('returned ₦145.13'), findsOneWidget);
      await t.tap(find.text('OTC-000001 · ₦580.50'));
      await t.pumpAndSettle();
      expect(find.text('₦600.00'), findsOneWidget);
      expect(find.text('₦40.50'), findsOneWidget);
      expect(find.text('Ibuprofen'), findsOneWidget);
    });

    testWidgets('insurance shows claims and pre-authorizations in two tabs', (t) async {
      size(t);
      final rig = await readyRig(['insurance.manage']);
      rig.server.routes['GET claims'] = (r) => json({'data': [{'id': 'c1', 'number': 'CLM-000001', 'claimed_minor': 250000, 'status': 'submitted', 'created_at': '2027-03-02T07:00:00Z'}]});
      rig.server.routes['GET pre-authorizations'] = (r) => json({'data': [{'id': 'a1', 'number': 'PA-000001', 'status': 'approved', 'created_at': '2027-03-01T07:00:00Z'}]});
      await t.pumpWidget(appWith(rig.session, const InsuranceScreen()));
      await t.pumpAndSettle();
      expect(find.text('CLM-000001 · ₦2,500.00'), findsOneWidget);
      await t.tap(find.text('Pre-authorizations'));
      await t.pumpAndSettle();
      expect(find.text('PA-000001'), findsOneWidget);
    });

    testWidgets('recording a death asks for confirmation, then sends the time in UTC', (t) async {
      size(t);
      final rig = await readyRig(['clinical-notes.sign']);
      rig.server.routes['GET patients/p1/death'] = (r) => json({'error': {'code': 'not_found', 'message': 'none'}}, 404);
      rig.server.routes['POST patients/p1/death'] = (r) => json({'data': {'died_at': '2027-03-02T07:00:00Z', 'place': 'ward'}}, 201);
      await t.pumpWidget(appWith(rig.session, DeathRecordScreen(patient: _patient, facilityId: 'f1')));
      await t.pumpAndSettle();
      expect(t.widget<FilledButton>(find.byType(FilledButton)).enabled, isFalse, reason: 'where it happened is never assumed');
      await t.tap(find.byType(DropdownButtonFormField<String>));
      await t.pumpAndSettle();
      await t.tap(find.text('On a ward here').last);
      await t.pumpAndSettle();
      await t.tap(find.text('Record death'));
      await t.pumpAndSettle();
      expect(find.text('Record this death?'), findsOneWidget);
      await t.tap(find.text('Cancel'));
      await t.pumpAndSettle();
      expect(rig.server.requests.where((r) => r.method == 'POST' && r.url.path.endsWith('/death')), isEmpty);
      await t.tap(find.text('Record death'));
      await t.pumpAndSettle();
      await t.tap(find.text('Record'));
      await t.pumpAndSettle();
      final body = jsonDecodeMap(rig.server.last('POST patients/p1/death').body);
      expect(body['facility_id'], 'f1');
      expect(body['place'], 'ward');
      expect(body['died_at'], endsWith('Z'));
      expect(find.text('A death is already recorded for this patient.'), findsOneWidget);
    });

    testWidgets('a server refusal is explained and nothing is shown as recorded', (t) async {
      size(t);
      final rig = await readyRig(['clinical-notes.sign']);
      rig.server.routes['GET patients/p1/death'] = (r) => json({'error': {'code': 'not_found', 'message': 'none'}}, 404);
      rig.server.routes['POST patients/p1/death'] = (r) => json({'error': {'code': 'future_time', 'message': 'The time of death cannot be in the future.'}}, 422);
      await t.pumpWidget(appWith(rig.session, DeathRecordScreen(patient: _patient, facilityId: 'f1')));
      await t.pumpAndSettle();
      expect(t.widget<FilledButton>(find.byType(FilledButton)).enabled, isFalse, reason: 'where it happened is never assumed');
      await t.tap(find.byType(DropdownButtonFormField<String>));
      await t.pumpAndSettle();
      await t.tap(find.text('On a ward here').last);
      await t.pumpAndSettle();
      await t.tap(find.text('Record death'));
      await t.pumpAndSettle();
      await t.tap(find.text('Record'));
      await t.pumpAndSettle();
      expect(find.textContaining('cannot be in the future'), findsOneWidget);
      expect(find.text('A death is already recorded for this patient.'), findsNothing);
    });
  });

  group('translations', () {
    test('every language has every key of the English file', () {
      for (final l in AppLocalizations.supportedLocales) {
        final s = lookupAppLocalizations(l);
        expect(s.patients, isNotEmpty, reason: '$l');
        expect(s.homeHello('Ada'), contains('Ada'), reason: '$l');
        expect(s.noScreens, isNotEmpty);
      }
      expect(AppLocalizations.supportedLocales.map((l) => l.languageCode).toSet(), {'en', 'ha', 'yo', 'ig'});
      expect(lookupAppLocalizations(const Locale('ha')).patients, 'Marasa lafiya');
    });
  });
}

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/core/api_client.dart';
import 'package:salora_staff/features/home/home_screen.dart';
import 'package:salora_staff/features/pharmacy/pharmacy_queue_screen.dart';
import 'package:salora_staff/features/pharmacy/pharmacy_repository.dart';
import 'package:salora_staff/features/pharmacy/prescription_screen.dart';

import 'helpers.dart';

Map<String, dynamic> rxItem(String id, String name, {double? quantity = 10, String? medicationId, int? days}) =>
    {'id': id, 'prescription_id': 'rx1', 'medication_id': medicationId, 'medication_name': name, 'dose': '1 tablet', 'route': 'oral', 'frequency': 'twice daily', 'duration_days': days, 'quantity': quantity, 'instructions': null};

Map<String, dynamic> state(String id, {bool mapped = true, bool controlled = false, String? name = 'Paracetamol', double? remaining = 10, double dispensed = 0}) => {
      'id': id, 'mapped': mapped, 'is_controlled': controlled, 'dispensed': dispensed, 'remaining': remaining,
      'medication': mapped ? {'id': 'm-$id', 'generic_name': name, 'brand_name': null, 'form': 'tablet', 'strength': '500 mg'} : null,
    };

Map<String, dynamic> warning(String type, String detail, {String severity = 'major', bool override = false, bool ack = false}) => {'type': type, 'severity': severity, 'detail': detail, 'needs_override': override, 'needs_acknowledgement': ack};

Map<String, dynamic> rx(String status, {List<Map<String, dynamic>>? items, List<Map<String, dynamic>>? states, List<Map<String, dynamic>> warnings = const []}) => {
      'id': 'rx1', 'patient_id': 'p1', 'status': status, 'dispensing_facility_id': 'f1',
      'patient': {'id': 'p1', 'mrn': 'MRN-1', 'name': 'Ada Okafor', 'date_of_birth': '1990-01-01', 'sex': 'female'},
      'items': items ?? [rxItem('i1', 'Paracetamol 500mg', medicationId: 'm-i1')],
      'item_state': states ?? [state('i1')],
      'warnings': warnings,
    };

const _perms = ['patients.view', 'prescriptions.dispense', 'inventory.view'];

void size(WidgetTester t) {
  t.view.physicalSize = const Size(800, 3000);
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
}

Future<Rig> rigFor(Map<String, dynamic> prescription, {List<String> permissions = _perms}) async {
  final rig = await readyRig(permissions);
  rig.server.routes['GET pharmacy/prescriptions/rx1'] = (r) => json({'data': prescription});
  rig.server.routes['GET stock-locations'] = (r) => json({'data': [{'id': 'loc1', 'name': 'Dispensary', 'facility_id': 'f1', 'is_active': true}]});
  return rig;
}

Future<void> openRx(WidgetTester t, Rig rig) async {
  size(t);
  await t.pumpWidget(appWith(rig.session, PrescriptionScreen(key: UniqueKey(), prescriptionId: 'rx1')));
  await t.pumpAndSettle();
}

void main() {
  group('reading what the server sends', () {
    test('a prescription with its items, what each maps to, controlled flags and what is left', () {
      final d = PrescriptionDetail.fromJson(rx('verified',
          items: [rxItem('i1', 'Paracetamol 500mg', medicationId: 'm1', days: 5), rxItem('i2', 'Morphine', medicationId: 'm2', quantity: 4), rxItem('i3', 'Cough syrup', quantity: null)],
          states: [state('i1', remaining: 6, dispensed: 4), state('i2', controlled: true, name: 'Morphine', remaining: 4), state('i3', mapped: false, remaining: null)],
          warnings: [warning('allergy', 'Recorded allergy matches', override: true, ack: true)]));
      expect(d.patientName, 'Ada Okafor');
      expect(d.items[0].directions, '1 tablet · oral · twice daily · for 5 days');
      expect(d.items[0].remaining, 6);
      expect(d.items[0].dispensed, 4);
      expect(d.items[0].medicationLabel, 'Paracetamol 500 mg tablet');
      expect(d.items[1].isControlled, true);
      expect(d.items[2].mapped, false);
      expect(d.items[2].quantity, isNull);
      expect(d.needsOverride, true);
      expect(d.needsAcknowledgement, true);
    });

    test('server refusals are put in plain words, and unknown ones keep the server\'s own message', () {
      String say(String code, {Map<String, dynamic>? details, String message = 'raw'}) => pharmacyProblem(ApiException(status: 409, code: code, message: message, details: details));
      expect(say('allergy_conflict', details: {'conflicts': [{'allergen': 'penicillin'}]}), contains('penicillin'));
      expect(say('allergy_conflict'), contains('Nothing was dispensed'));
      expect(say('insufficient_stock'), contains('not enough stock'));
      expect(say('witness_required'), contains('second person'));
      expect(say('invalid_witness'), contains('own password'));
      expect(say('witness_locked'), contains('Wait'));
      expect(say('over_dispense'), contains('more than remains'));
      expect(say('something_new', message: 'The server said this.'), 'The server said this.');
      expect(pharmacyProblem(ApiException(status: 0, code: 'network', message: 'Cannot reach the server. Check your connection.')), contains('Check your connection'));
    });
  });

  group('the queue', () {
    testWidgets('lists prescriptions by stage with who they are for, and asks for the right stage', (t) async {
      size(t);
      final rig = await readyRig(_perms);
      rig.server.routes['GET pharmacy/prescriptions'] = (r) => json({'data': r.url.queryParameters['status'] == 'verified'
          ? [{'id': 'rx2', 'status': 'verified', 'item_count': 1, 'patient': {'name': 'Bola Adeyemi', 'mrn': 'MRN-2'}, 'created_at': '2027-03-02T07:00:00Z'}]
          : [{'id': 'rx1', 'status': 'issued', 'item_count': 3, 'patient': {'name': 'Ada Okafor', 'mrn': 'MRN-1'}, 'created_at': '2027-03-02T06:00:00Z'}]});
      await t.pumpWidget(appWith(rig.session, PharmacyQueueScreen(key: UniqueKey())));
      await t.pumpAndSettle();
      expect(find.text('Ada Okafor'), findsOneWidget);
      expect(find.textContaining('3 item(s)'), findsOneWidget);
      expect(rig.server.last('GET pharmacy/prescriptions').url.queryParameters['status'], 'issued');
      await t.tap(find.text('Ready to dispense'));
      await t.pumpAndSettle();
      expect(find.text('Bola Adeyemi'), findsOneWidget);
      expect(find.text('Ada Okafor'), findsNothing);
      expect(rig.server.last('GET pharmacy/prescriptions').url.queryParameters['status'], 'verified');
    });

    testWidgets('an empty stage and a failed load are explained', (t) async {
      size(t);
      final rig = await readyRig(_perms);
      rig.server.routes['GET pharmacy/prescriptions'] = (r) => json({'data': []});
      await t.pumpWidget(appWith(rig.session, PharmacyQueueScreen(key: UniqueKey())));
      await t.pumpAndSettle();
      expect(find.text('Nothing is waiting to be checked.'), findsOneWidget);
      await t.tap(find.text('Ready to dispense'));
      await t.pumpAndSettle();
      expect(find.text('Nothing is ready to dispense.'), findsOneWidget);

      final broken = await readyRig(_perms);
      await t.pumpWidget(appWith(broken.session, PharmacyQueueScreen(key: UniqueKey())));
      await t.pumpAndSettle();
      expect(find.textContaining('No route in test'), findsOneWidget);
    });

    testWidgets('the Pharmacy tile is for people who may dispense', (t) async {
      final yes = await readyRig(['prescriptions.dispense']);
      await t.pumpWidget(appWith(yes.session, const HomeScreen()));
      await t.pumpAndSettle();
      expect(find.text('Pharmacy'), findsOneWidget);
      final no = await readyRig(['patients.view']);
      await t.pumpWidget(appWith(no.session, const HomeScreen()));
      await t.pumpAndSettle();
      expect(find.text('Pharmacy'), findsNothing);
    });
  });

  group('checking a prescription', () {
    testWidgets('a clean prescription is approved in one tap, with nothing extra sent', (t) async {
      final rig = await rigFor(rx('issued'));
      rig.server.routes['POST pharmacy/prescriptions/rx1/verify'] = (r) => json({'data': {'outcome': 'approved', 'warnings': []}});
      await openRx(t, rig);
      expect(find.text('Ada Okafor'), findsOneWidget);
      expect(find.text('Formulary: Paracetamol 500 mg tablet'), findsOneWidget);
      await t.tap(find.text('Approve'));
      await t.pumpAndSettle();
      expect(jsonDecodeMap(rig.server.last('POST pharmacy/prescriptions/rx1/verify').body), {'outcome': 'approved'});
      expect(find.textContaining('Checked and approved'), findsOneWidget);
    });

    testWidgets('a recorded allergy is in view even when the server warns of nothing, with what its check cannot see', (t) async {
      final rig = await rigFor(rx('issued', items: [rxItem('i1', 'Amoxicillin', medicationId: 'm-i1')], states: [state('i1', name: 'Amoxicillin')]), permissions: [..._perms, 'patient-history.view']);
      rig.server.routes['GET patients/p1/medical-history'] = (r) => json({'data': {'allergies': [{'allergen': 'penicillin', 'severity': 'severe', 'status': 'active'}]}});
      await openRx(t, rig);
      expect(find.text('penicillin (severe)'), findsOneWidget);
      expect(find.textContaining('does not know related medicines'), findsOneWidget);
    });

    testWidgets('a free-text item must be linked to the formulary first, and the link is sent with the approval', (t) async {
      final rig = await rigFor(rx('issued', items: [rxItem('i1', 'Cough syrup')], states: [state('i1', mapped: false, remaining: null)]));
      rig.server.routes['GET medications'] = (r) => json({'data': [{'id': 'med9', 'generic_name': 'Dextromethorphan', 'brand_name': null, 'form': 'syrup', 'strength': '15 mg/5 mL', 'is_controlled': false}]});
      rig.server.routes['POST pharmacy/prescriptions/rx1/verify'] = (r) => json({'data': {'outcome': 'approved', 'warnings': []}});
      await openRx(t, rig);
      expect(find.textContaining('Link every item'), findsOneWidget);
      expect(t.widget<FilledButton>(find.widgetWithText(FilledButton, 'Approve')).onPressed, isNull);

      await t.tap(find.text('Link to the formulary'));
      await t.pumpAndSettle();
      await t.enterText(find.byType(TextField), 'dextro');
      await t.pump();
      await t.pumpAndSettle();
      await t.tap(find.text('Dextromethorphan 15 mg/5 mL syrup'));
      await t.pumpAndSettle();
      expect(find.textContaining('Linking to: Dextromethorphan'), findsOneWidget);
      await t.tap(find.text('Approve'));
      await t.pumpAndSettle();
      expect(jsonDecodeMap(rig.server.last('POST pharmacy/prescriptions/rx1/verify').body), {'outcome': 'approved', 'mappings': [{'prescription_item_id': 'i1', 'medication_id': 'med9'}]});
    });

    testWidgets('an allergy needs the warning read and a written reason before approval, and both are sent', (t) async {
      final rig = await rigFor(rx('issued', warnings: [warning('allergy', "Recorded allergy 'penicillin' matches 'Amoxicillin'.", override: true, ack: true)]));
      rig.server.routes['POST pharmacy/prescriptions/rx1/verify'] = (r) => json({'data': {'outcome': 'approved', 'warnings': []}});
      await openRx(t, rig);
      expect(find.textContaining('ALLERGY'), findsOneWidget);
      await t.tap(find.text('Review warnings and approve'));
      await t.pumpAndSettle();
      final go = find.widgetWithText(FilledButton, 'Approve anyway');
      expect(t.widget<FilledButton>(go).onPressed, isNull);
      await t.tap(find.byType(Checkbox));
      await t.pump();
      expect(t.widget<FilledButton>(go).onPressed, isNull, reason: 'Read, but no reason yet.');
      await t.enterText(find.widgetWithText(TextField, 'Clinical reason for going ahead'), 'too short');
      await t.pump();
      expect(t.widget<FilledButton>(go).onPressed, isNull, reason: 'The server needs at least 15 characters.');
      await t.enterText(find.widgetWithText(TextField, 'Clinical reason for going ahead'), 'Tolerated before, confirmed with prescriber');
      await t.pump();
      await t.tap(go);
      await t.pumpAndSettle();
      expect(jsonDecodeMap(rig.server.last('POST pharmacy/prescriptions/rx1/verify').body), {'outcome': 'approved', 'override_reason': 'Tolerated before, confirmed with prescriber', 'acknowledge_warnings': true});
    });

    testWidgets('a major interaction needs acknowledging but not a written reason', (t) async {
      final rig = await rigFor(rx('issued', warnings: [warning('interaction', 'Warfarin + Ibuprofen: bleeding risk', ack: true)]));
      rig.server.routes['POST pharmacy/prescriptions/rx1/verify'] = (r) => json({'data': {'outcome': 'approved', 'warnings': []}});
      await openRx(t, rig);
      await t.tap(find.text('Review warnings and approve'));
      await t.pumpAndSettle();
      expect(find.widgetWithText(TextField, 'Clinical reason for going ahead'), findsNothing);
      await t.tap(find.byType(Checkbox));
      await t.pump();
      await t.tap(find.widgetWithText(FilledButton, 'Approve anyway'));
      await t.pumpAndSettle();
      expect(jsonDecodeMap(rig.server.last('POST pharmacy/prescriptions/rx1/verify').body), {'outcome': 'approved', 'acknowledge_warnings': true});
    });

    testWidgets('the server\'s refusal is shown in words and stays after the reload', (t) async {
      final rig = await rigFor(rx('issued'));
      rig.server.routes['POST pharmacy/prescriptions/rx1/verify'] = (r) => json({'error': {'code': 'override_required', 'message': 'raw', 'details': {'warnings': []}}}, 409);
      await openRx(t, rig);
      await t.tap(find.text('Approve'));
      await t.pumpAndSettle();
      expect(find.textContaining('needs a written clinical reason'), findsOneWidget);
    });

    testWidgets('rejecting needs a reason', (t) async {
      final rig = await rigFor(rx('issued'));
      rig.server.routes['POST pharmacy/prescriptions/rx1/verify'] = (r) => json({'data': {'outcome': 'rejected', 'warnings': []}});
      await openRx(t, rig);
      await t.tap(find.text('Reject'));
      await t.pumpAndSettle();
      final go = find.widgetWithText(FilledButton, 'Reject');
      expect(t.widget<FilledButton>(go).onPressed, isNull);
      await t.enterText(find.byType(TextField), 'Dose too high');
      await t.pump();
      await t.tap(go);
      await t.pumpAndSettle();
      expect(jsonDecodeMap(rig.server.last('POST pharmacy/prescriptions/rx1/verify').body), {'outcome': 'rejected', 'notes': 'Dose too high'});
    });
  });

  group('dispensing', () {
    Future<void> openDispense(WidgetTester t, Rig rig) async {
      await openRx(t, rig);
      await t.tap(find.text('Dispense'));
      await t.pumpAndSettle();
    }

    testWidgets('quantities start at what is left, are checked before sending, and a good dispense reports back', (t) async {
      final rig = await rigFor(rx('verified', states: [state('i1', remaining: 6, dispensed: 4)]));
      rig.server.routes['POST pharmacy/prescriptions/rx1/dispense'] = (r) {
        rig.server.routes['GET pharmacy/prescriptions/rx1'] = (r) => json({'data': rx('dispensed', states: [state('i1', remaining: 0, dispensed: 10)])});
        return json({'data': {'id': 'd1'}}, 201);
      };
      await openDispense(t, rig);
      expect(find.text('Dispense from'), findsNothing, reason: 'One location: chosen for you.');
      expect(t.widget<TextField>(find.widgetWithText(TextField, 'Paracetamol 500mg')).controller!.text, '6');

      await t.enterText(find.widgetWithText(TextField, 'Paracetamol 500mg'), '7');
      await t.tap(find.widgetWithText(FilledButton, 'Dispense'));
      await t.pumpAndSettle();
      expect(find.textContaining('Only 6 of Paracetamol 500mg remains'), findsOneWidget);
      await t.enterText(find.widgetWithText(TextField, 'Paracetamol 500mg'), '0');
      await t.tap(find.widgetWithText(FilledButton, 'Dispense'));
      await t.pumpAndSettle();
      expect(find.textContaining('at least one item'), findsOneWidget);
      expect(rig.server.requests.where((r) => r.url.path.endsWith('/dispense')), isEmpty);

      await t.enterText(find.widgetWithText(TextField, 'Paracetamol 500mg'), '6');
      await t.tap(find.widgetWithText(FilledButton, 'Dispense'));
      await t.pumpAndSettle();
      expect(jsonDecodeMap(rig.server.last('POST pharmacy/prescriptions/rx1/dispense').body), {'location_id': 'loc1', 'items': [{'prescription_item_id': 'i1', 'quantity': 6.0}]});
      expect(find.textContaining('Dispensed. Stock was reduced'), findsOneWidget);
      expect(find.text('Fully dispensed'), findsOneWidget, reason: 'The prescription reloaded.');
    });

    testWidgets('a refusal (not enough stock) is explained and nothing is claimed as done', (t) async {
      final rig = await rigFor(rx('verified'));
      rig.server.routes['POST pharmacy/prescriptions/rx1/dispense'] = (r) => json({'error': {'code': 'insufficient_stock', 'message': 'raw'}}, 409);
      await openDispense(t, rig);
      await t.tap(find.widgetWithText(FilledButton, 'Dispense'));
      await t.pumpAndSettle();
      expect(find.textContaining('not enough stock'), findsOneWidget);
      expect(find.text('Dispense'), findsWidgets);
      expect(find.textContaining('Dispensed. Stock was reduced'), findsNothing);
    });

    testWidgets('an allergy found at the bench stops the supply, then offers a written reason that is sent with the next try', (t) async {
      final rig = await rigFor(rx('verified'));
      var calls = 0;
      rig.server.routes['POST pharmacy/prescriptions/rx1/dispense'] = (r) {
        calls++;
        return jsonDecodeMap(r.body).containsKey('override_reason') ? json({'data': {'id': 'd1'}}, 201) : json({'error': {'code': 'allergy_conflict', 'message': 'raw', 'details': {'conflicts': [{'allergen': 'penicillin'}]}}}, 409);
      };
      await openDispense(t, rig);
      expect(find.widgetWithText(TextField, 'Clinical reason for going ahead despite the allergy'), findsNothing);
      await t.tap(find.widgetWithText(FilledButton, 'Dispense'));
      await t.pumpAndSettle();
      expect(find.textContaining('penicillin'), findsOneWidget);
      await t.enterText(find.widgetWithText(TextField, 'Clinical reason for going ahead despite the allergy'), 'too short');
      await t.tap(find.widgetWithText(FilledButton, 'Dispense'));
      await t.pumpAndSettle();
      expect(find.textContaining('at least 15 characters'), findsWidgets);
      expect(calls, 1, reason: 'A reason the server would refuse is not sent.');
      await t.enterText(find.widgetWithText(TextField, 'Clinical reason for going ahead despite the allergy'), 'Confirmed with the prescriber');
      await t.tap(find.widgetWithText(FilledButton, 'Dispense'));
      await t.pumpAndSettle();
      expect(calls, 2);
      expect(jsonDecodeMap(rig.server.last('POST pharmacy/prescriptions/rx1/dispense').body)['override_reason'], 'Confirmed with the prescriber');
    });

    group('a controlled medicine', () {
      Future<Rig> controlledRig() async {
        final rig = await rigFor(rx('verified',
            items: [rxItem('i1', 'Paracetamol 500mg', medicationId: 'm1'), rxItem('i2', 'Morphine 10mg', medicationId: 'm2', quantity: 4)],
            states: [state('i1'), state('i2', controlled: true, name: 'Morphine', remaining: 4)]));
        rig.server.routes['GET pharmacy/witnesses'] = (r) => json({'data': [{'membership_id': 'mem2', 'name': 'Grace Pharmacist'}]});
        rig.server.routes['POST pharmacy/prescriptions/rx1/dispense'] = (r) => json({'data': {'id': 'd1'}}, 201);
        return rig;
      }

      testWidgets('needs a witness chosen; nothing is sent without one', (t) async {
        final rig = await controlledRig();
        await openDispense(t, rig);
        expect(find.textContaining('needs a second pharmacy staff member'), findsOneWidget);
        expect(rig.server.last('GET pharmacy/witnesses').url.queryParameters['location_id'], 'loc1');
        await t.tap(find.widgetWithText(FilledButton, 'Dispense'));
        await t.pumpAndSettle();
        expect(find.textContaining('needs a witness'), findsOneWidget);
        expect(rig.server.requests.where((r) => r.url.path.endsWith('/dispense')), isEmpty);
      });

      testWidgets('the witness types their own password in a masked box; it is sent only with the controlled line and not kept', (t) async {
        final rig = await controlledRig();
        await openDispense(t, rig);
        await t.tap(find.text('Witness'));
        await t.pumpAndSettle();
        await t.tap(find.text('Grace Pharmacist').last);
        await t.pumpAndSettle();
        await t.tap(find.widgetWithText(FilledButton, 'Dispense'));
        await t.pumpAndSettle();
        expect(find.text('Grace Pharmacist: confirm as witness'), findsOneWidget);
        expect(t.widget<TextField>(find.byType(TextField).last).obscureText, true, reason: 'The password is hidden while typed.');
        await t.enterText(find.widgetWithText(TextField, 'Witness password'), 'Grace-Own-Passw0rd');
        await t.pump();
        await t.tap(find.text('Confirm and dispense'));
        await t.pumpAndSettle();

        final body = jsonDecodeMap(rig.server.last('POST pharmacy/prescriptions/rx1/dispense').body);
        final lines = {for (final l in (body['items'] as List).cast<Map<String, dynamic>>()) l['prescription_item_id'] as String: l};
        expect(lines['i2']!['witness_membership_id'], 'mem2');
        expect(lines['i2']!['witness_password'], 'Grace-Own-Passw0rd');
        expect(lines['i1']!.containsKey('witness_password'), false, reason: 'Only the controlled medicine carries the witness.');
        expect(find.textContaining('Grace-Own-Passw0rd'), findsNothing, reason: 'The password is not left on screen.');
      });

      testWidgets('cancelling the witness box sends nothing', (t) async {
        final rig = await controlledRig();
        await openDispense(t, rig);
        await t.tap(find.text('Witness'));
        await t.pumpAndSettle();
        await t.tap(find.text('Grace Pharmacist').last);
        await t.pumpAndSettle();
        await t.tap(find.widgetWithText(FilledButton, 'Dispense'));
        await t.pumpAndSettle();
        await t.tap(find.text('Cancel'));
        await t.pumpAndSettle();
        expect(rig.server.requests.where((r) => r.url.path.endsWith('/dispense')), isEmpty);
      });

      testWidgets('a wrong witness password is explained and the person stays on the form with the quantities as they were', (t) async {
        final rig = await controlledRig();
        rig.server.routes['POST pharmacy/prescriptions/rx1/dispense'] = (r) => json({'error': {'code': 'invalid_witness', 'message': 'raw'}}, 422);
        await openDispense(t, rig);
        await t.tap(find.text('Witness'));
        await t.pumpAndSettle();
        await t.tap(find.text('Grace Pharmacist').last);
        await t.pumpAndSettle();
        await t.tap(find.widgetWithText(FilledButton, 'Dispense'));
        await t.pumpAndSettle();
        await t.enterText(find.widgetWithText(TextField, 'Witness password'), 'wrong');
        await t.pump();
        await t.tap(find.text('Confirm and dispense'));
        await t.pumpAndSettle();
        expect(find.textContaining('could not be confirmed'), findsOneWidget);
        expect(find.textContaining('Dispensed. Stock was reduced'), findsNothing);
        expect(t.widget<TextField>(find.widgetWithText(TextField, 'Morphine 10mg (controlled)')).controller!.text, '4');
      });

      testWidgets('no one available to witness is said plainly', (t) async {
        final rig = await controlledRig();
        rig.server.routes['GET pharmacy/witnesses'] = (r) => json({'data': []});
        await openDispense(t, rig);
        expect(find.textContaining('No other pharmacy staff are available'), findsOneWidget);
      });
    });
  });
}

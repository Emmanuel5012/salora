import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/core/parts.dart';
import 'package:salora_staff/features/encounters/encounter_screen.dart';
import 'package:salora_staff/features/nursing/medicines.dart';
import 'package:salora_staff/features/patients/patient_repository.dart';
import 'package:salora_staff/features/prescribing/order_screen.dart';
import 'package:salora_staff/features/prescribing/prescribe_screen.dart';
import 'package:salora_staff/features/prescribing/prescribing_repository.dart';
import 'package:salora_staff/features/records/records_screens.dart';
import 'package:salora_staff/features/wards/stay_screen.dart';

import 'helpers.dart';
import 'nursing_test.dart' show at, chart, dose, field, medicine, nurse, open;
import 'ward_test.dart' show button, enabled, press, sent;

/// Prescribing: what the doctor sees before they write, what is sent, what the checks stop, and what can be done with a prescription afterwards.
const doctor = ['patients.view', 'admissions.manage', 'encounters.manage', 'patient-history.view', 'clinical-notes.view', 'clinical-notes.sign', 'prescriptions.view', 'prescriptions.write'];
final _now = DateTime(2027, 3, 4, 10);
final _patient = PatientSummary(id: 'p1', mrn: 'MRN-1', name: 'Bola Ade', dateOfBirth: '1990-05-17', sex: 'female', status: 'active', registeredFacilityId: 'f1');

Map<String, dynamic> item([Map<String, dynamic> more = const {}]) => {'id': 'i1', 'medication_id': 'm1', 'medication_name': 'Amlodipine 5 mg', 'dose': '1 tablet', 'route': 'oral', 'frequency': 'once a day', 'duration_days': 28, 'quantity': '28.000', 'instructions': null, 'is_current': true, 'is_controlled': false, 'unit': 'tablet', 'dispensed': 0, 'stopped_at': null, ...more};
Map<String, dynamic> order([Map<String, dynamic> more = const {}]) => {
      'id': 'rx1', 'prescription_number': 'RX-000007', 'status': 'issued', 'created_at': at(3, 9), 'valid_until': at(30, 9), 'prescriber_name': 'Musa Bello', 'expired': false, 'repeats_left': 0, 'repeat_interval_days': null, 'items': [item()],
      'allowed': {'cancel': true, 'revise': true, 'stop': true, 'repeat': false}, ...more,
    };
const _products = [
  {'id': 'm2', 'generic_name': 'Amoxicillin', 'brand_name': 'Amoxil', 'form': 'capsule', 'strength': '500 mg', 'default_route': 'oral', 'is_controlled': false, 'is_active': true},
  {'id': 'm3', 'generic_name': 'Morphine', 'brand_name': null, 'form': 'injection', 'strength': '10 mg/mL', 'default_route': 'sc', 'is_controlled': true, 'is_active': true},
  {'id': 'm4', 'generic_name': 'Amoxicillin old', 'brand_name': null, 'form': 'capsule', 'strength': '250 mg', 'default_route': 'oral', 'is_controlled': false, 'is_active': false},
];
Map<String, dynamic> refusal(String code, Map<String, dynamic> details) => {'error': {'code': code, 'message': 'Stopped by a check.', 'details': details}};

/// The form, opened from another page so that it can close and say what was done.
Future<Rig> write(WidgetTester t, {PrescribeFor? place, Order? change, List<Map<String, dynamic>>? takes}) async {
  final rig = await open(t, doctor, (rig) {
    rig.server.routes['GET medications'] = (r) => json({'data': _products});
    rig.server.routes['GET patients/p1/medical-history'] = (r) => json({'data': {'allergies': [{'allergen': 'Penicillin', 'severity': 'severe', 'status': 'active'}]}});
    rig.server.routes['GET patients/p1/prescriptions'] = (r) => json({'data': takes ?? [order()]});
    rig.server.routes['POST encounters/e1/prescriptions'] = (r) => json({'data': order({'id': 'rx9', 'prescription_number': 'RX-000009', 'items': [item({'medication_name': 'Amoxicillin 500 mg'})]})}, 201);
    rig.server.routes['POST admissions/a1/prescriptions'] = rig.server.routes['POST encounters/e1/prescriptions']!;
    return Builder(builder: (context) {
      var said = '';
      return StatefulBuilder(builder: (context, set) => Scaffold(body: Column(children: [Text('said: $said'), TextButton(onPressed: () async {
            final s = await Navigator.of(context).push(MaterialPageRoute<Object?>(builder: (_) => PrescribeScreen(patient: _patient, place: change == null ? place ?? const ForVisit('e1') : null, change: change, repository: PrescribingRepository(rig.session.api), now: () => _now)));
            set(() => said = '${s ?? ''}');
          }, child: const Text('go'))])));
    });
  });
  await press(t, find.text('go'));
  return rig;
}

Future<void> pick(WidgetTester t, String words, String label) async {
  await t.enterText(field('Name of the medicine').last, words);
  await t.pump(const Duration(milliseconds: 350));
  await t.pumpAndSettle();
  await press(t, find.widgetWithText(ListTile, label));
}

Future<void> fill(WidgetTester t, {String dose = '1 capsule', String often = 'every 8 hours'}) async {
  await t.enterText(field('Dose').last, dose);
  await t.enterText(field('How often').last, often);
  await t.pumpAndSettle();
}

Finder dialog(Finder what) => find.descendant(of: find.byType(AlertDialog), matching: what);

void main() {
  testWidgets('a prescription is written from the hospital\'s list, with what the patient takes and must not have beside it', (t) async {
    final rig = await write(t);
    expect(find.text('MRN-1 · 36 years · female'), findsOneWidget);
    expect(find.text('Penicillin (severe)'), findsOneWidget);
    expect(find.textContaining('Amlodipine 5 mg\n1 tablet, once a day\nMusa Bello, RX-000007'), findsOneWidget);
    expect(find.textContaining('Medicines from other hospitals and shops are not listed here'), findsOneWidget);
    expect(find.text('Choose the medicine'), findsOneWidget);

    await t.enterText(field('Name of the medicine'), 'a');
    await t.pump(const Duration(milliseconds: 400));
    expect(rig.server.requests.where((r) => r.url.path.endsWith('/medications')), isEmpty, reason: 'One letter would list half of the pharmacy.');
    await t.enterText(field('Name of the medicine'), 'amox');
    await t.pump(const Duration(milliseconds: 400));
    await t.pumpAndSettle();
    expect(rig.server.last('GET medications').url.queryParameters['q'], 'amox');
    expect(find.text('Amoxicillin old 250 mg, capsule'), findsNothing, reason: 'No longer used at this hospital.');
    await press(t, find.widgetWithText(ListTile, 'Amoxicillin 500 mg, capsule'));

    expect(find.text('Write the dose'), findsOneWidget);
    await t.enterText(field('Dose'), '1 capsule');
    await t.pumpAndSettle();
    expect(find.text('Write how often'), findsOneWidget, reason: 'How it is given came with the medicine.');
    await press(t, find.widgetWithText(ChoiceChip, '3 times a day'));
    expect(find.text('Without it the pharmacy cannot give it out.'), findsOneWidget);
    await t.enterText(field('For how many days (optional)'), '7');
    await t.enterText(field('Quantity to give out (capsule)'), '21');
    await t.enterText(field('Instructions for the patient (optional)'), 'After food');
    await t.pumpAndSettle();
    expect(find.text('Without it the pharmacy cannot give it out.'), findsNothing);
    await press(t, button('Prescribe'));
    expect(sent(rig, 'POST encounters/e1/prescriptions'), {
      'items': [{'medication_name': 'Amoxicillin 500 mg', 'medication_id': 'm2', 'dose': '1 capsule', 'route': 'oral', 'frequency': '3 times a day', 'duration_days': 7, 'quantity': 21.0, 'instructions': 'After food'}],
    });
    expect(find.textContaining('said: RX-000009: Amoxicillin 500 mg is prescribed for Bola Ade'), findsOneWidget);
  });

  testWidgets('a name that is not on the list goes as it is written, and the page says what is not checked then', (t) async {
    final rig = await write(t, place: const ForStay('a1'), takes: []);
    expect(find.text('Repeats'), findsNothing, reason: 'On the ward the order simply goes on.');
    expect(find.text('Nothing that was prescribed at this hospital.'), findsOneWidget);
    await t.enterText(field('Name of the medicine'), 'Zinc');
    await t.pump(const Duration(milliseconds: 400));
    await t.pumpAndSettle();
    await press(t, find.text('Prescribe "Zinc" as written'));
    expect(find.textContaining('Only its name is compared with the allergies'), findsOneWidget);
    await fill(t, dose: '20 mg', often: 'once a day');
    expect(find.text('Choose how it is given'), findsOneWidget);
    await press(t, find.byType(DropdownButtonFormField<String>));
    await press(t, find.text('By mouth').last);
    await press(t, button('Prescribe'));
    expect(sent(rig, 'POST admissions/a1/prescriptions'), {'items': [{'medication_name': 'Zinc', 'dose': '20 mg', 'route': 'oral', 'frequency': 'once a day'}]});
  });

  testWidgets('each check that finds something needs its own reason, and another medicine starts over', (t) async {
    final rig = await write(t);
    final answers = <Map<String, dynamic>>[];
    rig.server.routes['POST encounters/e1/prescriptions'] = (r) {
      final body = jsonDecodeMap(r.body);
      answers.add(body);
      if (body['allergy_override_reason'] == null) return json(refusal('allergy_conflict', {'conflicts': [{'allergen': 'Penicillin', 'severity': 'life_threatening', 'medication': 'Amoxicillin 500 mg'}]}), 409);
      if (body['interaction_override_reason'] == null) return json(refusal('interaction_contraindicated', {'interactions': [{'type': 'interaction', 'severity': 'contraindicated', 'drugs': ['Amoxicillin 500 mg#1', 'Warfarin (current)'], 'description': 'Bleeding'}]}), 409);
      return json({'data': order({'prescription_number': 'RX-000010', 'screening_warnings': [{'severity': 'moderate', 'drugs': ['Amoxicillin 500 mg#1', 'Methotrexate (current)'], 'description': 'Methotrexate stays longer'}]})}, 201);
    };
    await pick(t, 'amox', 'Amoxicillin 500 mg, capsule');
    await fill(t);
    await press(t, button('Prescribe'));
    expect(find.text('The patient is allergic to this'), findsOneWidget);
    expect(find.text('Amoxicillin 500 mg: recorded allergy to Penicillin (life threatening)'), findsOneWidget);
    expect(enabled(t, 'Write why it is right all the same'), false);
    await t.enterText(field('Clinical reason'), 'Too short');
    await t.pumpAndSettle();
    expect(enabled(t, 'Write why it is right all the same'), false);
    await t.enterText(field('Clinical reason'), 'Desensitised last week, no other choice');
    await t.pumpAndSettle();
    await press(t, button('Prescribe all the same'));
    expect(find.text('These medicines must not be taken together'), findsOneWidget);
    expect(find.text('Amoxicillin 500 mg with Warfarin (taken now): Bleeding'), findsOneWidget);
    expect(find.text('The patient is allergic to this'), findsOneWidget, reason: 'The first reason stays on the page.');

    // Another medicine: what was found, and the reasons, were about the one before.
    await press(t, find.text('Choose another'));
    expect(find.text('Clinical reason'), findsNothing);
    await pick(t, 'amoxi', 'Amoxicillin 500 mg, capsule');
    await press(t, button('Prescribe'));
    expect(answers.last.containsKey('allergy_override_reason'), false);
    await t.enterText(field('Clinical reason'), 'Desensitised last week, no other choice');
    await t.pumpAndSettle();
    await press(t, button('Prescribe all the same'));
    await t.enterText(field('Clinical reason').last, 'INR is checked every morning');
    await t.pumpAndSettle();
    await press(t, button('Prescribe all the same'));
    expect([answers.last['allergy_override_reason'], answers.last['interaction_override_reason']], ['Desensitised last week, no other choice', 'INR is checked every morning']);

    // A lesser finding did not stop it, but has to be read.
    expect(find.text('Prescribed. Please watch for this'), findsOneWidget);
    expect(find.text('Amoxicillin 500 mg with Methotrexate (taken now): Methotrexate stays longer (moderate)'), findsOneWidget);
    await press(t, dialog(button('I have read this')));
    expect(find.textContaining('said: RX-000010'), findsOneWidget);
  });

  testWidgets('a controlled medicine needs days and a quantity, and is never repeated', (t) async {
    final rig = await write(t);
    await press(t, find.byType(DropdownButtonFormField<int>));
    await press(t, find.text('3 more times').last);
    expect(find.text('Days between'), findsOneWidget);
    await pick(t, 'morph', 'Morphine 10 mg/mL, injection');
    expect(find.text('Controlled'), findsWidgets);
    expect(find.text('A controlled medicine cannot be repeated. It needs a new prescription each time.'), findsOneWidget);
    await fill(t, dose: '5 mg', often: 'when needed');
    expect(enabled(t, 'Write the days'), false);
    await t.enterText(field('For how many days'), '2');
    await t.pumpAndSettle();
    expect(enabled(t, 'Write the quantity'), false);
    await t.enterText(field('Quantity to give out (injection)'), '4');
    await t.pumpAndSettle();
    await press(t, button('Prescribe'));
    final body = sent(rig, 'POST encounters/e1/prescriptions');
    expect(body.containsKey('repeats_allowed'), false);
    expect((body['items'] as List).single, containsPair('quantity', 4.0));
  });

  testWidgets('several medicines go on one prescription, and what was typed is not lost by accident', (t) async {
    final rig = await write(t);
    await pick(t, 'amox', 'Amoxicillin 500 mg, capsule');
    await fill(t);
    await press(t, button('Add another medicine'));
    expect(enabled(t, 'Medicine 2: choose the medicine'), false);
    await pick(t, 'morph', 'Morphine 10 mg/mL, injection');
    await press(t, find.byTooltip('Remove Morphine 10 mg/mL'));
    expect(find.text('Medicine'), findsOneWidget);
    await press(t, find.byType(BackButton));
    expect(find.text('Leave without saving?'), findsOneWidget);
    await press(t, find.text('Stay'));
    await press(t, button('Prescribe'));
    expect((sent(rig, 'POST encounters/e1/prescriptions')['items'] as List).length, 1);
    expect(find.text('Leave without saving?'), findsNothing);
  });

  testWidgets('changing a prescription starts from what is on it, without the medicine that was stopped, and asks why', (t) async {
    final was = Order.fromJson(order({'repeats_left': 2, 'repeat_interval_days': 30, 'items': [item(), item({'id': 'i2', 'medication_name': 'Aspirin', 'medication_id': null, 'is_current': false, 'stopped_at': at(3, 12)})]}));
    final rig = await write(t, change: was);
    rig.server.routes['POST prescriptions/rx1/revise'] = (r) => json({'data': order({'id': 'rx8', 'prescription_number': 'RX-000008'})}, 201);
    expect(find.text('Aspirin'), findsNothing);
    expect(find.text('Nothing that was prescribed at this hospital.'), findsOneWidget, reason: 'The prescription that is being replaced is not something the patient takes besides.');
    await press(t, find.byType(BackButton));
    expect(find.text('said: '), findsOneWidget, reason: 'Nothing was changed, so nothing is asked.');
    await press(t, find.text('go'));
    await t.enterText(field('Dose'), '2 tablets');
    await t.enterText(field('Reason'), 'Pressure is still too high');
    await t.pumpAndSettle();
    await press(t, button('Replace the prescription'));
    expect(sent(rig, 'POST prescriptions/rx1/revise'), {
      'items': [{'medication_name': 'Amlodipine 5 mg', 'medication_id': 'm1', 'dose': '2 tablets', 'route': 'oral', 'frequency': 'once a day', 'duration_days': 28, 'quantity': 28.0}],
      'repeats_allowed': 2, 'repeat_interval_days': 30, 'reason': 'Pressure is still too high',
    });
  });

  testWidgets('the page says so when what the patient takes, or the hospital\'s list, cannot be read', (t) async {
    final rig = await open(t, doctor, (rig) {
      rig.server.routes['GET medications'] = (r) => json({'error': {'code': 'module_disabled', 'message': 'Not in the plan.'}}, 403);
      rig.server.routes['GET patients/p1/prescriptions'] = (r) => json({'error': {'code': 'x', 'message': 'Broken.'}}, 500);
      return PrescribeScreen(patient: _patient, place: const ForVisit('e1'), repository: PrescribingRepository(rig.session.api), now: () => _now);
    });
    expect(find.textContaining('What the patient takes could not be loaded'), findsOneWidget);
    await t.enterText(field('Name of the medicine'), 'Zinc');
    await t.pump(const Duration(milliseconds: 400));
    await t.pumpAndSettle();
    expect(find.textContaining('list could not be searched'), findsOneWidget);
    await press(t, find.text('Prescribe "Zinc" as written'));
    expect(find.text('Zinc'), findsOneWidget);
    expect(rig.server.requests.where((r) => r.method == 'POST' && !r.url.path.endsWith('/login')), isEmpty);
  });

  group('one prescription', () {
    Future<Rig> show(WidgetTester t, Map<String, dynamic> o, {List<String> may = doctor}) => open(t, may, (rig) {
          rig.server.routes['GET prescriptions/rx1'] = (r) => json({'data': o});
          return OrderScreen(orderId: 'rx1', patient: _patient, repository: PrescribingRepository(rig.session.api), now: () => _now);
        });

    testWidgets('one medicine is stopped with a reason, and the rest goes on', (t) async {
      final rig = await show(t, order({'items': [item({'dispensed': 14}), item({'id': 'i2', 'medication_name': 'Aspirin'})]}));
      expect(find.text('Quantity 28 (tablet), 14 given out'), findsOneWidget);
      expect(find.text('Stop'), findsNWidgets(2));
      rig.server.routes['POST prescription-items/i2/stop'] = (r) {
        rig.server.routes['GET prescriptions/rx1'] = (r) => json({'data': order({'items': [item(), item({'id': 'i2', 'medication_name': 'Aspirin', 'is_current': false, 'stopped_at': at(4, 10), 'stopped_by_name': 'Musa Bello', 'stop_reason': 'Side effect'})]})});
        return json({'data': order()});
      };
      await press(t, find.text('Stop').last);
      expect(enabled(t, 'Stop the medicine'), false);
      await press(t, dialog(find.widgetWithText(ChoiceChip, 'Side effect')));
      await press(t, dialog(button('Stop the medicine')));
      expect(sent(rig, 'POST prescription-items/i2/stop'), {'reason': 'Side effect'});
      expect(find.text('Aspirin is stopped.'), findsOneWidget);
      expect(find.textContaining('by Musa Bello'), findsWidgets);
      expect(find.text('Stop'), findsOneWidget);
    });

    testWidgets('what the pharmacy refused says why, and only what is allowed is offered', (t) async {
      await show(t, order({'status': 'rejected', 'rejected_because': 'We have 10 mg only', 'allowed': {'cancel': false, 'revise': false, 'stop': false, 'repeat': false}, 'items': [item({'is_current': false})]}));
      expect(find.text('Refused by the pharmacy'), findsOneWidget);
      expect(find.text('The pharmacy refused it: We have 10 mg only'), findsOneWidget);
      for (final what in ['Stop', 'Change it', 'Repeat it', 'Cancel the prescription']) {
        expect(find.text(what), findsNothing, reason: what);
      }
      expect(find.text('Show the slip'), findsOneWidget);
    });

    testWidgets('a refused prescription is written again, starting from what was refused and with the pharmacist\'s words beside it', (t) async {
      final rig = await show(t, order({'encounter_id': 'e1', 'status': 'rejected', 'rejected_because': 'We have 10 mg only', 'allowed': {'again': true}, 'items': [item({'is_current': false})]}));
      rig.server.routes['GET patients/p1/prescriptions'] = (r) => json({'data': []});
      rig.server.routes['POST encounters/e1/prescriptions'] = (r) => json({'data': order({'prescription_number': 'RX-000012'})}, 201);
      await press(t, button('Write it again'));
      expect(find.text('The pharmacy refused RX-000007: We have 10 mg only'), findsOneWidget);
      expect(find.text('Prescribe again'), findsOneWidget);
      await t.enterText(field('Dose'), 'half a tablet');
      await t.pumpAndSettle();
      await press(t, button('Prescribe'));
      final body = sent(rig, 'POST encounters/e1/prescriptions');
      expect(body.keys, ['items'], reason: 'A prescription of its own, not a change of one that is over.');
      expect((body['items'] as List).single, containsPair('dose', 'half a tablet'));
    });

    testWidgets('it is cancelled as a whole with a reason', (t) async {
      final rig = await show(t, order());
      rig.server.routes['POST prescriptions/rx1/cancel'] = (r) => json({'data': order({'status': 'cancelled'})});
      await press(t, find.text('Cancel the prescription'));
      await t.enterText(dialog(find.byType(TextField)), 'Wrong patient');
      await t.pumpAndSettle();
      await press(t, dialog(button('Cancel the prescription')));
      expect(sent(rig, 'POST prescriptions/rx1/cancel'), {'reason': 'Wrong patient'});
      expect(find.text('RX-000007 is cancelled.'), findsOneWidget);
    });

    testWidgets('a repeat that a check stops needs a reason too', (t) async {
      final rig = await show(t, order({'status': 'completed', 'repeats_left': 1, 'repeat_interval_days': 28, 'allowed': {'repeat': true}, 'items': [item({'is_current': false, 'dispensed': 28})]}));
      expect(find.text('1 repeat left, every 28 days'), findsOneWidget);
      expect(find.text('Course is over'), findsOneWidget);
      rig.server.routes['POST prescriptions/rx1/repeat'] = (r) => jsonDecodeMap(r.body)['allergy_override_reason'] == null ? json(refusal('allergy_conflict', {'conflicts': [{'medication': 'Amlodipine 5 mg', 'allergen': 'Amlodipine', 'severity': 'mild'}]}), 409) : json({'data': order({'prescription_number': 'RX-000011'})}, 201);
      await press(t, button('Repeat it'));
      await press(t, dialog(button('Repeat it')));
      expect(find.text('Amlodipine 5 mg: recorded allergy to Amlodipine (mild)'), findsOneWidget);
      await t.enterText(dialog(find.byType(TextField)), 'Took it for a year without a reaction');
      await t.pumpAndSettle();
      await press(t, dialog(button('Repeat all the same')));
      expect(sent(rig, 'POST prescriptions/rx1/repeat'), {'allergy_override_reason': 'Took it for a year without a reaction'});
      expect(find.text('RX-000011 is sent to the pharmacy.'), findsOneWidget);
    });
  });

  group('where it is reached from', () {
    testWidgets('a visit lists its prescriptions by medicine, and offers a new one to a doctor while it is open', (t) async {
      Map<String, dynamic> visit(String status) => {'id': 'e1', 'patient_id': 'p1', 'facility_id': 'f1', 'type': 'outpatient', 'status': status, 'started_at': at(4, 9), 'notes': [], 'vital_signs': [], 'diagnoses': [], 'referrals': [], 'prescriptions': [order()]};
      for (final (may, status, offered) in [(doctor, 'open', true), (doctor, 'completed', false), (nurse, 'open', false)]) {
        await open(t, may, (_) => EncounterScreen(key: UniqueKey(), patient: _patient, encounterId: 'e1'), {'GET encounters/e1': {'data': visit(status)}});
        expect(find.text('Prescribe a medicine').evaluate().isNotEmpty, offered, reason: '$status, ${may.contains('prescriptions.write')}');
        expect(find.text('Amlodipine 5 mg'), findsOneWidget);
        expect(find.text('With the pharmacy, not checked yet'), findsOneWidget);
      }
    });

    testWidgets('the patient record lists them with their number', (t) async {
      await open(t, doctor, (_) => PatientPrescriptionsScreen(patient: _patient), {'GET patients/p1/prescriptions': {'data': [order()]}, 'GET prescriptions/rx1': {'data': order()}});
      expect(find.textContaining('RX-000007'), findsOneWidget);
      await press(t, find.text('Amlodipine 5 mg'));
      expect(find.byType(OrderScreen), findsOneWidget);
    });

    testWidgets('a doctor prescribes for somebody in a bed, a nurse does not', (t) async {
      await open(t, doctor, (_) => StayScreen(key: UniqueKey(), stayId: 'a1', now: () => _now), {'GET patients/p1/prescriptions': {'data': []}});
      await press(t, find.text('Prescribe a medicine'));
      expect(t.widget<PrescribeScreen>(find.byType(PrescribeScreen)).place, isA<ForStay>());
      await open(t, nurse, (_) => StayScreen(key: UniqueKey(), stayId: 'a1', now: () => _now));
      expect(find.text('Prescribe a medicine'), findsNothing);
    });

    testWidgets('on the medicine chart a doctor stops what goes on and what was ordered before the stay', (t) async {
      final rig = await open(t, doctor, (_) => MedicineChartScreen(key: UniqueKey(), stayId: 'a1', now: () => _now), {
        'GET admissions/a1/medicines': {'data': chart({'medicines': [medicine()], 'before': [{'id': 'b1', 'name': 'Lisinopril', 'dose': '10 mg', 'route': 'oral', 'frequency': 'once daily', 'prescribed_at': at(1, 8)}]})},
        'POST prescription-items/b1/stop': {'data': order()},
      });
      expect(find.text('Record'), findsNothing);
      expect(find.text('Prescribe a medicine'), findsOneWidget);
      expect(find.text('Stop'), findsNWidgets(2));
      await press(t, find.text('Stop').last);
      expect(find.text('Stop Lisinopril?'), findsOneWidget);
      await press(t, dialog(find.widgetWithText(ChoiceChip, 'Another medicine instead')));
      await press(t, dialog(button('Stop the medicine')));
      expect(sent(rig, 'POST prescription-items/b1/stop'), {'reason': 'Another medicine instead'});
      expect(find.text('Lisinopril is stopped.'), findsOneWidget);
    });

    testWidgets('a nurse can still write down a dose from before the medicine was stopped, and only that', (t) async {
      final stopped = medicine({'state': 'stopped', 'stopped_at': at(4, 8), 'stopped_by': 'Musa Bello', 'stopped_because': 'Rash', 'entries_count': 1, 'last': dose(), 'last_given': dose()});
      await open(t, nurse, (_) => MedicineChartScreen(key: UniqueKey(), stayId: 'a1', now: () => _now), {'GET admissions/a1/medicines': {'data': chart({'medicines': [stopped]})}});
      expect(find.textContaining('by Musa Bello: Rash'), findsOneWidget);
      expect(find.text('Stop'), findsNothing);
      expect(find.text('Prescribe a medicine'), findsNothing);
      await press(t, find.text('Earlier dose'));
      expect(find.widgetWithText(ChoiceChip, 'Now'), findsNothing);
      await press(t, find.widgetWithText(ChoiceChip, 'Given').first);
      expect(find.text('Choose when it was, before it was stopped'), findsOneWidget);
    });
  });

  test('buttons keep a state in words, not only in colour', () {
    for (final s in ['issued', 'verified', 'completed', 'rejected', 'cancelled', 'something new']) {
      expect(orderPill(Order.fromJson(order({'status': s}))), isA<Pill>());
    }
  });
}

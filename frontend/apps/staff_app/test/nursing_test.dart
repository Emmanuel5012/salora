import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/core/parts.dart';
import 'package:salora_staff/features/nursing/handovers.dart';
import 'package:salora_staff/features/nursing/medicines.dart';
import 'package:salora_staff/features/nursing/nursing_repository.dart';
import 'package:salora_staff/features/wards/stay_screen.dart';
import 'package:salora_staff/features/wards/ward_board_screen.dart';

import 'helpers.dart';
import 'ward_test.dart' show administrator, button, enabled, hospital, inDialog, press, sent, size;

/// Nursing on a ward: medicines, rounds and handovers. What is shown to whom, what is sent, and what happens when a colleague was quicker.
const nurse = ['patients.view', 'admissions.manage', 'encounters.manage', 'nursing.manage', 'patient-history.view', 'vitals.record', 'clinical-notes.view', 'prescriptions.view'];
const doctor = ['patients.view', 'admissions.manage', 'encounters.manage', 'patient-history.view', 'clinical-notes.view', 'clinical-notes.sign', 'prescriptions.view'];

final _now = DateTime(2027, 3, 4, 10);
String at(int day, int hour, [int minute = 0]) => DateTime(2027, 3, day, hour, minute).toUtc().toIso8601String();
Map<String, dynamic> who(String id, String name) => {'id': id, 'mrn': 'MRN-$id', 'name': name, 'date_of_birth': '1990-05-17', 'sex': 'female'};

Map<String, dynamic> dose([Map<String, dynamic> more = const {}]) => {'id': 'd1', 'item_id': 'i1', 'name': 'Ceftriaxone', 'status': 'given', 'dose_given': '1 g', 'administered_at': at(4, 6), 'recorded_at': at(4, 6), 'by': 'Ada Obi', 'reason': null, 'corrects_id': null, 'superseded': false, ...more};
Map<String, dynamic> medicine([Map<String, dynamic> more = const {}]) => {
      'id': 'i1', 'name': 'Ceftriaxone', 'dose': '1 g', 'route': 'iv', 'frequency': 'every 12 hours', 'instructions': null, 'duration_days': 7, 'prescribed_at': at(2, 9), 'prescribed_by': 'Musa Bello', 'state': 'current', 'prescription_status': 'verified', 'stopped_because': null,
      'is_controlled': false, 'entries_count': 2, 'last': dose(), 'last_given': dose(), ...more,
    };
final morphine = medicine({'id': 'i2', 'name': 'Morphine', 'dose': '5 mg', 'route': 'sc', 'frequency': 'when in pain', 'is_controlled': true, 'prescription_status': 'issued', 'entries_count': 0, 'last': null, 'last_given': null});
Map<String, dynamic> bedside([Map<String, dynamic> more = const {}]) => {'admission_id': 'a1', 'bed': 'A2', 'ward_name': 'General Ward', 'patient': who('p1', 'Bola Ade'), 'allergies': [{'allergen': 'Penicillin', 'severity': 'severe'}], 'medicines': [medicine(), morphine], ...more};
Map<String, dynamic> chart([Map<String, dynamic> more = const {}]) => {...bedside(), 'status': 'admitted', 'facility_id': 'f1', 'entries': [dose()], 'before': [], ...more};

Future<Rig> open(WidgetTester t, List<String> may, Widget Function(Rig rig) page, [Map<String, Map<String, dynamic>> routes = const {}]) async {
  size(t);
  final rig = await hospital(may);
  for (final e in routes.entries) {
    rig.server.routes[e.key] = (r) => json(e.value);
  }
  await t.pumpWidget(const SizedBox());          // nothing stays open from an earlier part of the test
  await t.pumpWidget(appWith(rig.session, page(rig)));
  await t.pumpAndSettle();
  return rig;
}

Future<Rig> openPart(WidgetTester t, List<String> may, String part, Map<String, Map<String, dynamic>> routes) async {
  final rig = await open(t, may, (_) => WardBoardScreen(key: UniqueKey(), now: () => _now, lookEvery: null), routes);
  await press(t, find.widgetWithText(Tab, part));
  return rig;
}

/// Opens a page from another one, so that it can close and say what was done.
Future<Rig> openForm(WidgetTester t, Widget Function(NursingRepository r) page, Map<String, Map<String, dynamic>> routes) async {
  final rig = await open(t, nurse, (rig) => Builder(builder: (context) {
        var said = '';
        return StatefulBuilder(builder: (context, set) => Scaffold(body: Column(children: [Text('said: $said'), TextButton(onPressed: () async {
              final s = await openPageForTest(context, page(NursingRepository(rig.session.api)));
              set(() => said = s ?? '');
            }, child: const Text('go'))])));
      }), routes);
  await press(t, find.text('go'));
  return rig;
}

Future<String?> openPageForTest(BuildContext context, Widget page) async => (await Navigator.of(context).push(MaterialPageRoute<Object?>(builder: (_) => page))) as String?;

Finder field(String label) => find.widgetWithText(TextField, label);
Widget recordForm(NursingRepository r, Map<String, dynamic> m, {Map<String, dynamic>? wrong}) => RecordMedicineScreen(who: OnWard.fromJson(bedside()), facilityId: 'f1', medicine: OrderedMedicine.fromJson(m), wrong: wrong == null ? null : Dose.fromJson(wrong), repository: r, now: () => _now);

void main() {
  testWidgets('each person gets the parts of the ward they work with', (t) async {
    List<String?> tabs() => [for (final x in t.widgetList<Tab>(find.byType(Tab))) x.text];
    await open(t, nurse, (_) => WardBoardScreen(key: UniqueKey(), lookEvery: null));
    expect(tabs(), ['Beds', 'Medicines', 'Rounds', 'Handovers']);
    await open(t, doctor, (_) => WardBoardScreen(key: UniqueKey(), lookEvery: null));
    expect(tabs(), ['Beds', 'Medicines', 'Rounds']);
    await open(t, administrator, (_) => WardBoardScreen(key: UniqueKey(), lookEvery: null));
    expect(tabs(), isEmpty, reason: 'Someone who runs the beds has no other part to choose.');
    expect(find.text('Admit a patient'), findsOneWidget);
  });

  group('medicines', () {
    testWidgets('the ward list goes bed by bed and says what was last given, never what is due', (t) async {
      await openPart(t, nurse, 'Medicines', {
        'GET wards/w1/medicines': {'data': [bedside({'admission_id': 'a9', 'bed': 'A10', 'patient': who('p9', 'Chidi Eze'), 'allergies': [], 'medicines': []}), bedside()]},
      });
      expect(t.getTopLeft(find.text('Bola Ade')).dy, lessThan(t.getTopLeft(find.text('Chidi Eze')).dy));
      expect(find.text('Allergy: Penicillin (severe)'), findsOneWidget);
      expect(find.text('No allergies recorded'), findsOneWidget);
      expect(find.text('No medicines are ordered.'), findsOneWidget);
      expect(find.text('1 g · into a vein (IV) · every 12 hours'), findsOneWidget);
      expect(find.text('Given today 06:00 (4 h ago)\n1 g, Ada Obi'), findsOneWidget);
      expect(find.text('Nothing recorded yet'), findsOneWidget);
      expect(find.text('Not checked by the pharmacy yet'), findsOneWidget);
      expect(find.textContaining(RegExp(r'\b(due|overdue|late)\b')), findsNothing, reason: 'How often is free text: the app cannot know when a dose is due.');
      expect(button('Record'), findsNWidgets(2));
      expect(find.text('Admit a patient'), findsNothing, reason: 'That button belongs to the beds.');
    });

    testWidgets('someone who does not give medicines can read the chart but not write on it', (t) async {
      await openPart(t, doctor, 'Medicines', {'GET wards/w1/medicines': {'data': [bedside({'allergies': null})]}, 'GET admissions/a1/medicines': {'data': chart()}});
      expect(button('Record'), findsNothing);
      expect(find.text('Allergies are not shown to you'), findsOneWidget, reason: 'Not being allowed to see them is not the same as none.');
      await press(t, find.text('Open chart'));
      expect(find.text('What was recorded'), findsOneWidget);
      expect(find.text('Correct'), findsNothing);
      expect(button('Record'), findsNothing);
    });

    testWidgets('a dose is recorded with what was seen on the chart, and the button says what will be written', (t) async {
      final rig = await openForm(t, (r) => recordForm(r, medicine()), {'POST prescription-items/i1/administrations': {'data': {'id': 'd9'}}});
      expect(enabled(t, 'Choose what happened'), isFalse, reason: 'Nothing is chosen beforehand: a wrong "given" is dangerous.');
      await press(t, find.widgetWithText(ChoiceChip, 'Given'));
      expect(find.text('Record: 1 g given now'), findsOneWidget);
      await t.enterText(field('Dose that was given'), '2 g');
      await t.pumpAndSettle();
      await press(t, find.text('Record: 2 g given now'));
      expect(sent(rig, 'POST prescription-items/i1/administrations'), {'status': 'given', 'dose_given': '2 g', 'entries_seen': 2});
      expect(find.text('said: Ceftriaxone, 2 g given: recorded for Bola Ade.'), findsOneWidget);
    });

    testWidgets('a dose that was not given needs a reason', (t) async {
      final rig = await openForm(t, (r) => recordForm(r, medicine()), {'POST prescription-items/i1/administrations': {'data': {'id': 'd9'}}});
      await press(t, find.widgetWithText(ChoiceChip, 'Held back'));
      expect(enabled(t, 'Write the reason'), isFalse);
      expect(field('Dose that was given'), findsNothing);
      await press(t, find.widgetWithText(ChoiceChip, 'Nothing by mouth'));
      await press(t, find.text('Record: held back now'));
      expect(sent(rig, 'POST prescription-items/i1/administrations'), {'status': 'held', 'reason': 'Nothing by mouth', 'entries_seen': 2});
    });

    testWidgets('when a colleague was quicker, nothing is recorded and the newest entry is shown', (t) async {
      final rig = await openForm(t, (r) => recordForm(r, medicine()), {
        'GET admissions/a1/medicines': {'data': chart({'medicines': [medicine({'entries_count': 3, 'last': dose({'administered_at': at(4, 9, 50), 'by': 'Ngozi Eze'}), 'last_given': dose({'administered_at': at(4, 9, 50), 'by': 'Ngozi Eze'})})]})},
      });
      rig.server.routes['POST prescription-items/i1/administrations'] = (r) => jsonDecodeMap(r.body)['entries_seen'] == 2 ? json({'error': {'code': 'chart_changed', 'message': 'This medicine was recorded a moment ago.'}}, 409) : json({'data': {'id': 'd9'}}, 201);
      await press(t, find.widgetWithText(ChoiceChip, 'Given'));
      await press(t, find.text('Record: 1 g given now'));
      expect(find.text('This medicine was recorded a moment ago.'), findsOneWidget);
      expect(find.text('This was given 10 min ago by Ngozi Eze. Make sure another dose is right.'), findsOneWidget);
      await press(t, find.text('Record: 1 g given now'));
      expect(sent(rig, 'POST prescription-items/i1/administrations')['entries_seen'], 3, reason: 'Having seen it, the nurse decides.');
    });

    testWidgets('a controlled medicine asks for a witness with their own password, or a reason', (t) async {
      final rig = await openForm(t, (r) => recordForm(r, morphine), {
        'GET medication-administrations/witnesses': {'data': [{'membership_id': 'm2', 'name': 'Ngozi Eze'}]},
      });
      rig.server.routes['POST prescription-items/i2/administrations'] = (r) => json({'error': {'code': 'invalid_witness', 'message': 'The witness could not be confirmed.'}}, 422);
      await press(t, find.widgetWithText(ChoiceChip, 'Given'));
      expect(enabled(t, 'Name a witness, or write why there is none'), isFalse);
      await press(t, find.byType(DropdownButtonFormField<String?>));
      await press(t, find.text('Ngozi Eze'));
      expect(enabled(t, 'The witness types their password'), isFalse);
      await t.enterText(field('Password of Ngozi Eze'), 'theirs');
      await t.pumpAndSettle();
      await press(t, find.text('Record: 5 mg given now'));
      expect(sent(rig, 'POST prescription-items/i2/administrations'), {'status': 'given', 'dose_given': '5 mg', 'witness_membership_id': 'm2', 'witness_password': 'theirs', 'entries_seen': 0});
      expect(find.text('The witness could not be confirmed.'), findsOneWidget);
      expect(find.text('theirs'), findsNothing, reason: 'The password does not stay on the screen.');

      rig.server.routes['POST prescription-items/i2/administrations'] = (r) => json({'data': {'id': 'd9'}}, 201);
      await press(t, find.byType(DropdownButtonFormField<String?>));
      await press(t, find.text('Nobody could watch'));
      await t.enterText(field('Why nobody could watch'), 'Alone at night');
      await t.pumpAndSettle();
      await press(t, find.text('Record: 5 mg given now'));
      expect(sent(rig, 'POST prescription-items/i2/administrations'), {'status': 'given', 'dose_given': '5 mg', 'reason': 'Alone at night', 'entries_seen': 0});
    });

    testWidgets('a wrong entry is replaced by a right one with a reason, and both stay on the chart', (t) async {
      final rig = await openForm(t, (r) => recordForm(r, medicine(), wrong: dose({'dose_given': '10 g'})), {'POST medication-administrations/d1/correct': {'data': {'id': 'd9'}}});
      expect(find.textContaining('The entry to correct: given 10 g, today 06:00, by Ada Obi.'), findsOneWidget);
      await t.enterText(field('Dose that was given'), '1 g');
      await t.pumpAndSettle();
      expect(enabled(t, 'Write the reason'), isFalse);
      await t.enterText(field('What was wrong with the entry'), 'One zero too many');
      await t.pumpAndSettle();
      await press(t, button('Correct the entry'));
      expect(sent(rig, 'POST medication-administrations/d1/correct'), {'status': 'given', 'dose_given': '1 g', 'reason': 'One zero too many', 'administered_at': at(4, 6)});
    });

    testWidgets('the chart shows what was stopped, corrected and taken before, and goes on to the next patient', (t) async {
      final walk = [OnWard.fromJson(bedside()), OnWard.fromJson(bedside({'admission_id': 'a9', 'bed': 'A10', 'patient': who('p9', 'Chidi Eze')}))];
      await open(t, nurse, (_) => MedicineChartScreen(stayId: 'a1', walk: walk, now: () => _now), {
        'GET admissions/a1/medicines': {'data': chart({
          'medicines': [medicine({'duration_days': 1}), medicine({'id': 'i3', 'name': 'Ibuprofen', 'state': 'stopped', 'prescription_status': 'cancelled', 'stopped_because': 'Bleeding risk'})],
          'entries': [dose({'corrects_id': 'd0'}), dose({'id': 'd0', 'dose_given': '10 g', 'superseded': true})],
          'before': [{'name': 'Lisinopril', 'dose': '10 mg', 'route': 'oral', 'frequency': 'once daily', 'prescribed_at': at(1, 8)}],
        })},
        'GET admissions/a9/medicines': {'data': chart({'admission_id': 'a9', 'bed': 'A10', 'patient': who('p9', 'Chidi Eze'), 'medicines': [], 'entries': []})},
        'GET patients/p9/medical-history': {'data': {'allergies': []}},
      });
      expect(find.text('Ordered for 1 day, now over'), findsOneWidget);
      expect(find.text('Cancelled: Bleeding risk'), findsOneWidget);
      expect(find.text('Lisinopril: 10 mg · by mouth · once daily\nOrdered ${dayAndTime(DateTime(2027, 3, 1, 8), _now)}'), findsOneWidget);
      final rows = t.widgetList<RowCard>(find.byType(RowCard)).toList();
      expect([for (final r in rows) (r.pills.single as Pill).text], ['Given', 'Replaced']);
      expect([for (final r in rows) r.actions.length], [1, 0], reason: 'What was replaced cannot be corrected again.');
      expect(button('Record'), findsOneWidget, reason: 'Nothing is recorded for a stopped medicine.');
      await press(t, find.text('Next: A10, Chidi Eze'));
      expect(find.text('No medicines are ordered.'), findsOneWidget);
      expect(find.textContaining('Next:'), findsNothing);
    });
  });

  group('rounds', () {
    Map<String, dynamic> entry(String stay, String name, [Map<String, dynamic> more = const {}]) => {'admission_id': stay, 'bed': 'A2', 'patient': who('p1', name), 'seen_at': at(3, 8), 'seen_by_name': 'Musa Bello', 'note': 'Fever has gone', 'plan': 'Tablets from today', 'needs_review': true, ...more};
    Map<String, dynamic> round([Map<String, dynamic> more = const {}]) => {'id': 'r1', 'status': 'open', 'ward_name': 'General Ward', 'started_at': at(4, 8), 'started_by_name': 'Musa Bello', 'entries': [], 'not_seen': [{'admission_id': 'a1', 'bed': 'A2', 'patient': who('p1', 'Bola Ade'), 'last_entry': entry('a1', 'Bola Ade')}], ...more};

    testWidgets('a round is started, each patient is written about with the last plan in sight, and it is ended', (t) async {
      final rig = await openPart(t, doctor, 'Rounds', {
        'GET wards/w1/rounds': {'data': [round({'id': 'r0', 'status': 'ended', 'started_at': at(3, 8), 'patients_on_ward': 4, 'patients_seen': 3})]},
        'POST wards/w1/rounds': {'data': round()},
        'GET ward-rounds/r1': {'data': round()},
        'POST ward-rounds/r1/entries': {'data': {}},
        'POST ward-rounds/r1/end': {'data': {}},
        'GET patients/p1/medical-history': {'data': {'allergies': []}},
      });
      expect(find.text('3 of 4 seen'), findsOneWidget);
      await press(t, find.text('Start a round'));
      expect(find.text('0 of 1 seen'), findsOneWidget);
      expect(find.text('To be seen again'), findsOneWidget);
      expect(find.text('Tablets from today\nyesterday 08:00 · Musa Bello'), findsOneWidget);
      await press(t, find.text('Write'));
      expect(enabled(t, 'Write what was found'), isFalse);
      await t.enterText(field('What was found'), 'Eats and walks');
      await t.enterText(field('Plan'), 'Home tomorrow');
      await t.pumpAndSettle();
      rig.server.routes['GET ward-rounds/r1'] = (r) => json({'data': round({'not_seen': [], 'entries': [entry('a1', 'Bola Ade', {'note': 'Eats and walks', 'plan': 'Home tomorrow', 'needs_review': false})]})});
      await press(t, find.text('Save: Bola Ade was seen'));
      expect(sent(rig, 'POST ward-rounds/r1/entries'), {'admission_id': 'a1', 'note': 'Eats and walks', 'plan': 'Home tomorrow', 'needs_review': false});
      expect(find.text('Bola Ade has been seen.'), findsOneWidget);
      expect(find.text('Everybody on the ward has been seen.'), findsOneWidget);
      await press(t, find.text('End the round'));
      await press(t, inDialog('End the round'));
      expect(find.text('The round has ended: 1 of 1 seen.'), findsOneWidget);
    });

    testWidgets('ending early names who was not seen, and a round somebody else started is shown', (t) async {
      final rig = await openPart(t, doctor, 'Rounds', {'GET wards/w1/rounds': {'data': []}, 'GET ward-rounds/r1': {'data': round()}});
      rig.server.routes['POST wards/w1/rounds'] = (r) => json({'error': {'code': 'round_open', 'message': 'A round is already open on this ward.'}}, 409);
      rig.server.routes['GET wards/w1/rounds'] = (r) => json({'data': [round({'patients_on_ward': 1, 'patients_seen': 0})]});
      await press(t, find.text('Start a round'));
      expect(find.text('A round is already open on this ward.'), findsOneWidget);
      await press(t, find.text('Go on with the round'));
      await press(t, find.text('End the round'));
      expect(find.textContaining('Not seen yet: A2, Bola Ade.'), findsOneWidget);
    });

    testWidgets('the stay shows what the rounds found, to the people who treat', (t) async {
      final routes = {'GET admissions/a1/round-entries': {'data': [entry('a1', 'Bola Ade'), entry('a1', 'Bola Ade', {'note': 'High fever'}), entry('a1', 'Bola Ade', {'note': 'Just arrived'})]}, 'GET admissions/a1/medicines': {'data': chart()}};
      await open(t, doctor, (_) => StayScreen(key: UniqueKey(), stayId: 'a1', now: () => _now), routes);
      expect(find.text('High fever'), findsOneWidget);
      expect(find.text('Just arrived'), findsNothing);
      await press(t, find.text('Show all 3'));
      expect(find.text('Just arrived'), findsOneWidget);
      await press(t, find.text('Medicines'));
      expect(find.text('Ordered now'), findsOneWidget);
      await open(t, administrator, (_) => StayScreen(key: UniqueKey(), stayId: 'a1', now: () => _now), routes);
      expect(find.text('Ward rounds'), findsNothing);
      expect(find.text('Medicines'), findsNothing);
    });
  });

  group('handovers', () {
    Map<String, dynamic> item(String stay, String bed, String name, String risk) => {'admission_id': stay, 'bed': bed, 'patient': who('p$stay', name), 'risk': risk, 'situation': '$name sleeps', 'background': 'Pneumonia', 'assessment': 'Better', 'recommendation': 'Reading at noon'};
    Map<String, dynamic> handover([Map<String, dynamic> more = const {}]) => {
          'id': 'h1', 'shift': 'night', 'ward_name': 'General Ward', 'handed_over_at': at(4, 7), 'handed_over_by_name': 'Ada Obi', 'acknowledged_at': null, 'is_yours': false, 'patients_on_ward': 3, 'summary': 'Lift is broken',
          'items': [item('1', 'A1', 'Ann', 'none'), item('2', 'A2', 'Ben', 'high')], 'patients_without_item': [{...who('p3', 'Chi'), 'admission_id': '3', 'bed': 'A3'}], ...more,
        };

    testWidgets('the incoming nurse finds the waiting one, reads high risk first, and confirms it', (t) async {
      final rig = await openPart(t, nurse, 'Handovers', {'GET wards/w1/handovers': {'data': [handover()]}, 'GET ward-handovers/h1': {'data': handover()}, 'POST ward-handovers/h1/acknowledge': {'data': {}}});
      await press(t, find.text('Read the handover'));
      expect(t.getTopLeft(find.text('Ben')).dy, lessThan(t.getTopLeft(find.text('Ann')).dy), reason: 'High risk comes first.');
      expect(find.textContaining('Nothing was written about: A3, Chi.'), findsOneWidget);
      expect(find.text('Lift is broken'), findsOneWidget);
      rig.server.routes['GET ward-handovers/h1'] = (r) => json({'data': handover({'acknowledged_at': at(4, 10), 'acknowledged_by_name': 'Ngozi Eze'})});
      await press(t, find.text('I have received this handover'));
      rig.server.last('POST ward-handovers/h1/acknowledge');
      expect(find.text('Received by Ngozi Eze'), findsOneWidget);
      expect(find.text('I have received this handover'), findsNothing);
    });

    testWidgets('whoever wrote it cannot receive it', (t) async {
      await open(t, nurse, (_) => HandoverScreen(handoverId: 'h1', now: () => _now), {'GET ward-handovers/h1': {'data': handover({'is_yours': true})}});
      expect(find.text('I have received this handover'), findsNothing);
      expect(find.textContaining('Somebody from the next shift confirms'), findsOneWidget);
    });

    testWidgets('writing one: the last text can be used again, who is left out is said, and a second one is not sent by accident', (t) async {
      Map<String, dynamic> draft(String? last) => {'data': {'ward_id': 'w1', 'ward_name': 'General Ward', 'last_handover_id': last, 'patients': [
            {'admission_id': '2', 'bed': 'A2', 'patient': who('p2', 'Ben'), 'last_item': null}, {'admission_id': '1', 'bed': 'A1', 'patient': who('p1', 'Ann'), 'last_item': {...item('1', 'A1', 'Ann', 'watch'), 'handed_over_at': at(3, 21)}},
          ]}};
      final rig = await openPart(t, nurse, 'Handovers', {'GET wards/w1/handovers': {'data': []}, 'GET wards/w1/handover-draft': draft(null), 'GET ward-handovers/h1': {'data': handover()}});
      await press(t, find.text('Write a handover'));
      expect(enabled(t, 'Choose the shift'), isFalse);
      await press(t, find.widgetWithText(ChoiceChip, 'Night'));
      expect(enabled(t, 'Write something first'), isFalse);
      await t.enterText(field('Situation'), 'Ann slept well');
      await t.pumpAndSettle();
      expect(enabled(t, 'Choose the risk for Ann'), isFalse, reason: 'She was watched closely: that does not end because nobody looked.');
      await t.enterText(field('Situation'), '');
      await t.pumpAndSettle();
      await press(t, find.text('Start from this text'));
      await t.enterText(field('Situation'), 'Ann slept well');
      await t.pumpAndSettle();
      expect(find.text('Patients (1 of 2 written)'), findsOneWidget);

      rig.server.routes['POST wards/w1/handovers'] = (r) => json({'error': {'code': 'handover_exists', 'message': 'A handover was sent from this ward while you were writing.'}}, 409);
      rig.server.routes['GET wards/w1/handover-draft'] = (r) => json(draft('h1'));
      await press(t, find.text('Send the handover'));
      expect(inDialog('Nothing is written about A2, Ben. The next shift is told that they were left out.'), findsOneWidget);
      await press(t, inDialog('Send it like this'));
      expect(sent(rig, 'POST wards/w1/handovers'), {'shift': 'night', 'last_handover_id': null, 'items': [{'admission_id': '1', 'risk': 'watch', 'situation': 'Ann slept well', 'background': 'Pneumonia', 'assessment': 'Better', 'recommendation': 'Reading at noon'}]});
      expect(find.text('Ann slept well'), findsOneWidget, reason: 'What was typed is still there.');
      await press(t, find.text('Read the other handover'));
      expect(find.text('Lift is broken'), findsOneWidget);
      await t.pageBack();
      await t.pumpAndSettle();
      rig.server.routes['POST wards/w1/handovers'] = (r) => json({'data': handover()}, 201);
      await press(t, find.text('Send the handover'));
      await press(t, inDialog('Send it like this'));
      expect(sent(rig, 'POST wards/w1/handovers')['last_handover_id'], 'h1');
      expect(find.textContaining('The handover is sent.'), findsOneWidget);
    });
  });
}

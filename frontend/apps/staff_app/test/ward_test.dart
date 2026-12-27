import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/core/parts.dart';
import 'package:salora_staff/core/ui.dart';
import 'package:salora_staff/features/encounters/encounter_screen.dart';
import 'package:salora_staff/features/patients/patient_detail_screen.dart';
import 'package:salora_staff/features/patients/patient_repository.dart';
import 'package:salora_staff/features/records/records_screens.dart' show deathPlaces;
import 'package:salora_staff/features/wards/stay_forms.dart';
import 'package:salora_staff/features/wards/stay_screen.dart';
import 'package:salora_staff/features/wards/ward_board_screen.dart';
import 'package:salora_staff/features/wards/ward_repository.dart';
import 'package:salora_staff/features/wards/ward_setup.dart';

import 'helpers.dart';

/// The wards: who is in which bed, and admitting, moving and discharging. What is offered to whom, what is sent, and what is said when the server refuses.
const doctor = ['patients.view', 'admissions.manage', 'encounters.manage', 'clinical-notes.sign', 'patient-history.view', 'vitals.record'];
const nurse = ['patients.view', 'admissions.manage', 'encounters.manage', 'nursing.manage', 'patient-history.view', 'vitals.record'];
const administrator = ['patients.view', 'admissions.manage', 'facilities.manage'];

final _now = DateTime(2027, 3, 4, 10);
const _who = {'id': 'p1', 'mrn': 'MRN-1', 'name': 'Bola Ade', 'date_of_birth': '1990-05-17', 'sex': 'female'};
final _patient = PatientSummary(id: 'p1', mrn: 'MRN-1', name: 'Bola Ade', dateOfBirth: '1990-05-17', sex: 'female', status: 'active', registeredFacilityId: 'f1');

Map<String, dynamic> stay([Map<String, dynamic> more = const {}]) => {
      'id': 'a1', 'number': 'ADM-000007', 'status': 'admitted', 'source': 'direct', 'facility_id': 'f1', 'ward_id': 'w1', 'ward_name': 'General Ward', 'bed_id': 'b2', 'bed_label': 'A2', 'patient_id': 'p1', 'patient': _who,
      'attending_name': 'Musa Bello', 'admitted_at': DateTime(2027, 3, 2, 9).toUtc().toIso8601String(), 'admitted_by_name': 'Ada Obi', 'reason': 'Severe malaria', ...more,
    };
Map<String, dynamic> bed(String id, String label, String status, {Map<String, dynamic>? admission, String? note}) => {'id': id, 'ward_id': 'w1', 'facility_id': 'f1', 'label': label, 'status': status, 'status_note': note, 'updated_at': DateTime(2027, 3, 4, 8).toUtc().toIso8601String(), 'admission': admission};
Map<String, dynamic> ward({String id = 'w1', String name = 'General Ward', int? rate = 1500000, bool active = true, List<Map<String, dynamic>>? beds}) => {'id': id, 'facility_id': 'f1', 'name': name, 'type': 'general', 'is_active': active, 'daily_rate_minor': rate, if (beds != null) 'beds': beds};
List<Map<String, dynamic>> four() => [bed('b10', 'A10', 'out_of_service', note: 'Broken rail'), bed('b1', 'A1', 'available'), bed('b2', 'A2', 'occupied', admission: stay()), bed('b3', 'A3', 'cleaning')];

void size(WidgetTester t) {
  t.view.physicalSize = const Size(900, 2600);
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
}

/// A server with one ward of four beds.
Future<Rig> hospital(List<String> may, {List<Map<String, dynamic>> Function()? beds}) async {
  final rig = await readyRig(may);
  final now = beds ?? four;
  rig.server.routes['GET wards'] = (r) => json({'data': [ward(), ward(id: 'w2', name: 'Surgical Ward', rate: null)]});
  rig.server.routes['GET admissions/occupancy'] = (r) => json({'data': {'w1': {for (final s in {for (final b in now()) b['status']}) s: now().where((b) => b['status'] == s).length}}});
  rig.server.routes['GET wards/w1'] = (r) => json({'data': ward(beds: now())});
  rig.server.routes['GET wards/w2'] = (r) => json({'data': ward(id: 'w2', name: 'Surgical Ward', beds: [])});
  rig.server.routes['GET beds'] = (r) => json({'data': [for (final b in now()) if (b['status'] == 'available') b, {...bed('s1', 'S1', 'available'), 'ward_id': 'w2'}]});
  rig.server.routes['GET patients/p1/medical-history'] = (r) => json({'data': {'allergies': []}});
  rig.server.routes['GET admissions'] = (r) => json({'data': []});
  rig.server.routes['GET admissions/attending'] = (r) => json({'data': [{'membership_id': 'm1', 'name': 'Musa Bello', 'is_you': may.contains('clinical-notes.sign')}, {'membership_id': 'm2', 'name': 'Ngozi Eze', 'is_you': false}]});
  rig.server.routes['GET admissions/a1'] = (r) => json({'data': stay({'bed_history': [
        {'bed_id': 'b1', 'bed_label': 'A1', 'ward_name': 'General Ward', 'event': 'assigned', 'occurred_at': DateTime(2027, 3, 2, 9).toUtc().toIso8601String()},
        {'bed_id': 'b1', 'bed_label': 'A1', 'ward_name': 'General Ward', 'event': 'vacated', 'occurred_at': DateTime(2027, 3, 3, 9).toUtc().toIso8601String()},
        {'bed_id': 'b2', 'bed_label': 'A2', 'ward_name': 'General Ward', 'event': 'assigned', 'occurred_at': DateTime(2027, 3, 3, 9).toUtc().toIso8601String()},
      ]})});
  rig.server.routes['GET admissions/a1/bed-days'] = (r) => json({'data': {'days': 3, 'total_minor': 4500000, 'unbilled_days': 2, 'unbilled_minor': 3000000, 'unpriced_days': 0}});
  return rig;
}

Future<Rig> openBoard(WidgetTester t, List<String> may, {List<Map<String, dynamic>> Function()? beds, Duration? every}) async {
  size(t);
  final rig = await hospital(may, beds: beds);
  await t.pumpWidget(appWith(rig.session, WardBoardScreen(key: UniqueKey(), now: () => _now, lookEvery: every)));
  await t.pumpAndSettle();
  return rig;
}

Future<Rig> openStay(WidgetTester t, List<String> may, [Map<String, dynamic>? instead]) async {
  size(t);
  final rig = await hospital(may);
  if (instead != null) rig.server.routes['GET admissions/a1'] = (r) => json({'data': instead});
  await t.pumpWidget(appWith(rig.session, StayScreen(stayId: 'a1', now: () => _now)));
  await t.pumpAndSettle();
  return rig;
}

Future<void> press(WidgetTester t, Finder f) async {
  await t.ensureVisible(f.first);
  await t.tap(f.first);
  await t.pumpAndSettle();
}

Map<String, dynamic> sent(Rig rig, String route) => jsonDecodeMap(rig.server.last(route).body);
Finder inDialog(String text) => find.descendant(of: find.byType(AlertDialog), matching: find.text(text));
Finder button(String label) => find.ancestor(of: find.text(label), matching: find.bySubtype<ButtonStyleButton>());
bool enabled(WidgetTester t, String label) => t.widget<ButtonStyleButton>(find.ancestor(of: find.text(label), matching: find.bySubtype<ButtonStyleButton>()).first).enabled;

void main() {
  group('the board', () {
    testWidgets('shows every bed in the order they stand, who is in it and what state it is in', (t) async {
      await openBoard(t, nurse);
      final rows = t.widgetList<RowCard>(find.byType(RowCard)).toList();
      expect([for (final r in rows) (r.leading! as BedTag).label], ['A1', 'A2', 'A3', 'A10']);
      expect([for (final r in rows) (r.pills.single as Pill).text], ['Free', 'Occupied', 'Being cleaned', 'Out of use']);
      expect(rows[1].title, 'Bola Ade');
      expect(rows[1].text, 'MRN-1 · 36 years · female\nResponsible: Musa Bello');
      expect((rows[1].trailing! as Text).data, 'Day 3', reason: 'The day of admission is day 1.');
      expect(rows[3].text, startsWith('Broken rail\nSince 2027-03-04 08:00'));
      expect(find.textContaining('malaria'), findsNothing, reason: 'Why someone is here is not for a list on a desk.');
      expect([for (final c in t.widgetList<ChoiceChip>(find.byType(ChoiceChip))) (c.label as Text).data], ['All beds (4)', 'Patients (1)', 'Free (1)', 'Not ready (2)']);
      await press(t, find.text('Free (1)'));
      expect(find.byType(RowCard), findsOneWidget);
    });

    testWidgets('someone who only looks is offered nothing to do; someone who may not see patients gets no names', (t) async {
      await openBoard(t, const ['encounters.manage', 'patients.view']);
      expect(find.text('Admit here'), findsNothing);
      expect(find.text('Bed is ready'), findsNothing);
      expect(find.text('Admit a patient'), findsNothing);

      await openBoard(t, const ['facilities.manage'], beds: () => [bed('b2', 'A2', 'occupied', admission: stay({'patient': null}))]);
      final row = t.widget<RowCard>(find.byType(RowCard));
      expect([row.title, row.text, row.onTap], ['Occupied', '', null]);
    });

    testWidgets('a cleaned bed is made free, and a bed is taken out of use only with a reason', (t) async {
      var beds = four();
      final rig = await openBoard(t, nurse, beds: () => beds);
      rig.server.routes['POST beds/b3/status'] = (r) {
        beds = [for (final b in beds) b['id'] == 'b3' ? bed('b3', 'A3', 'available') : b];
        return json({'data': beds.last});
      };
      await press(t, find.text('Bed is ready'));
      expect(sent(rig, 'POST beds/b3/status'), {'status': 'available'});
      expect(find.text('Being cleaned'), findsNothing);

      rig.server.routes['POST beds/b1/status'] = (r) => json({'data': beds.first});
      await press(t, find.byTooltip('More for bed A1'));
      await press(t, find.text('Take out of use'));
      expect(t.widget<FilledButton>(find.descendant(of: find.byType(AlertDialog), matching: find.byType(FilledButton))).enabled, isFalse);
      await press(t, inDialog('Broken'));
      await press(t, inDialog('Take out of use'));
      expect(sent(rig, 'POST beds/b1/status'), {'status': 'out_of_service', 'note': 'Broken'});
    });

    testWidgets('a refusal is said on the bed it is about, and the ward is shown as it is now', (t) async {
      var beds = four();
      final rig = await openBoard(t, nurse, beds: () => beds);
      rig.server.routes['POST beds/b3/status'] = (r) {
        beds = [for (final b in beds) b['id'] == 'b3' ? bed('b3', 'A3', 'occupied', admission: stay({'id': 'a2', 'patient': {..._who, 'name': 'Musa Bello'}})) : b];
        return json({'error': {'code': 'invalid_bed_transition', 'message': 'A occupied bed cannot be set to available.'}}, 409);
      };
      await press(t, find.text('Bed is ready'));
      final row = t.widgetList<RowCard>(find.byType(RowCard)).elementAt(2);
      expect(row.title, 'Musa Bello');
      expect(row.text, startsWith('A occupied bed cannot be set to available.'));
    });

    testWidgets('a change is announced, and the beds do not move until it is asked for', (t) async {
      var beds = four();
      await openBoard(t, nurse, beds: () => beds, every: const Duration(minutes: 1));
      await t.pump(const Duration(minutes: 1));
      await t.pumpAndSettle();
      expect(find.textContaining('The ward has changed'), findsNothing, reason: 'nothing is different');
      beds = [for (final b in beds) b['id'] == 'b2' ? bed('b2', 'A2', 'cleaning') : b];
      await t.pump(const Duration(minutes: 1));
      await t.pumpAndSettle();
      expect(find.text('Bola Ade'), findsOneWidget);
      await press(t, find.textContaining('The ward has changed'));
      expect(find.text('Bola Ade'), findsNothing);
      expect(find.textContaining('The ward has changed'), findsNothing);
    });

    testWidgets('another ward can be chosen; one without beds says so', (t) async {
      await openBoard(t, nurse);
      expect(find.text('General Ward (1 of 4 free)'), findsOneWidget);
      await press(t, find.byType(DropdownButtonFormField<String>));
      await press(t, find.textContaining('Surgical Ward').last);
      expect(find.text('Surgical Ward has no beds yet.'), findsOneWidget);
      expect(find.text('Add beds'), findsNothing);
    });

    testWidgets('a hospital without wards says who sets them up, and lets that person do it', (t) async {
      size(t);
      Future<Rig> open(List<String> may) async {
        final rig = await readyRig(may);
        rig.server.routes['GET wards'] = (r) => json({'data': []});
        rig.server.routes['GET admissions/occupancy'] = (r) => json({'data': []});
        rig.server.routes['GET facilities'] = (r) => json({'data': [{'id': 'f1', 'name': 'Main'}]});
        await t.pumpWidget(appWith(rig.session, WardBoardScreen(key: UniqueKey(), lookEvery: null)));
        await t.pumpAndSettle();
        return rig;
      }

      await open(nurse);
      expect(find.text('An administrator adds the wards and their beds.'), findsOneWidget);
      expect(find.text('Add a ward'), findsNothing);
      expect(find.text('Admit a patient'), findsNothing);

      final rig = await open(administrator);
      rig.server.routes['POST wards'] = (r) => json({'data': ward()}, 201);
      await press(t, find.text('Add a ward'));
      await t.enterText(find.widgetWithText(TextField, 'Name of the ward'), ' Maternity ');
      await t.enterText(find.widgetWithText(TextField, 'Price per day in naira (optional)'), 'lots');
      await t.pumpAndSettle();
      expect(enabled(t, 'Add the ward'), isFalse);
      await t.enterText(find.widgetWithText(TextField, 'Price per day in naira (optional)'), '15,000');
      await t.pumpAndSettle();
      await press(t, find.text('Add the ward'));
      expect(sent(rig, 'POST wards'), {'facility_id': 'f1', 'name': 'Maternity', 'type': 'general', 'daily_rate_minor': 1500000});
    });

    testWidgets('beds are added after the ones that are there, and a ward with patients cannot be closed', (t) async {
      final rig = await openBoard(t, administrator);
      rig.server.routes['POST wards/w1/beds'] = (r) => json({'data': []}, 201);
      await press(t, find.byTooltip('Set up wards and beds'));
      await press(t, find.text('Add beds to General Ward'));
      expect(find.textContaining('This adds A11 to A14.'), findsOneWidget);
      await t.enterText(find.widgetWithText(TextField, 'How many beds'), '2');
      await t.pumpAndSettle();
      await press(t, find.text('Add 2 beds'));
      expect(sent(rig, 'POST wards/w1/beds'), {'labels': ['A11', 'A12']});

      rig.server.routes['PATCH wards/w1'] = (r) => json({'error': {'code': 'conflict', 'message': 'Move or discharge the patients in this ward before closing it.'}}, 409);
      await press(t, find.byTooltip('Set up wards and beds'));
      await press(t, find.text('Close General Ward'));
      await press(t, find.text('Close the ward'));
      expect(inDialog('Move or discharge the patients in this ward before closing it.'), findsOneWidget);
    });

    testWidgets('a failure is said and can be retried', (t) async {
      size(t);
      final rig = await hospital(nurse);
      final fine = rig.server.routes['GET wards']!;
      rig.server.routes['GET wards'] = (r) => json({'error': {'code': 'module', 'message': 'Admissions are not part of your plan.'}}, 403);
      await t.pumpWidget(appWith(rig.session, WardBoardScreen(now: () => _now, lookEvery: null)));
      await t.pumpAndSettle();
      expect(find.byType(ErrorBanner), findsOneWidget);
      expect(find.byType(Placeholders), findsNothing);
      rig.server.routes['GET wards'] = fine;
      await press(t, find.byTooltip('Refresh'));
      expect(find.byType(RowCard), findsNWidgets(4));
    });
  });

  group('admitting', () {
    testWidgets('from a free bed: the patient is chosen, the reason written, and the stay is shown', (t) async {
      final rig = await openBoard(t, doctor);
      rig.server.routes['GET patients'] = (r) => json({'data': [{..._who, 'status': 'active'}]});
      rig.server.routes['POST admissions'] = (r) => json({'data': stay()}, 201);
      await press(t, find.text('Admit here'));
      await t.enterText(find.byType(TextField), 'Bola');
      await t.testTextInput.receiveAction(TextInputAction.search);
      await t.pumpAndSettle();
      await press(t, find.text('Bola Ade'));
      expect(find.byType(AdmitScreen), findsOneWidget);
      expect(find.text('None recorded'), findsOneWidget, reason: 'Allergies stand beside the name before a bed is given.');
      expect(enabled(t, 'Write the reason first'), isFalse);
      expect(find.text('Musa Bello (you)'), findsOneWidget);
      await t.enterText(find.widgetWithText(TextField, 'Reason for admission'), 'Severe malaria');
      await t.pumpAndSettle();
      await press(t, find.text('Admit to General Ward, bed A1'));
      expect(sent(rig, 'POST admissions'), {'patient_id': 'p1', 'bed_id': 'b1', 'source': 'direct', 'reason': 'Severe malaria', 'attending_membership_id': 'm1'});
      expect(find.byType(StayScreen), findsOneWidget);
      expect(find.text('Bola Ade is admitted to General Ward, bed A1.'), findsOneWidget);
      await t.pageBack();
      await t.pumpAndSettle();
      expect(find.byType(WardBoardScreen), findsOneWidget);
    });

    Future<Rig> open(WidgetTester t, List<String> may, {Map<String, dynamic>? already, PatientSummary? patient}) async {
      size(t);
      final rig = await hospital(may);
      if (already != null) rig.server.routes['GET admissions'] = (r) => json({'data': [already]});
      await t.pumpWidget(appWith(rig.session, AdmitScreen(patient: patient ?? _patient, wardId: 'w1', bedId: 'b1')));
      await t.pumpAndSettle();
      return rig;
    }

    testWidgets('a nurse is not taken for the responsible doctor', (t) async {
      final rig = await open(t, nurse);
      expect(find.text('Not decided yet'), findsOneWidget);
      rig.server.routes['POST admissions'] = (r) => json({'data': stay()}, 201);
      await t.enterText(find.widgetWithText(TextField, 'Reason for admission'), 'Severe malaria');
      await t.pumpAndSettle();
      await press(t, find.text('Admit to General Ward, bed A1'));
      expect(sent(rig, 'POST admissions').containsKey('attending_membership_id'), isFalse);
    });

    testWidgets('a bed someone else just took is not kept, and nothing typed is lost', (t) async {
      final rig = await open(t, nurse);
      await t.enterText(find.widgetWithText(TextField, 'Reason for admission'), 'Severe malaria');
      await t.pumpAndSettle();
      rig.server.routes['POST admissions'] = (r) {
        rig.server.routes['GET beds'] = (r) => json({'data': [{...bed('s1', 'S1', 'available'), 'ward_id': 'w2'}]});
        return json({'error': {'code': 'bed_unavailable', 'message': 'That bed is not available.'}}, 409);
      };
      await press(t, find.text('Admit to General Ward, bed A1'));
      expect(find.text('That bed is not available.'), findsOneWidget);
      expect(enabled(t, 'Choose a bed'), isFalse);
      expect(find.widgetWithText(TextField, 'Severe malaria'), findsOneWidget);
      await press(t, find.widgetWithText(ChoiceChip, 'S1'));
      expect(enabled(t, 'Admit to Surgical Ward, bed S1'), isTrue);
    });

    testWidgets('someone who is already in a bed is not admitted again', (t) async {
      await open(t, nurse, already: stay());
      expect(find.text('Bola Ade is already admitted: General Ward, bed A2.'), findsOneWidget);
      expect(find.byType(BedPicker), findsNothing);
      expect(find.text('Open this stay'), findsOneWidget);
    });

    testWidgets('nobody is admitted with a record that is not active', (t) async {
      await open(t, nurse, patient: PatientSummary(id: 'p1', mrn: 'MRN-1', name: 'Bola Ade', dateOfBirth: '1990-05-17', sex: 'female', status: 'deceased'));
      expect(find.byType(BedPicker), findsNothing);
      expect(find.textContaining('This record is not active'), findsOneWidget);
    });

    testWidgets('no free bed is said plainly', (t) async {
      size(t);
      final rig = await hospital(nurse);
      rig.server.routes['GET beds'] = (r) => json({'data': []});
      await t.pumpWidget(appWith(rig.session, AdmitScreen(patient: _patient)));
      await t.pumpAndSettle();
      expect(find.textContaining('No bed is free.'), findsOneWidget);
    });

    testWidgets('a visit that ends with "admitted" goes on to the bed, and the stay belongs to that visit', (t) async {
      size(t);
      final rig = await hospital([...doctor, 'clinical-notes.view']);
      Map<String, dynamic> visit(String status) => {'id': 'e1', 'patient_id': 'p1', 'facility_id': 'f1', 'type': 'outpatient', 'status': status, 'started_at': '2027-03-02T07:00:00Z', 'notes': [], 'vitals': [], 'diagnoses': [], 'prescriptions': [], 'referrals': []};
      rig.server.routes['GET encounters/e1'] = (r) => json({'data': visit('open')});
      rig.server.routes['POST encounters/e1/complete'] = (r) => json({'data': visit('completed')});
      rig.server.routes['POST admissions'] = (r) => json({'data': stay()}, 201);
      await t.pumpWidget(appWith(rig.session, EncounterScreen(patient: _patient, encounterId: 'e1')));
      await t.pumpAndSettle();
      await press(t, find.text('Complete visit'));
      await press(t, find.text('Discharged'));
      await press(t, find.text('Admitted').last);
      await press(t, inDialog('Complete'));
      expect(find.byType(AdmitScreen), findsOneWidget);
      await t.enterText(find.widgetWithText(TextField, 'Reason for admission'), 'Severe malaria');
      await press(t, find.widgetWithText(ChoiceChip, 'A1'));
      await press(t, find.text('Admit to General Ward, bed A1'));
      expect(sent(rig, 'POST admissions'), containsPair('encounter_id', 'e1'));
      expect(sent(rig, 'POST admissions'), containsPair('source', 'appointment'));
    });
  });

  group('a stay', () {
    testWidgets('says who, where, why, since when and what is owed for the bed', (t) async {
      await openStay(t, doctor);
      final header = t.widget<PatientHeader>(find.byType(PatientHeader));
      expect(header.lines, ['MRN-1 · 36 years · female', 'ADM-000007']);
      expect([for (final p in header.pills) (p as Pill).text], ['General Ward, bed A2', 'Day 3']);
      expect(find.text('Severe malaria'), findsOneWidget);
      expect(find.text('Responsible: Musa Bello'), findsOneWidget);
      expect(find.text('General Ward, bed A2\nSince 2027-03-03 09:00'), findsOneWidget);
      expect(find.text('General Ward, bed A1\n2027-03-02 09:00 to 2027-03-03 09:00'), findsOneWidget);
      expect(find.text('₦45,000.00'), findsOneWidget);
      expect(find.text('Not on a bill yet (2 days)'), findsOneWidget);
    });

    testWidgets('someone who runs the beds is told that the reason is not theirs to read', (t) async {
      await openStay(t, administrator, stay({'reason': null}));
      expect(find.text('Only the people who treat the patient can read this.'), findsOneWidget);
      expect(find.text('Record vital signs'), findsNothing);
    });

    testWidgets('on a phone the reason comes before the charges, and the price of a ward is written in full', (t) async {
      await openStay(t, nurse);
      t.view.physicalSize = const Size(375, 3000);
      await t.pumpAndSettle();
      double top(String words) => t.getTopLeft(find.text(words)).dy;
      expect(top('Reason for admission'), lessThan(top('Bed charges')));
      await press(t, find.text('Move to another bed'));
      expect(t.renderObject<RenderParagraph>(find.text('₦15,000.00 a day')).didExceedMaxLines, isFalse);
      await press(t, find.byType(DropdownButtonFormField<String>));
      await press(t, find.textContaining('Surgical Ward').last);
      expect(find.text('No price per day is set'), findsOneWidget);
    });

    testWidgets('moving offers free beds of the same facility, says what it costs, and reports the move', (t) async {
      final rig = await openStay(t, nurse);
      rig.server.routes['POST admissions/a1/transfer'] = (r) => json({'data': stay()});
      await press(t, find.text('Move to another bed'));
      expect(rig.server.last('GET beds').url.queryParameters, {'status': 'available', 'facility_id': 'f1'});
      expect(enabled(t, 'Choose a bed'), isFalse);
      await press(t, find.byType(DropdownButtonFormField<String>));
      await press(t, find.textContaining('Surgical Ward').last);
      await press(t, find.widgetWithText(ChoiceChip, 'S1'));
      expect(find.textContaining('Surgical Ward has no price per day'), findsOneWidget);
      await press(t, find.text('Move to Surgical Ward, bed S1'));
      expect(sent(rig, 'POST admissions/a1/transfer'), {'bed_id': 's1'});
      expect(find.text('Moved to Surgical Ward, bed S1. Bed A2 is waiting to be cleaned.'), findsOneWidget);
    });

    testWidgets('a move that is refused is explained and the free beds are looked up again', (t) async {
      final rig = await openStay(t, nurse);
      rig.server.routes['POST admissions/a1/transfer'] = (r) => json({'error': {'code': 'bed_unavailable', 'message': 'That bed is not available.'}}, 409);
      await press(t, find.text('Move to another bed'));
      await press(t, find.widgetWithText(ChoiceChip, 'A1'));
      await press(t, find.text('Move to General Ward, bed A1'));
      expect(find.text('That bed is not available.'), findsOneWidget);
      expect(enabled(t, 'Choose a bed'), isFalse);
      expect(rig.server.requests.where((r) => r.method == 'GET' && r.url.path.endsWith('/beds')), hasLength(2));
    });

    testWidgets('a discharge asks first, warns when no summary is written, and sends what was written', (t) async {
      final rig = await openStay(t, nurse);
      rig.server.routes['POST admissions/a1/discharge'] = (r) => json({'data': stay({'status': 'discharged'})});
      await press(t, find.text('Discharge'));
      expect(find.widgetWithText(ChoiceChip, 'Died'), findsNothing, reason: 'Only a doctor records a death.');
      expect(enabled(t, 'Choose how the stay ends'), isFalse);
      await press(t, find.widgetWithText(ChoiceChip, 'Went home'));
      await press(t, button('Discharge'));
      expect(find.textContaining('No summary has been written'), findsOneWidget);
      await press(t, inDialog('Back'));
      expect(rig.server.requests.where((r) => r.url.path.endsWith('/discharge')), isEmpty);
      await t.enterText(find.widgetWithText(TextField, 'Summary'), ' Well, review in two weeks ');
      await press(t, button('Discharge'));
      expect(find.textContaining('No summary has been written'), findsNothing);
      await press(t, inDialog('Discharge'));
      expect(sent(rig, 'POST admissions/a1/discharge'), {'type': 'discharged', 'summary': 'Well, review in two weeks'});
      expect(find.text('Bola Ade is discharged. Bed A2 is waiting to be cleaned.'), findsOneWidget);
    });

    testWidgets('a death needs its time and says what it closes', (t) async {
      size(t);
      final rig = await hospital(doctor);
      final today = DateTime.now();
      rig.server.routes['GET admissions/a1'] = (r) => json({'data': stay({'admitted_at': today.subtract(const Duration(days: 2)).toUtc().toIso8601String()})});
      rig.server.routes['POST admissions/a1/discharge'] = (r) => json({'data': stay({'status': 'discharged'})});
      await t.pumpWidget(appWith(rig.session, const StayScreen(stayId: 'a1')));
      await t.pumpAndSettle();
      await press(t, find.text('Discharge'));
      await press(t, find.widgetWithText(ChoiceChip, 'Died'));
      expect(t.widgetList<ButtonStyleButton>(button('Choose the time of death')).map((b) => b.enabled), [true, false], reason: 'the calendar can be opened, the death not yet recorded');
      await press(t, find.byIcon(Icons.schedule));
      await press(t, find.text('OK'));
      await press(t, find.text('OK'));
      await press(t, button('Record the death'));
      expect(find.textContaining('open visits, appointments and prescriptions are closed'), findsOneWidget);
      await press(t, inDialog('Record the death'));
      final body = sent(rig, 'POST admissions/a1/discharge');
      expect(body['type'], 'deceased');
      expect(body['died_at'], endsWith('Z'));
    });

    testWidgets('a stay that has ended keeps its summary and offers no more moves', (t) async {
      await openStay(t, doctor, stay({'status': 'discharged', 'discharge_type': 'lama', 'discharge_summary': 'Left before the drip was finished', 'discharged_at': DateTime(2027, 3, 3, 18).toUtc().toIso8601String(), 'discharged_by_name': 'Ada Obi'}));
      expect(find.text('Left before the drip was finished'), findsOneWidget);
      expect(find.text('Left against medical advice · 2027-03-03 18:00 · recorded by Ada Obi'), findsOneWidget);
      expect(find.text('2 days'), findsOneWidget);
      expect(find.text('Move to another bed'), findsNothing);
      expect(find.text('Discharge'), findsNothing);
    });
  });

  group('the patient page', () {
    Future<Rig> open(WidgetTester t, List<String> may, List<Map<String, dynamic>>? stays) async {
      size(t);
      final rig = await hospital(may);
      rig.server.routes['GET patients/p1'] = (r) => json({'data': {..._who, 'status': 'active'}});
      rig.server.routes['GET admissions'] = (r) => stays == null ? json({'error': {'code': 'x', 'message': 'no'}}, 500) : json({'data': stays});
      await t.pumpWidget(appWith(rig.session, PatientDetailScreen(key: UniqueKey(), patient: _patient)));
      await t.pumpAndSettle();
      return rig;
    }

    testWidgets('says when someone is in a bed, and leads to the stay', (t) async {
      await open(t, nurse, [stay()]);
      expect(find.text('In hospital: General Ward, bed A2'), findsOneWidget);
      expect(find.text('Admit to a ward'), findsNothing);
      await press(t, find.text('Current hospital stay'));
      expect(find.byType(StayScreen), findsOneWidget);
    });

    testWidgets('offers to admit someone who is not in a bed, to those who may', (t) async {
      await open(t, nurse, const []);
      expect(find.text('Admit to a ward'), findsOneWidget);
      await press(t, find.text('Hospital stays'));
      expect(find.text('Never admitted here.'), findsOneWidget);
    });

    testWidgets('someone who does not work on the wards is told nothing about stays', (t) async {
      final rig = await open(t, const ['patients.view'], const []);
      expect(find.text('Hospital stays'), findsNothing);
      expect(rig.server.requests.where((r) => r.url.path.endsWith('/admissions')), isEmpty);
    });

    testWidgets('without an answer it claims neither', (t) async {
      await open(t, nurse, null);
      expect(find.textContaining('In hospital'), findsNothing);
      expect(find.text('Admit to a ward'), findsNothing);
    });
  });

  test('beds are read in the order they stand, and an age in the unit staff use', () {
    expect(['A10', 'A2', 'Side room', 'a1', 'B1']..sort(byLabel), ['a1', 'A2', 'A10', 'B1', 'Side room']);
    expect([for (final d in ['2027-03-04', '2027-02-20', '2027-01-04', '2025-04-01', '2025-03-04', '1990-03-05', '2028-01-01', '']) ageText(d, _now)], ['0 days', '12 days', '2 months', '23 months', '2 years', '36 years', null, null]);
    expect(bedLabels('A', 2, [Bed(id: '1', label: 'A9', status: 'available'), Bed(id: '2', label: 'B40', status: 'available')]), ['A10', 'A11']);
    expect(bedLabels('Bed ', 1, const []), ['Bed 1']);
  });

  // The fake server above accepts any word. These are read from the real one, so a word it does not know is found here and not by a nurse.
  test('the choices on screen are the ones the server knows', () {
    String server(String path) => File('../../../backend/app/$path').readAsStringSync();
    List<String> after(String text, String mark) {
      final from = text.indexOf(mark);
      expect(from, isNot(-1), reason: mark);
      final open = text.indexOf('[', from + mark.length - 1);
      return [for (final m in RegExp("'([a-z_]+)'").allMatches(text.substring(open, text.indexOf(']', open)))) m[1]!];
    }

    final wards = server('Http/Controllers/Api/V1/AdmissionController.php');
    expect({for (final t in wardTypes) t.$1}, after(wards, "'type' => ['required', Rule::in([").toSet());
    expect({for (final t in admissionSources) t.$1}, after(wards, "'source' => ['required', Rule::in([").toSet());
    expect({for (final t in dischargeTypes) t.$1}, after(wards.substring(wards.indexOf('function discharge(')), "'type' => ['required', Rule::in([").toSet());
    expect(deathPlaces.keys.toSet(), after(server('Modules/Clinical/Services/DeathService.php'), 'PLACES = [').toSet());
  });
}

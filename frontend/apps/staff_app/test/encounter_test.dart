import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/features/encounters/encounter_list_screen.dart';
import 'package:salora_staff/features/encounters/encounter_repository.dart';
import 'package:salora_staff/features/encounters/encounter_screen.dart';
import 'package:salora_staff/features/encounters/note_screen.dart';
import 'package:salora_staff/features/patients/patient_repository.dart';

import 'helpers.dart';

final _patient = PatientSummary(id: 'p1', mrn: 'MRN-1', name: 'Ada Okafor', dateOfBirth: '1990-01-01', sex: 'female', status: 'active', registeredFacilityId: 'f1');

Map<String, dynamic> enc(String id, String status, {String type = 'outpatient', String? disposition, String? complaint, List<Map<String, dynamic>> notes = const [], List<Map<String, dynamic>> vitals = const [], List<Map<String, dynamic>> diagnoses = const []}) => {
      'id': id, 'patient_id': 'p1', 'facility_id': 'f1', 'type': type, 'status': status, 'started_at': '2027-03-02T07:00:00Z', 'ended_at': status == 'open' ? null : '2027-03-02T08:00:00Z', 'disposition': disposition,
      'chief_complaint': complaint, 'presenting_symptoms': null, 'follow_up_instructions': null, 'diagnoses': diagnoses, 'vital_signs': vitals, 'notes': notes, 'prescriptions': [], 'referrals': [],
    };

Map<String, dynamic> noteHeader(String id, String type, {bool signed = false, int version = 1}) => {'id': id, 'type': type, 'author_user_id': 'u1', 'latest_version_no': version, 'signed': signed};

Map<String, dynamic> note(String id, String type, String content, {bool signed = false, int version = 1, List<Map<String, dynamic>>? versions, List<Map<String, dynamic>> amendments = const []}) => {
      'id': id, 'encounter_id': 'e1', 'patient_id': 'p1', 'type': type, 'latest_version_no': version, 'signed': signed, 'content': content,
      'versions': versions ?? [{'version_no': version, 'kind': 'draft', 'content': content, 'created_at': '2027-03-02T07:30:00Z', 'signed_at': signed ? '2027-03-02T07:40:00Z' : null}],
      'amendments': amendments,
    };

const _doctor = ['patients.view', 'clinical-notes.view', 'clinical-notes.write', 'clinical-notes.sign', 'encounters.manage', 'vitals.record'];

void setSize(WidgetTester t) {
  t.view.physicalSize = const Size(800, 3000);
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
}

Future<void> openList(WidgetTester t, Rig rig, {PatientSummary? patient}) async {
  setSize(t);
  await t.pumpWidget(appWith(rig.session, EncounterListScreen(key: UniqueKey(), patient: patient ?? _patient)));
  await t.pumpAndSettle();
}

Future<void> openEncounter(WidgetTester t, Rig rig) async {
  setSize(t);
  await t.pumpWidget(appWith(rig.session, EncounterScreen(key: UniqueKey(), patient: _patient, encounterId: 'e1')));
  await t.pumpAndSettle();
}

Future<void> openNote(WidgetTester t, Rig rig) async {
  setSize(t);
  await t.pumpWidget(appWith(rig.session, NoteScreen(key: UniqueKey(), noteId: 'n1')));
  await t.pumpAndSettle();
}

void main() {
  group('reading the server answers', () {
    test('a visit with its notes, readings and diagnoses', () {
      final d = EncounterDetail.fromJson(enc('e1', 'open', complaint: 'Cough', notes: [noteHeader('n1', 'soap', signed: true, version: 2)], vitals: [
        {'recorded_at': '2027-03-02T07:10:00Z', 'pulse_bpm': 80}
      ], diagnoses: [
        {'description': 'Malaria', 'is_primary': true}
      ]));
      expect(d.summary.isOpen, true);
      expect(d.chiefComplaint, 'Cough');
      expect(d.notes.single.signed, true);
      expect(d.notes.single.latestVersionNo, 2);
      expect(d.vitals.single.summary, contains('80'));
      expect(d.diagnoses, ['Malaria (primary)']);
    });

    test('labels fall back to the raw value for kinds this version does not know', () {
      expect(noteTypeLabel('soap'), 'SOAP note');
      expect(noteTypeLabel('new_kind'), 'new_kind');
      expect(dispositionLabel('left_ama'), 'Left against advice');
      expect(dispositionLabel(null), '');
    });
  });

  group('a patient\'s visits', () {
    testWidgets('lists them newest first with their state, or says there are none', (t) async {
      final rig = await readyRig(_doctor);
      rig.server.routes['GET encounters'] = (r) => json({'data': [enc('e2', 'open'), enc('e1', 'completed', disposition: 'discharged', type: 'emergency')]});
      await openList(t, rig);
      expect(find.text('Outpatient visit'), findsOneWidget);
      expect(find.text('Emergency visit'), findsOneWidget);
      expect(find.textContaining('Open'), findsOneWidget);
      expect(find.textContaining('Discharged'), findsOneWidget);
      expect(rig.server.last('GET encounters').url.queryParameters['patient_id'], 'p1');

      final none = await readyRig(_doctor);
      none.server.routes['GET encounters'] = (r) => json({'data': []});
      await openList(t, none);
      expect(find.text('No visits yet.'), findsOneWidget);
    });

    testWidgets('starting a visit needs encounters.manage, sends the facility, kind and reason, and opens the visit', (t) async {
      final rig = await readyRig(_doctor);
      rig.server.routes['GET encounters'] = (r) => json({'data': []});
      rig.server.routes['POST encounters'] = (r) => json({'data': enc('e1', 'open', complaint: 'Cough')}, 201);
      rig.server.routes['GET encounters/e1'] = (r) => json({'data': enc('e1', 'open', complaint: 'Cough')});
      await openList(t, rig);
      await t.tap(find.text('Start a visit'));
      await t.pumpAndSettle();
      await t.enterText(find.widgetWithText(TextField, 'Reason for the visit (optional)'), ' Cough ');
      await t.tap(find.widgetWithText(FilledButton, 'Start'));
      await t.pumpAndSettle();
      expect(jsonDecodeMap(rig.server.last('POST encounters').body), {'patient_id': 'p1', 'facility_id': 'f1', 'type': 'outpatient', 'chief_complaint': 'Cough'});
      expect(find.text('Cough'), findsOneWidget, reason: 'The new visit is open on screen.');

      final nurse = await readyRig(['patients.view', 'clinical-notes.view']);
      nurse.server.routes['GET encounters'] = (r) => json({'data': []});
      await openList(t, nurse);
      expect(find.text('Start a visit'), findsNothing);
    });

    testWidgets('a patient with no registration facility cannot start a visit, and is told why', (t) async {
      final rig = await readyRig(_doctor);
      rig.server.routes['GET encounters'] = (r) => json({'data': []});
      await openList(t, rig, patient: PatientSummary(id: 'p1', mrn: 'M', name: 'Ada Okafor', dateOfBirth: '1990-01-01', sex: 'female', status: 'active'));
      await t.tap(find.text('Start a visit'));
      await t.pumpAndSettle();
      expect(find.textContaining('no registration facility'), findsOneWidget);
      expect(find.byType(AlertDialog), findsNothing);
    });
  });

  group('one visit', () {
    testWidgets('shows what happened and, for an open visit, what the person may do', (t) async {
      final rig = await readyRig(_doctor);
      rig.server.routes['GET encounters/e1'] = (r) => json({'data': enc('e1', 'open', complaint: 'Cough', notes: [noteHeader('n1', 'soap'), noteHeader('n2', 'progress', signed: true, version: 3)], vitals: [
            {'recorded_at': '2027-03-02T07:10:00Z', 'pulse_bpm': 80, 'temperature_c': 37.2}
          ], diagnoses: [
            {'description': 'Malaria', 'is_primary': false}
          ])});
      await openEncounter(t, rig);
      expect(find.text('Cough'), findsOneWidget);
      expect(find.text('Notes (2)'), findsOneWidget);
      expect(find.text('Draft · version 1'), findsOneWidget);
      expect(find.text('Signed · version 3'), findsOneWidget);
      expect(find.textContaining('Pulse 80'), findsOneWidget);
      expect(find.text('• Malaria'), findsOneWidget);
      for (final label in ['Add a note', 'Record vital signs', 'Complete visit', 'Cancel visit']) {
        expect(find.text(label), findsOneWidget, reason: label);
      }
    });

    testWidgets('a closed visit offers nothing to change, and a reader sees no buttons', (t) async {
      final rig = await readyRig(_doctor);
      rig.server.routes['GET encounters/e1'] = (r) => json({'data': enc('e1', 'completed', disposition: 'discharged')});
      await openEncounter(t, rig);
      expect(find.textContaining('Completed'), findsOneWidget);
      expect(find.text('Add a note'), findsNothing);
      expect(find.text('Complete visit'), findsNothing);

      final reader = await readyRig(['patients.view', 'clinical-notes.view']);
      reader.server.routes['GET encounters/e1'] = (r) => json({'data': enc('e1', 'open')});
      await openEncounter(t, reader);
      expect(find.text('Add a note'), findsNothing);
      expect(find.text('Complete visit'), findsNothing);
      expect(find.text('Record vital signs'), findsNothing);
    });

    testWidgets('completing sends the outcome and follow-up, tells the person, and reloads', (t) async {
      final rig = await readyRig(_doctor);
      rig.server.routes['GET encounters/e1'] = (r) => json({'data': enc('e1', 'open')});
      rig.server.routes['POST encounters/e1/complete'] = (r) {
        rig.server.routes['GET encounters/e1'] = (r) => json({'data': enc('e1', 'completed', disposition: 'follow_up')});
        return json({'data': enc('e1', 'completed', disposition: 'follow_up')});
      };
      await openEncounter(t, rig);
      await t.tap(find.text('Complete visit'));
      await t.pumpAndSettle();
      await t.tap(find.text('Discharged'));
      await t.pumpAndSettle();
      await t.tap(find.text('Follow-up needed').last);
      await t.pumpAndSettle();
      await t.enterText(find.widgetWithText(TextField, 'Follow-up instructions (optional)'), 'Back in a week');
      await t.tap(find.widgetWithText(FilledButton, 'Complete'));
      await t.pumpAndSettle();
      expect(jsonDecodeMap(rig.server.last('POST encounters/e1/complete').body), {'disposition': 'follow_up', 'follow_up_instructions': 'Back in a week'});
      expect(find.text('The visit is completed.'), findsOneWidget);
      expect(find.textContaining('Completed'), findsWidgets);
      expect(find.text('Complete visit'), findsNothing);
    });

    testWidgets('cancelling needs a reason, and a refusal stays on screen after the reload', (t) async {
      final rig = await readyRig(_doctor);
      rig.server.routes['GET encounters/e1'] = (r) => json({'data': enc('e1', 'open')});
      rig.server.routes['POST encounters/e1/cancel'] = (r) => json({'error': {'code': 'conflict', 'message': 'A visit with recorded care cannot be cancelled.'}}, 409);
      await openEncounter(t, rig);
      await t.tap(find.text('Cancel visit'));
      await t.pumpAndSettle();
      final go = find.widgetWithText(FilledButton, 'Cancel visit');
      expect(t.widget<FilledButton>(go).onPressed, isNull);
      await t.enterText(find.byType(TextField), 'ab');
      await t.pump();
      expect(t.widget<FilledButton>(go).onPressed, isNull);
      await t.enterText(find.byType(TextField), 'Opened by mistake');
      await t.pump();
      await t.tap(go);
      await t.pumpAndSettle();
      expect(jsonDecodeMap(rig.server.last('POST encounters/e1/cancel').body)['reason'], 'Opened by mistake');
      expect(find.textContaining('cannot be cancelled'), findsOneWidget);
    });

    testWidgets('adding a note offers only the kinds this person may write, saves a draft and opens it', (t) async {
      final rig = await readyRig(['patients.view', 'clinical-notes.view', 'nursing.manage']);
      rig.server.routes['GET encounters/e1'] = (r) => json({'data': enc('e1', 'open')});
      rig.server.routes['POST encounters/e1/notes'] = (r) => json({'data': note('n1', 'nursing', 'Patient comfortable')}, 201);
      rig.server.routes['GET clinical-notes/n1'] = (r) => json({'data': note('n1', 'nursing', 'Patient comfortable')});
      await openEncounter(t, rig);
      await t.tap(find.text('Add a note'));
      await t.pumpAndSettle();
      expect(find.text('Nursing note'), findsOneWidget, reason: 'A nurse writes nursing notes only.');
      expect(find.text('SOAP note'), findsNothing);
      await t.enterText(find.widgetWithText(TextField, 'Note'), 'Patient comfortable');
      await t.pump();
      await t.tap(find.text('Save draft'));
      await t.pumpAndSettle();
      expect(jsonDecodeMap(rig.server.last('POST encounters/e1/notes').body), {'type': 'nursing', 'content': 'Patient comfortable'});
      expect(find.text('Patient comfortable'), findsOneWidget, reason: 'The saved note is open.');
    });
  });

  group('a note', () {
    testWidgets('a draft can be edited into a new version based on the one seen, and the server\'s refusal is shown', (t) async {
      final rig = await readyRig(_doctor);
      rig.server.routes['GET clinical-notes/n1'] = (r) => json({'data': note('n1', 'soap', 'S: cough', version: 2)});
      rig.server.routes['POST clinical-notes/n1/versions'] = (r) => json({'error': {'code': 'version_conflict', 'message': 'Someone else changed this note. Reload and try again.'}}, 409);
      await openNote(t, rig);
      expect(find.text('Draft · version 2'), findsOneWidget);
      await t.tap(find.text('Edit draft'));
      await t.pumpAndSettle();
      await t.enterText(find.byType(TextField), 'S: cough for 3 days');
      await t.pump();
      await t.tap(find.text('Save changes'));
      await t.pumpAndSettle();
      expect(jsonDecodeMap(rig.server.last('POST clinical-notes/n1/versions').body), {'content': 'S: cough for 3 days', 'base_version_no': 2});
      expect(find.textContaining('Someone else changed this note'), findsOneWidget);
    });

    testWidgets('signing asks first, and then the note shows as signed with Amend instead of Edit', (t) async {
      final rig = await readyRig(_doctor);
      var signed = false;
      rig.server.routes['GET clinical-notes/n1'] = (r) => json({'data': note('n1', 'soap', 'S: cough', signed: signed)});
      rig.server.routes['POST clinical-notes/n1/sign'] = (r) {
        signed = true;
        return json({'data': note('n1', 'soap', 'S: cough', signed: true)});
      };
      await openNote(t, rig);
      await t.tap(find.text('Sign'));
      await t.pumpAndSettle();
      expect(find.textContaining('Signing locks this version'), findsOneWidget);
      await t.tap(find.widgetWithText(FilledButton, 'Sign').last);
      await t.pumpAndSettle();
      expect(rig.server.requests.where((r) => r.url.path.endsWith('/sign')), hasLength(1));
      expect(find.text('Signed.'), findsOneWidget);
      expect(find.text('Edit draft'), findsNothing);
      expect(find.text('Amend'), findsOneWidget);
    });

    testWidgets('amending a signed note needs a real reason (10+ characters) and sends it with the corrected text', (t) async {
      final rig = await readyRig(_doctor);
      rig.server.routes['GET clinical-notes/n1'] = (r) => json({'data': note('n1', 'soap', 'S: cough', signed: true, version: 1)});
      rig.server.routes['POST clinical-notes/n1/amend'] = (r) => json({'data': note('n1', 'soap', 'S: cough, 3 days', signed: true, version: 2)});
      await openNote(t, rig);
      await t.tap(find.text('Amend'));
      await t.pumpAndSettle();
      final go = find.widgetWithText(FilledButton, 'Amend');
      expect(t.widget<FilledButton>(go).onPressed, isNull, reason: 'No reason yet.');
      await t.enterText(find.widgetWithText(TextField, 'Corrected note'), 'S: cough, 3 days');
      await t.enterText(find.widgetWithText(TextField, 'Why is it being amended?'), 'too short');
      await t.pump();
      expect(t.widget<FilledButton>(go).onPressed, isNull, reason: '9 characters.');
      await t.enterText(find.widgetWithText(TextField, 'Why is it being amended?'), 'Duration was missing');
      await t.pump();
      await t.tap(go);
      await t.pumpAndSettle();
      expect(jsonDecodeMap(rig.server.last('POST clinical-notes/n1/amend').body), {'content': 'S: cough, 3 days', 'reason': 'Duration was missing'});
      expect(find.textContaining('Amended'), findsOneWidget);
    });

    testWidgets('who sees what: a reader sees the text and history only; a nurse signs nursing notes but cannot edit a SOAP note', (t) async {
      final reader = await readyRig(['patients.view', 'clinical-notes.view']);
      reader.server.routes['GET clinical-notes/n1'] = (r) => json({'data': note('n1', 'soap', 'S: cough', versions: [
            {'version_no': 1, 'kind': 'draft', 'content': 'S: cough', 'created_at': '2027-03-02T07:30:00Z'},
            {'version_no': 2, 'kind': 'draft', 'content': 'S: cough, 3 days', 'created_at': '2027-03-02T07:35:00Z'},
          ], version: 2)});
      await openNote(t, reader);
      expect(find.text('S: cough'), findsOneWidget);
      expect(find.text('Edit draft'), findsNothing);
      expect(find.text('Sign'), findsNothing);
      expect(find.text('History'), findsOneWidget);

      final nurse = await readyRig(['patients.view', 'clinical-notes.view', 'nursing.manage']);
      nurse.server.routes['GET clinical-notes/n1'] = (r) => json({'data': note('n1', 'soap', 'S: cough')});
      await openNote(t, nurse);
      expect(find.text('Edit draft'), findsNothing);
      expect(find.text('Sign'), findsNothing);

      final nurseNote = await readyRig(['patients.view', 'clinical-notes.view', 'nursing.manage']);
      nurseNote.server.routes['GET clinical-notes/n1'] = (r) => json({'data': note('n1', 'nursing', 'Comfortable')});
      await openNote(t, nurseNote);
      expect(find.text('Edit draft'), findsOneWidget);
      expect(find.text('Sign'), findsOneWidget);
    });
  });
}

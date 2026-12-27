import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/core/parts.dart';
import 'package:salora_staff/features/emergency/arrive_screen.dart';
import 'package:salora_staff/features/emergency/emergency_repository.dart';
import 'package:salora_staff/features/emergency/emergency_screens.dart';
import 'package:salora_staff/features/emergency/emergency_visit_screen.dart';
import 'package:salora_staff/features/emergency/resuscitation_screen.dart';
import 'package:salora_staff/features/encounters/encounter_screen.dart';
import 'package:salora_staff/features/patients/patient_repository.dart';

import 'helpers.dart';

final _now = DateTime(2027, 3, 2, 8);
const _nurse = ['patients.view', 'emergency.manage', 'encounters.manage', 'vitals.record', 'clinical-notes.view', 'patient-history.view'];
const _doctor = [..._nurse, 'clinical-notes.sign', 'admissions.manage'];
const _ada = {'id': 'p1', 'mrn': 'MRN-1', 'name': 'Ada Invented', 'date_of_birth': '1990-05-17', 'sex': 'female'};

String _at(int hour, [int minute = 0]) => DateTime(2027, 3, 2, hour, minute).toUtc().toIso8601String();
Map<String, dynamic> _row(String id, String status, {String? colour, Map<String, dynamic>? who = _ada, String? label, String? doctor, bool mine = false, bool resus = false}) => {
      'id': id, 'number': 'ED-0001', 'facility_id': 'f1', 'patient_id': who?['id'], 'patient': who, 'temp_label': label, 'arrival_mode': 'ambulance', 'complaint': 'Chest pain', 'status': status, 'triage_category': colour, //
      'arrived_at': _at(7, 10), 'clinician_name': doctor, 'mine': mine, 'treatment_started_at': doctor == null ? null : _at(7, 30), 'closed_at': null, 'resuscitation': resus ? {'id': 'c1', 'started_at': _at(7, 50)} : null,
    };
Map<String, dynamic> _visit(String status, List<String> may, {String? colour, Map<String, dynamic>? who = _ada, String? label, bool mine = false, bool resus = false, String? record, Map<String, dynamic> more = const {}}) => {
      ..._row('v1', status, colour: colour, who: who, label: label, doctor: status == 'in_treatment' ? 'Dr Bola' : null, mine: mine, resus: resus), 'registered_by_name': 'Nurse Ife', 'encounter_id': record, 'resuscitations': resus ? 1 : 0, //
      'assessments': [if (colour != null) {'category': 'orange', 'findings': 'Pale and sweating', 'assessed_by_name': 'Nurse Ife', 'assessed_at': _at(7, 15)}, if (colour != null) {'category': colour, 'findings': 'Pain is better', 'assessed_by_name': 'Nurse Ife', 'assessed_at': _at(7, 40)}],
      'allowed': {for (final m in may) m: true}, ...more,
    };
const _treating = ['triage', 'treat', 'record', 'resuscitate', 'discharge', 'transfer', 'admit', 'die'];

Future<Rig> _rig(WidgetTester t, List<String> may) async {
  t.view.physicalSize = const Size(1000, 2600);
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
  final rig = await readyRig(may);
  rig.server.routes['GET patients/p1/medical-history'] = (r) => json({'data': {'allergies': [{'id': 'a1', 'allergen': 'Penicillin', 'severity': 'severe'}]}});
  rig.server.routes['GET facilities'] = (r) => json({'data': [{'id': 'f1', 'name': 'Main'}]});
  return rig;
}

Future<void> _show(WidgetTester t, Rig rig, Widget screen) async {
  await t.pumpWidget(const SizedBox());      // nothing is left of a page from earlier in the same test
  await t.pumpWidget(appWith(rig.session, screen));
  await t.pumpAndSettle();
}

Future<Rig> _one(WidgetTester t, List<String> may, Map<String, dynamic> Function() visit) async {
  final rig = await _rig(t, may);
  rig.server.routes['GET emergency/visits/v1'] = (r) => json({'data': visit()});
  await _show(t, rig, EmergencyVisitScreen(visitId: 'v1', now: () => _now));
  return rig;
}

Future<void> press(WidgetTester t, Finder f) async {
  await t.ensureVisible(f.first);
  await t.tap(f.first);
  await t.pumpAndSettle();
}

Future<void> type(WidgetTester t, String label, String text) async {
  final f = find.widgetWithText(TextField, label);
  await t.ensureVisible(f);
  await t.enterText(f, text);
  await t.pumpAndSettle();
}

Finder _button(String label) => find.ancestor(of: find.text(label), matching: find.bySubtype<ButtonStyleButton>());
bool _ready(WidgetTester t, String label) => t.widget<ButtonStyleButton>(_button(label).last).onPressed != null;
Map<String, dynamic> _sent(Rig rig, String route) => jsonDecodeMap(rig.server.last(route).body);
int _asked(Rig rig, String method, String end) => rig.server.requests.where((r) => r.method == method && r.url.path.endsWith(end)).length;

void main() {
  group('the board', () {
    testWidgets('says who is there, how urgent it is in words, and what waits', (t) async {
      final rig = await _rig(t, _nurse);
      rig.server.routes['GET emergency/board'] = (r) => json({
            'data': r.url.queryParameters['state'] == 'closed'
                ? [{..._row('v9', 'lwbs', colour: 'blue'), 'closed_at': _at(7, 45)}]
                : [_row('v1', 'waiting_triage', who: null, label: 'Man, about 30'), _row('v2', 'waiting', colour: 'red', who: {..._ada, 'name': 'Bola Invented'}), _row('v3', 'in_treatment', colour: 'yellow', doctor: 'Dr Bola', resus: true)],
          });
      await _show(t, rig, EmergencyScreen(lookEvery: null, now: () => _now));
      expect([for (final r in t.widgetList<RowCard>(find.byType(RowCard))) r.title], ['Not known yet: Man, about 30', 'Bola Invented', 'Ada Invented']);
      for (final words in ['All here (3)', 'To triage (1)', 'Waiting for a doctor (1)', 'Being treated (1)', 'To be triaged', 'Red: immediate', 'Yellow: urgent', 'Seen by Dr Bola', 'Resuscitation under way']) {
        expect(find.text(words), findsOneWidget, reason: words);
      }
      expect(find.textContaining('36 years · female · ambulance · waiting 50 min'), findsOneWidget);
      await press(t, find.text('To triage (1)'));
      expect(find.byType(RowCard), findsOneWidget);
      await press(t, find.text('Left, last 24 hours'));
      expect(find.text('Left before being seen'), findsOneWidget);
      expect(find.textContaining('left '), findsWidgets);
    });

    testWidgets('of one patient shows every visit under their name', (t) async {
      final rig = await _rig(t, _nurse);
      rig.server.routes['GET emergency/board'] = (r) => json({'data': [_row('v2', 'waiting', colour: 'green'), {..._row('v1', 'discharged'), 'closed_at': _at(7, 45)}]});
      await _show(t, rig, PatientEmergencyScreen(patient: PatientSummary(id: 'p1', mrn: 'MRN-1', name: 'Ada Invented', dateOfBirth: '1990-05-17', sex: 'female', status: 'active'), now: () => _now));
      expect(rig.server.last('GET emergency/board').url.queryParameters, {'state': 'all', 'patient_id': 'p1'});
      expect([for (final r in t.widgetList<RowCard>(find.byType(RowCard))) r.title], ['Chest pain', 'Chest pain']);
      expect(find.text('Went home'), findsOneWidget);
    });
  });

  group('somebody arrives', () {
    testWidgets('who nobody knows: a description is enough, and triage comes next', (t) async {
      final rig = await _rig(t, _nurse);
      rig.server.routes['POST emergency/visits'] = (r) => json({'data': {'id': 'v1'}}, 201);
      rig.server.routes['GET emergency/visits/v1'] = (r) => json({'data': _visit('waiting_triage', const ['triage', 'identify', 'resuscitate', 'leave', 'die'], who: null, label: 'Man, about 30')});
      await _show(t, rig, Builder(builder: (context) => TextButton(onPressed: () => arrive(context, now: () => _now), child: const Text('go'))));
      await press(t, find.text('go'));
      expect(_ready(t, 'Find the patient first'), isFalse);
      await press(t, find.text('Not known yet'));
      expect(_ready(t, 'Describe the patient first'), isFalse);
      await type(t, 'What they look like', 'Man, about 30');
      expect(_ready(t, 'Write why they came first'), isFalse);
      await type(t, 'What is wrong, in a few words', 'Chest pain');
      await press(t, find.text('Ambulance'));
      await press(t, find.text('Put on the board'));
      expect(_sent(rig, 'POST emergency/visits'), {'facility_id': 'f1', 'temp_label': 'Man, about 30', 'arrival_mode': 'ambulance', 'complaint': 'Chest pain'});
      expect(find.text('The patient is on the board. Triage comes next.'), findsOneWidget);
      expect(find.text('Not known yet: Man, about 30'), findsOneWidget);
      expect(find.textContaining('allergies cannot be looked up'), findsOneWidget);
      expect(find.text('Notes and orders'), findsNothing, reason: 'Notes need a record to be written on.');
    });

    testWidgets('who is there already: the visit can be opened instead', (t) async {
      final rig = await _rig(t, _nurse);
      rig.server.routes['GET patients'] = (r) => json({'data': [{..._ada, 'first_name': 'Ada', 'last_name': 'Invented', 'status': 'active'}]});
      rig.server.routes['POST emergency/visits'] = (r) => json({'error': {'code': 'already_here', 'message': 'This patient is in the emergency department already.', 'details': {'visit_id': 'v1'}}}, 409);
      rig.server.routes['GET emergency/visits/v1'] = (r) => json({'data': _visit('waiting', const ['triage', 'treat', 'record'], colour: 'yellow')});
      await _show(t, rig, Builder(builder: (context) => TextButton(onPressed: () => arrive(context, now: () => _now), child: const Text('go'))));
      await press(t, find.text('go'));
      await press(t, find.text('Find the patient'));
      await t.enterText(find.byType(TextField).first, 'Ada');
      await t.testTextInput.receiveAction(TextInputAction.search);
      await t.pumpAndSettle(const Duration(seconds: 1));
      await press(t, find.text('Ada Invented'));
      expect(find.textContaining('Penicillin'), findsOneWidget);
      await type(t, 'What is wrong, in a few words', 'Again');
      await press(t, find.text('Put on the board'));
      expect(find.text('This patient is in the emergency department already.'), findsOneWidget);
      await press(t, find.text('Open the visit that is there'));
      expect(find.byType(EmergencyVisitScreen), findsOneWidget);
    });
  });

  group('a visit', () {
    testWidgets('is triaged with a colour and what was found, and shows every triage', (t) async {
      final rig = await _one(t, _nurse, () => _visit('waiting', const ['triage', 'treat', 'record', 'leave'], colour: 'yellow'));
      expect(find.text('Orange: very urgent'), findsOneWidget, reason: 'An earlier triage stays to be seen.');
      expect(find.textContaining('Pale and sweating'), findsOneWidget);
      expect(find.textContaining('Penicillin'), findsOneWidget);
      rig.server.routes['POST emergency/visits/v1/triage'] = (r) => json({'data': {}});
      await press(t, find.text('Triage again'));
      expect(_ready(t, 'Choose how soon'), isFalse);
      await press(t, find.widgetWithText(ChoiceChip, 'Red: immediate'));
      expect(find.text('The doctors of this place are told at once.'), findsOneWidget);
      expect(_ready(t, 'Write what you found'), isFalse);
      await type(t, 'What you found', 'Does not answer');
      await press(t, find.text('Write down the triage'));
      expect(_sent(rig, 'POST emergency/visits/v1/triage'), {'category': 'red', 'findings': 'Does not answer'});
      expect(find.text('Triage written down: Red: immediate.'), findsOneWidget);
    });

    testWidgets('a doctor takes the patient, a nurse says which doctor', (t) async {
      final rig = await _one(t, _doctor, () => _visit('waiting', const ['triage', 'treat', 'record'], colour: 'yellow'));
      rig.server.routes['POST emergency/visits/v1/start-treatment'] = (r) => json({'data': {}});
      await press(t, find.text('I am seeing this patient'));
      expect(rig.server.last('POST emergency/visits/v1/start-treatment').body, anyOf('', '{}', '[]'));
      expect(find.text('You see this patient now.'), findsOneWidget);

      final other = await _one(t, _nurse, () => _visit('waiting', const ['triage', 'treat', 'record'], colour: 'yellow'));
      other.server.routes['GET emergency/clinicians'] = (r) => json({'data': [{'membership_id': 'm1', 'name': 'Dr Bola', 'is_you': false}]});
      other.server.routes['POST emergency/visits/v1/start-treatment'] = (r) => json({'data': {}});
      await press(t, find.text('A doctor sees the patient'));
      await press(t, find.text('Dr Bola'));
      expect(_sent(other, 'POST emergency/visits/v1/start-treatment'), {'clinician_membership_id': 'm1'});
      expect(find.text('Dr Bola sees this patient now.'), findsOneWidget);
    });

    testWidgets('opens the record when the first note is written, and says when somebody was quicker', (t) async {
      final rig = await _one(t, _doctor, () => _visit('in_treatment', _treating, colour: 'yellow', mine: true));
      expect(find.text('I take over this patient'), findsNothing);
      rig.server.routes['POST emergency/visits/v1/record'] = (r) => json({'data': {'encounter_id': 'e1'}});
      rig.server.routes['GET encounters/e1'] = (r) => json({'data': {'id': 'e1', 'type': 'emergency', 'status': 'open', 'facility_id': 'f1', 'started_at': _at(7, 30), 'in_emergency': true}});
      await press(t, find.text('Notes and orders'));
      expect(find.byType(EncounterScreen), findsOneWidget);
      expect(find.text('Complete visit'), findsNothing);
      expect(find.text('Cancel visit'), findsNothing);
      expect(find.text('The patient is in the emergency department. This visit ends when they leave it.'), findsOneWidget);

      final late_ = await _one(t, _doctor, () => _visit('in_treatment', _treating, colour: 'yellow', mine: true));
      late_.server.routes['POST emergency/visits/v1/record'] = (r) => json({'error': {'code': 'visit_closed', 'message': 'This emergency visit has ended.'}}, 409);
      final before = _asked(late_, 'GET', '/emergency/visits/v1');
      await press(t, find.text('Notes and orders'));
      expect(find.text('This emergency visit has ended.'), findsOneWidget);
      expect(_asked(late_, 'GET', '/emergency/visits/v1'), before + 1, reason: 'The page shows what is true now.');
    });

    testWidgets('of somebody unknown is put on a record only after a second look', (t) async {
      final rig = await _one(t, _nurse, () => _visit('in_treatment', const ['identify', 'resuscitate', 'discharge'], who: null, label: 'Man, about 30'));
      rig.server.routes['GET patients'] = (r) => json({'data': [{..._ada, 'first_name': 'Ada', 'last_name': 'Invented', 'status': 'active'}]});
      rig.server.routes['POST emergency/visits/v1/identify'] = (r) => json({'data': {}});
      await press(t, find.text('Say who this is'));
      await t.enterText(find.byType(TextField).first, 'Ada');
      await t.testTextInput.receiveAction(TextInputAction.search);
      await t.pumpAndSettle(const Duration(seconds: 1));
      await press(t, find.text('Ada Invented'));
      expect(find.text('Is this Ada Invented?'), findsOneWidget);
      expect(find.textContaining('MRN-1, born 1990-05-17'), findsOneWidget);
      expect(_asked(rig, 'POST', '/identify'), 0);
      await press(t, find.text('Yes, this is the patient'));
      expect(_sent(rig, 'POST emergency/visits/v1/identify'), {'patient_id': 'p1'});
      expect(find.text('This is Ada Invented. Look at the allergies first.'), findsOneWidget);
    });

    testWidgets('ends with only the outcomes that are possible, and asks before it does', (t) async {
      final rig = await _one(t, _nurse, () => _visit('waiting', const ['triage', 'treat', 'record', 'leave'], colour: 'blue'));
      rig.server.routes['POST emergency/visits/v1/close'] = (r) => json({'data': {}});
      await press(t, find.text('The patient leaves'));
      expect([for (final c in t.widgetList<ChoiceChip>(find.byType(ChoiceChip))) (c.label as Text).data], ['Left before being seen']);
      expect(find.textContaining('once a doctor has seen the patient'), findsOneWidget);
      await press(t, find.text('Left before being seen'));
      await type(t, 'Note (optional)', 'Called twice');
      await press(t, find.text('End the visit'));
      expect(find.text('The emergency visit of Ada Invented ends now.'), findsOneWidget);
      expect(_asked(rig, 'POST', '/close'), 0);
      await press(t, find.widgetWithText(FilledButton, 'End the visit').last);
      expect(_sent(rig, 'POST emergency/visits/v1/close'), {'outcome': 'lwbs', 'note': 'Called twice'});
      expect(find.text('The visit has ended: left before being seen.'), findsOneWidget);
    });

    testWidgets('that ended says how, and offers nothing more', (t) async {
      await _one(t, _doctor, () => _visit('deceased', const [], colour: 'red', more: {'closed_at': _at(7, 55), 'died_at': _at(7, 50), 'cause_of_death': 'Heart attack', 'disposition_note': 'Family told'}));
      for (final words in ['How it ended', 'Heart attack', 'Family told', 'Time of death: 2027-03-02 07:50']) {
        expect(find.textContaining(words), findsWidgets, reason: words);
      }
      expect(find.byType(FilledButton), findsNothing);
    });

    testWidgets('keeps the clinical words from somebody who may not read them', (t) async {
      await _one(t, const ['patients.view', 'emergency.manage'], () => {..._visit('in_treatment', const [], colour: 'yellow', record: 'e1', resus: true), 'complaint': null});
      expect(find.text('Not shown to you.'), findsOneWidget);
      expect(find.text('Notes and orders'), findsNothing);
      expect(find.text('What was done, minute by minute'), findsNothing);
    });
  });

  group('a resuscitation', () {
    Map<String, dynamic> resus({String? outcome}) => {
          'id': 'c1', 'started_at': _at(7, 50), 'started_by_name': 'Dr Bola', 'ended_at': outcome == null ? null : _at(7, 58), 'outcome': outcome, //
          'events': [{'kind': 'shock', 'detail': '200 J', 'occurred_at': _at(7, 52), 'recorded_by_name': 'Nurse Ife'}],
        };
    Future<(Rig, List<Map<String, dynamic>>)> open(WidgetTester t, List<String> may) async {
      final rig = await _rig(t, may);
      final list = [resus()];
      rig.server.routes['GET emergency/visits/v1/resuscitations'] = (r) => json({'data': list});
      await _show(t, rig, ResuscitationScreen(visit: EmergencyVisit(_visit('in_treatment', _treating, colour: 'red', resus: true)), repository: EmergencyRepository(rig.session.api), now: () => _now));
      return (rig, list);
    }

    testWidgets('begins after a question', (t) async {
      final rig = await _one(t, _nurse, () => _visit('waiting', const ['triage', 'treat', 'record', 'resuscitate'], colour: 'red'));
      rig.server.routes['POST emergency/visits/v1/resuscitation'] = (r) => json({'data': {'id': 'c1'}}, 201);
      rig.server.routes['GET emergency/visits/v1/resuscitations'] = (r) => json({'data': [resus()]});
      await press(t, find.text('Start a resuscitation'));
      expect(_asked(rig, 'POST', '/resuscitation'), 0);
      await press(t, find.text('Start now'));
      expect(_asked(rig, 'POST', '/resuscitation'), 1);
      expect(find.byType(ResuscitationScreen), findsOneWidget);
    });

    testWidgets('is written down with few presses, and never fills in a dose', (t) async {
      final (rig, _) = await open(t, _nurse);
      expect(find.text('Began 07:50, 10 min ago'), findsOneWidget);
      expect(find.text('Shock: 200 J'), findsOneWidget);
      expect(_ready(t, 'Write it down'), isFalse);
      rig.server.routes['POST emergency/resuscitations/c1/events'] = (r) => json({'data': {}}, 201);
      await press(t, find.text('Pulse is back'));
      await press(t, find.text('Write it down'));
      expect(_sent(rig, 'POST emergency/resuscitations/c1/events'), {'kind': 'rhythm', 'detail': 'Pulse is back'});

      await press(t, find.widgetWithText(ChoiceChip, 'Medicine'));
      await press(t, find.text('Adrenaline'));
      expect(t.widget<TextField>(find.byType(TextField)).controller!.text, 'Adrenaline ');
      await type(t, 'Which medicine, how much, and how it was given', 'Adrenaline as written by the doctor');
      await press(t, find.text('2 minutes ago'));
      await press(t, find.text('Write it down'));
      expect(_sent(rig, 'POST emergency/resuscitations/c1/events'), {'kind': 'drug', 'detail': 'Adrenaline as written by the doctor', 'occurred_at': _at(7, 58)});
      expect(find.text('Written down: medicine, Adrenaline as written by the doctor.'), findsOneWidget);
    });

    testWidgets('that ends with a death leads the doctor on, and tells a nurse who has to', (t) async {
      for (final (may, doctor) in [(_doctor, true), (_nurse, false)]) {
        final (rig, list) = await open(t, may);
        rig.server.routes['POST emergency/resuscitations/c1/end'] = (r) {
          list[0] = resus(outcome: 'deceased');
          return json({'data': {}});
        };
        await press(t, find.text('End the resuscitation'));
        await press(t, find.text('The patient died'));
        expect(_sent(rig, 'POST emergency/resuscitations/c1/end'), {'outcome': 'deceased'});
        expect(find.text('The patient died, after 8 min'), findsOneWidget);
        expect(find.text('Record the death'), doctor ? findsOneWidget : findsNothing);
        expect(find.textContaining('A doctor has to record the death now'), doctor ? findsNothing : findsOneWidget);
        if (doctor) {
          await press(t, find.text('Record the death'));
          expect(_button('Choose the time of death'), findsNWidgets(2), reason: 'The one that picks the time, and the one that says what is missing.');
          expect(_ready(t, 'Choose the time of death'), isFalse, reason: 'Without a time no death is recorded.');
        }
      }
    });
  });
}

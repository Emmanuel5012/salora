import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:salora_staff/features/patients/patient_repository.dart';
import 'package:salora_staff/features/vitals/vitals_repository.dart';
import 'package:salora_staff/features/vitals/vitals_screen.dart';

import 'helpers.dart';

final _patient = PatientSummary(id: 'p1', mrn: 'MRN-0000001', name: 'Ada Okafor', dateOfBirth: '1990-05-17', sex: 'female', status: 'active', registeredFacilityId: 'f1');

Future<Rig> rigWith({List<String> permissions = const ['patients.view', 'clinical-notes.view', 'vitals.record', 'encounters.manage'], bool openVisit = true}) async {
  final rig = await readyRig(permissions);
  rig.server.routes['GET encounters'] = (r) => json({'data': openVisit ? [{'id': 'e1', 'facility_id': 'f1', 'status': 'open'}] : []});
  rig.server.routes['POST encounters'] = (r) => json({'data': {'id': 'e1', 'facility_id': 'f1', 'status': 'open'}}, 201);
  rig.server.routes['GET patients/p1/vital-signs'] = (r) => json({'data': [
        {'id': 'v1', 'recorded_at': '2027-03-02T08:00:00Z', 'pulse_bpm': 80, 'systolic_mmhg': 118, 'diastolic_mmhg': 76, 'temperature_c': 36.8, 'bmi': null},
      ]});
  rig.server.routes['POST encounters/e1/vital-signs'] = (r) => json({'data': {'id': 'v2'}}, 201);
  return rig;
}

Future<void> open(WidgetTester t, Rig rig) async {
  t.view.physicalSize = const Size(800, 2600);     // tall enough that the whole form is built
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
  await t.pumpWidget(MaterialApp(home: ChangeNotifierProviderHost(session: rig.session, child: VitalsScreen(patient: _patient, facilityId: 'f1'))));
  await t.pumpAndSettle();
}

Finder field(String label) => find.widgetWithText(TextFormField, label);

Future<void> fill(WidgetTester t, Map<String, String> values) async {
  for (final e in values.entries) {
    await t.enterText(field(e.key), e.value);
  }
}

Future<void> tapSave(WidgetTester t) async {
  await t.ensureVisible(find.text('Save vital signs'));
  await t.pump();
  await t.tap(find.text('Save vital signs'));
  await t.pumpAndSettle();
}

void main() {
  test('field parsing: blanks are "not measured", ranges and whole numbers are enforced, decimal commas work', () {
    String? err;
    num? p(VitalField f, String s) {
      err = null;
      return f.parse(s, (m) => err = m);
    }

    expect(p(VitalField.pulse, ''), isNull);
    expect(err, isNull);
    expect(p(VitalField.pulse, '72'), 72);
    expect(p(VitalField.pulse, '720'), isNull);
    expect(err, contains('between 20 and 300'));
    expect(p(VitalField.pulse, '72.5'), isNull);
    expect(err, 'Whole numbers only');
    expect(p(VitalField.temperature, '37,2'), 37.2);
    expect(p(VitalField.temperature, 'warm'), isNull);
    expect(err, 'Enter a number');
    expect(p(VitalField.pain, '0'), 0, reason: 'Zero is a real answer, not "blank".');
  });

  testWidgets('with an open visit it shows the form and the recent readings', (t) async {
    await open(t, await rigWith());
    expect(find.text('New reading'), findsOneWidget);
    expect(find.textContaining('118/76'), findsOneWidget);
    for (final f in VitalField.all) {
      expect(find.text(f.unit), findsWidgets, reason: 'The unit of ${f.label} shows before anything is typed.');
    }
  });

  testWidgets('saving sends only what was measured, as numbers, then clears the form and refreshes the list', (t) async {
    final rig = await rigWith();
    await open(t, rig);
    await fill(t, {'Pulse': '88', 'Temperature': '37,2', 'Systolic BP': '120', 'Diastolic BP': '80', 'Notes (optional)': 'After walking'});
    await tapSave(t);
    final body = rig.server.last('POST encounters/e1/vital-signs').body;
    expect(body, contains('"pulse_bpm":88'));
    expect(body, contains('"temperature_c":37.2'));
    expect(body, contains('"systolic_mmhg":120'));
    expect(body, contains('"notes":"After walking"'));
    expect(body, isNot(contains('spo2')));
    expect(body, isNot(contains('weight')));
    expect(find.text('Vital signs saved.'), findsOneWidget);
    expect((t.widget(field('Pulse')) as TextFormField).controller!.text, '');
    expect(rig.server.requests.where((r) => r.method == 'GET' && r.url.path.endsWith('vital-signs')).length, 2, reason: 'History is reloaded after saving.');
  });

  testWidgets('typing slips and incomplete pairs are caught before anything is sent', (t) async {
    final rig = await rigWith();
    await open(t, rig);
    await fill(t, {'Pulse': '720'});
    await tapSave(t);
    expect(find.textContaining('Must be between 20 and 300'), findsOneWidget);

    await fill(t, {'Pulse': '', 'Systolic BP': '120'});
    await tapSave(t);
    expect(find.text('Enter both blood pressure numbers'), findsOneWidget);

    await fill(t, {'Diastolic BP': '130'});
    await tapSave(t);
    expect(find.text('Diastolic must be lower than systolic'), findsOneWidget);

    await fill(t, {'Systolic BP': '', 'Diastolic BP': ''});
    await tapSave(t);
    expect(find.text('Enter at least one measurement.'), findsOneWidget);
    expect(rig.server.requests.where((r) => r.method == 'POST' && r.url.path.endsWith('vital-signs')), isEmpty);
  });

  testWidgets('when the connection drops the entries stay, and the person is warned not to send blindly', (t) async {
    final rig = await rigWith();
    rig.server.routes['POST encounters/e1/vital-signs'] = (r) => throw http.ClientException('connection lost');
    await open(t, rig);
    await fill(t, {'Pulse': '88'});
    await tapSave(t);
    expect(find.textContaining('may or may not have been saved'), findsOneWidget);
    expect((t.widget(field('Pulse')) as TextFormField).controller!.text, '88', reason: 'Nothing the nurse typed is thrown away.');
    expect(find.text('Save again'), findsOneWidget);
    expect(rig.server.requests.where((r) => r.method == 'GET' && r.url.path.endsWith('vital-signs')).length, 2, reason: 'History is refreshed so they can check.');
  });

  testWidgets('a closed visit is explained by the server message', (t) async {
    final rig = await rigWith();
    rig.server.routes['POST encounters/e1/vital-signs'] = (r) => json({'error': {'code': 'encounter_closed', 'message': 'This encounter is already closed.'}}, 409);
    await open(t, rig);
    await fill(t, {'Pulse': '88'});
    await tapSave(t);
    expect(find.text('This encounter is already closed.'), findsOneWidget);
  });

  testWidgets('no open visit: those who may start one can, with the right request', (t) async {
    final rig = await rigWith(openVisit: false);
    await open(t, rig);
    expect(find.textContaining('no open visit'), findsOneWidget);
    expect(find.text('New reading'), findsNothing);
    await t.tap(find.text('Start a visit'));
    await t.pumpAndSettle();
    expect(rig.server.last('POST encounters').body, allOf(contains('"patient_id":"p1"'), contains('"facility_id":"f1"')));
    expect(find.text('New reading'), findsOneWidget);
  });

  testWidgets('no open visit and no permission to start one: it says who to ask', (t) async {
    await open(t, await rigWith(permissions: const ['patients.view', 'clinical-notes.view', 'vitals.record'], openVisit: false));
    expect(find.text('Start a visit'), findsNothing);
    expect(find.textContaining('Ask someone who can start visits'), findsOneWidget);
  });

  testWidgets('a role that cannot read clinical history sees no history, and no request is made for it', (t) async {
    final rig = await rigWith(permissions: const ['patients.view', 'vitals.record', 'encounters.manage']);
    await open(t, rig);
    expect(find.text('Recent readings'), findsNothing);
    expect(rig.server.requests.where((r) => r.url.path.endsWith('patients/p1/vital-signs')), isEmpty);
  });
}

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/app.dart';
import 'package:salora_staff/core/parts.dart';
import 'package:salora_staff/features/patients/patient_detail_screen.dart';
import 'package:salora_staff/features/patients/patient_repository.dart';

import 'helpers.dart';

final _summary = PatientSummary(id: 'p1', mrn: 'MRN-0000001', name: 'Ada Okafor', dateOfBirth: '1990-05-17', sex: 'female', status: 'active', registeredFacilityId: 'f1');

Rig rigFor(List<String> permissions, {bool historyForbidden = false}) {
  final rig = Rig();
  rig.server.routes['POST auth/login'] = (r) => json({'data': {'token': 't', 'token_type': 'Bearer', 'requires_mfa': false}});
  rig.server.routes['GET auth/me'] = (r) => json(me(memberships: [
        {'organization_id': 'org1', 'organization_name': 'Grace Hospital', 'status': 'active', 'roles': ['Nurse'], 'permissions': permissions},
      ]));
  rig.server.routes['GET patients/p1'] = (r) => json({'data': {'id': 'p1', 'mrn': 'MRN-0000001', 'name': 'Ada Okafor', 'date_of_birth': '1990-05-17', 'sex': 'female', 'status': 'active', 'blood_group': 'O+',
        'contacts': [{'kind': 'self', 'phone': '08031234567'}], 'identifiers': [{'type': 'nin', 'value': '*******4321'}]}});
  rig.server.routes['GET patients/p1/medical-history'] = (r) => historyForbidden
      ? json({'error': {'code': 'forbidden', 'message': 'This action is unauthorized.'}}, 403)
      : json({'data': {'allergies': [{'allergen': 'penicillin', 'severity': 'life_threatening', 'status': 'active'}], 'conditions': [], 'alerts': []}});
  return rig;
}

Future<void> open(WidgetTester t, Rig rig, {bool desk = false}) async {
  await rig.session.login('ada@example.test', 'pw');
  await t.pumpWidget(SaloraApp(session: rig.session));
  await t.pumpAndSettle();
  await t.pumpWidget(MaterialApp(home: ChangeNotifierProviderHost(session: rig.session, child: Desk(on: desk, child: PatientDetailScreen(patient: _summary)))));
  await t.pumpAndSettle();
}

void main() {
  testWidgets('shows demographics, masked identifiers and allergies for a role that may read history', (t) async {
    await open(t, rigFor(['patients.view', 'patient-history.view']));
    expect(find.text('MRN-0000001'), findsOneWidget);
    expect(find.textContaining('Blood group O+'), findsOneWidget);
    expect(find.text('nin: *******4321'), findsOneWidget);
    expect(find.text('penicillin (life threatening)'), findsOneWidget);
  });

  testWidgets('allergies come before anything that can be pressed, and recording a death comes last', (t) async {
    t.view.physicalSize = const Size(390, 3000);
    t.view.devicePixelRatio = 1;
    addTearDown(t.view.reset);
    await open(t, rigFor(['patients.view', 'patient-history.view', 'vitals.record', 'clinical-notes.sign', 'clinical-notes.view', 'lab-results.view', 'patients.update']));
    double top(String words) => t.getTopLeft(find.text(words)).dy;
    expect(top('penicillin (life threatening)'), lessThan(top('Record vital signs')));
    expect(top('Record a death'), greaterThan(top('Identifiers')));
  });

  testWidgets('scrolling down the record and back asks for nothing again, and the allergies are there at once', (t) async {
    t.view.physicalSize = const Size(1200, 500);
    t.view.devicePixelRatio = 1;
    addTearDown(t.view.reset);
    final rig = rigFor(['patients.view', 'patient-history.view', 'clinical-notes.view']);
    rig.server.routes['GET encounters'] = (r) => json({'data': [for (var n = 0; n < 5; n++) {'id': 'e$n', 'type': 'outpatient', 'status': 'completed', 'started_at': '2026-12-2${n}T09:00:00Z'}]});
    rig.server.routes['GET patients/p1/vital-signs'] = (r) => json({'data': [for (var n = 0; n < 6; n++) {'id': 'v$n', 'recorded_at': '2026-12-2${n}T09:00:00Z', 'pulse_bpm': 70 + n}]});
    await open(t, rig, desk: true);
    int asked(String end) => rig.server.requests.where((r) => r.url.path.endsWith(end)).length;
    final page = find.byType(Scrollable).first;
    for (final by in const [-3000.0, 3000.0]) {
      await t.drag(page, Offset(0, by));
      await t.pump();      // one frame: nothing may have to be waited for
      if (by < 0) expect(find.text('penicillin (life threatening)'), findsNothing, reason: 'It has to be out of view for this test to mean anything.');
    }
    expect(find.text('penicillin (life threatening)'), findsOneWidget);
    expect(find.text('Checking…'), findsNothing);
    expect([asked('medical-history'), asked('/encounters')], [1, 1]);
  });

  testWidgets('does not even ask for allergies when the role cannot read history', (t) async {
    final rig = rigFor(['patients.view']);
    await open(t, rig);
    expect(find.text('Allergies'), findsNothing);
    expect(rig.server.requests.where((r) => r.url.path.endsWith('medical-history')), isEmpty);
  });

  testWidgets('a refusal from the server is explained, not hidden as "none recorded"', (t) async {
    await open(t, rigFor(['patients.view', 'patient-history.view'], historyForbidden: true));
    expect(find.textContaining('Allergies could not be loaded'), findsOneWidget);
    expect(find.text('None recorded'), findsNothing);
  });
}

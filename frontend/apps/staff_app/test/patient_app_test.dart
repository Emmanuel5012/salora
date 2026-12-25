import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/features/lab/lab_screens.dart';
import 'package:salora_staff/features/patients/patient_app_screen.dart';
import 'package:salora_staff/features/patients/patient_repository.dart';

import 'helpers.dart';

final _patient = PatientSummary(id: 'p1', mrn: 'MRN-1', name: 'Ada Okafor', dateOfBirth: '1990-01-01', sex: 'female', status: 'active');
const _route = 'patients/p1/app-access';
final _on = {'data': {'connected': true, 'connected_at': '2027-03-02T07:00:00Z'}};
final _off = {'data': {'connected': false, 'connected_at': null}};

Future<Rig> _open(WidgetTester t) async {
  final rig = await readyRig(['patients.view', 'patients.update']);
  rig.server.routes['GET $_route'] = (r) => json(_off);
  await t.pumpWidget(appWith(rig.session, PatientAppScreen(patient: _patient)));
  await t.pumpAndSettle();
  return rig;
}

void main() {
  testWidgets('a code is sent only after the ID box is ticked', (t) async {
    final rig = await _open(t);
    rig.server.routes['POST $_route'] = (r) => json(_on, 201);
    await t.enterText(find.byType(TextField), 'ABCD-2345');
    await t.tap(find.text('Connect'));
    await t.pumpAndSettle();
    expect(find.textContaining('Check the person'), findsOneWidget);
    expect(rig.server.requests.where((r) => r.method == 'POST' && r.url.path.endsWith('app-access')), isEmpty);

    await t.tap(find.byType(Checkbox));
    await t.pumpAndSettle();
    await t.tap(find.text('Connect'));
    await t.pumpAndSettle();
    expect(jsonDecodeMap(rig.server.last('POST $_route').body), {'code': 'ABCD-2345', 'identity_checked': true});
    expect(find.textContaining('Connected since'), findsOneWidget);
  });

  testWidgets('different details are never accepted without a second look', (t) async {
    // The progress bar keeps moving behind the question, so the screen never becomes still.
    Future<void> settle() async {
      await t.pump();
      await t.pump(const Duration(seconds: 1));
    }

    final rig = await _open(t);
    rig.server.routes['POST $_route'] = (r) => jsonDecodeMap(r.body)['details_confirmed'] == true ? json(_on, 201) : json({'error': {'code': 'details_differ', 'message': 'The app was set up with a different date of birth.'}}, 409);
    await t.enterText(find.byType(TextField), 'ABCD-2345');
    await t.tap(find.byType(Checkbox));
    await t.pumpAndSettle();
    await t.tap(find.text('Connect'));
    await settle();
    await t.tap(find.text('Cancel'));
    await t.pumpAndSettle();
    expect(find.textContaining('different date of birth'), findsOneWidget);
    expect(find.textContaining('Connected since'), findsNothing);

    await t.tap(find.text('Connect'));
    await settle();
    await t.tap(find.text('It is the right person'));
    await t.pumpAndSettle();
    expect(find.textContaining('Connected since'), findsOneWidget);
  });

  testWidgets('a connected app can be disconnected after asking', (t) async {
    final rig = await readyRig(['patients.view', 'patients.update']);
    rig.server.routes['GET $_route'] = (r) => json(_on);
    rig.server.routes['DELETE $_route'] = (r) => json(_off);
    await t.pumpWidget(appWith(rig.session, PatientAppScreen(patient: _patient)));
    await t.pumpAndSettle();
    await t.tap(find.text('Disconnect the app'));
    await t.pumpAndSettle();
    await t.tap(find.text('Disconnect'));
    await t.pumpAndSettle();
    expect(find.text('Connect'), findsOneWidget);
  });

  testWidgets('a clinician releases a result with a message; others see no button', (t) async {
    var released = false;
    Future<Rig> show(List<String> permissions) async {
      final rig = await readyRig(permissions);
      rig.server.routes['GET lab-requests/r1/report'] = (r) => json({'data': {'request_id': 'r1', 'status': 'completed', 'complete': true, 'tests': [{'item_id': 'i1', 'released_at': released ? '2027-03-02T07:00:00Z' : null, 'test': 'Full blood count', 'results': <Object>[]}]}});
      rig.server.routes['POST lab-request-items/i1/release'] = (r) {
        released = true;
        return json({'data': {'id': 'i1'}});
      };
      await t.pumpWidget(appWith(rig.session, LabReportScreen(key: UniqueKey(), requestId: 'r1', status: 'completed')));
      await t.pumpAndSettle();
      return rig;
    }

    await show(['lab-results.view']);
    expect(find.text('Release to patient'), findsNothing);
    final rig = await show(['lab-results.view', 'lab-results.release']);
    await t.tap(find.text('Release to patient'));
    await t.pumpAndSettle();
    await t.tap(find.text('Not yet'));
    await t.pumpAndSettle();
    expect(released, isFalse);
    await t.tap(find.text('Release to patient'));
    await t.pumpAndSettle();
    await t.enterText(find.byType(TextField), 'All fine.');
    await t.tap(find.text('Release'));
    await t.pumpAndSettle();
    expect(jsonDecodeMap(rig.server.last('POST lab-request-items/i1/release').body), {'message': 'All fine.'});
    expect(find.textContaining('Released to the patient'), findsOneWidget);
    expect(find.text('Release to patient'), findsNothing);
  });
}

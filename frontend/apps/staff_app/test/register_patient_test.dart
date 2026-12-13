import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/features/appointments/appointment_repository.dart';
import 'package:salora_staff/features/patients/patient_repository.dart';
import 'package:salora_staff/features/patients/patient_search_screen.dart';
import 'package:salora_staff/features/patients/register_patient_screen.dart';
import 'package:salora_staff/features/patients/registration_rules.dart';

import 'helpers.dart';

final _oneFacility = [FacilityInfo('f1', 'Main Hospital')];

Future<Rig> rigFor({List<String> permissions = const ['patients.view', 'patients.register']}) async {
  final rig = await readyRig(permissions);
  // What the patient screen asks for after a registration.
  rig.server.routes['GET patients/new1'] = (r) => json({'data': {'id': 'new1', 'mrn': 'GH-000451', 'name': 'Chidi Eze', 'date_of_birth': '2001-07-09', 'sex': 'male', 'status': 'active', 'contacts': [], 'identifiers': []}});
  rig.server.routes['GET patients/old1'] = (r) => json({'data': {'id': 'old1', 'mrn': 'GH-000100', 'name': 'Chidi Eze', 'date_of_birth': '2001-07-09', 'sex': 'male', 'status': 'active', 'contacts': [], 'identifiers': []}});
  return rig;
}

Future<void> open(WidgetTester t, Rig rig, {List<FacilityInfo>? facilities}) async {
  t.view.physicalSize = const Size(800, 3000);
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
  await t.pumpWidget(appWith(rig.session, RegisterPatientScreen(key: UniqueKey(), facilities: facilities ?? _oneFacility)));
  await t.pumpAndSettle();
}

Future<void> fill(WidgetTester t, {String first = 'Chidi', String last = 'Eze', String dob = '2001-07-09', String sex = 'Male'}) async {
  await t.enterText(find.widgetWithText(TextField, 'First name'), first);
  await t.enterText(find.widgetWithText(TextField, 'Last name'), last);
  await t.enterText(find.widgetWithText(TextField, 'Date of birth (year-month-day)'), dob);
  if (sex.isNotEmpty) await t.tap(find.text(sex));
  await t.pump();
}

Map<String, dynamic> candidate(String id, String name) => {'patient_id': id, 'mrn': 'GH-000100', 'name': name, 'date_of_birth': '2001-07-09', 'score': 90, 'reasons': ['same name', 'same date of birth']};

void main() {
  test('the new-patient rules are shared by online and offline registration', () {
    expect(checkNewPatient(firstName: 'A', lastName: 'B', dateOfBirth: '1990-01-01', sex: 'male'), isNull);
    expect(checkNewPatient(firstName: '', lastName: 'B', dateOfBirth: '1990-01-01', sex: 'male'), contains('first name'));
    expect(checkNewPatient(firstName: 'A', lastName: 'B', dateOfBirth: '1990-01-01', sex: ''), contains('Choose'));
  });

  testWidgets('a mistake is explained before anything is sent', (t) async {
    final rig = await rigFor();
    await open(t, rig);
    await t.tap(find.text('Register'));
    await t.pumpAndSettle();
    expect(find.textContaining('Enter the first name'), findsOneWidget);
    await fill(t, dob: '09/07/2001');
    await t.tap(find.text('Register'));
    await t.pumpAndSettle();
    expect(find.textContaining('Enter the date of birth as year-month-day'), findsOneWidget);
    expect(rig.server.requests.where((r) => r.method == 'POST' && r.url.path.endsWith('/patients')), isEmpty);
  });

  testWidgets('registering sends the trimmed details and opens the new patient', (t) async {
    final rig = await rigFor();
    rig.server.routes['POST patients'] = (r) => json({'data': {'id': 'new1', 'mrn': 'GH-000451', 'first_name': 'Chidi', 'last_name': 'Eze', 'date_of_birth': '2001-07-09', 'sex': 'male', 'status': 'active'}}, 201);
    await open(t, rig);
    await fill(t);
    await t.enterText(find.widgetWithText(TextField, 'Phone (optional)'), ' 0803 000 0000 ');
    await t.tap(find.text('Register'));
    await t.pumpAndSettle();
    expect(jsonDecodeMap(rig.server.last('POST patients').body), {'first_name': 'Chidi', 'last_name': 'Eze', 'date_of_birth': '2001-07-09', 'sex': 'male', 'phone': '0803 000 0000', 'registered_facility_id': 'f1'});
    expect(find.text('MRN GH-000451'), findsOneWidget, reason: 'The new patient\'s screen is shown.');
  });

  testWidgets('a possible duplicate is shown for a person to decide; "register anyway" resends with the confirmation', (t) async {
    final rig = await rigFor();
    var calls = 0;
    rig.server.routes['POST patients'] = (r) {
      calls++;
      if (jsonDecodeMap(r.body)['confirm_not_duplicate'] == true) {
        return json({'data': {'id': 'new1', 'mrn': 'GH-000451', 'first_name': 'Chidi', 'last_name': 'Eze', 'date_of_birth': '2001-07-09', 'sex': 'male', 'status': 'active'}}, 201);
      }
      return json({'error': {'code': 'possible_duplicates', 'message': 'Similar patients already exist.', 'details': {'candidates': [candidate('old1', 'Chidi Eze')]}}}, 409);
    };
    await open(t, rig);
    await fill(t);
    await t.tap(find.text('Register'));
    await t.pumpAndSettle();
    expect(find.text('Someone similar is already registered.'), findsOneWidget);
    expect(find.textContaining('GH-000100'), findsOneWidget);
    expect(find.textContaining('same name, same date of birth'), findsOneWidget);
    expect(calls, 1);

    await t.tap(find.text('This is a different person: register anyway'));
    await t.pumpAndSettle();
    expect(calls, 2);
    expect(find.text('MRN GH-000451'), findsOneWidget);
  });

  testWidgets('an exact identifier match cannot be overridden; the existing record can be opened', (t) async {
    final rig = await rigFor();
    rig.server.routes['POST patients'] = (r) => json({'error': {'code': 'patient_already_exists', 'message': 'A patient with the same identifier is already registered.', 'details': {'candidates': [candidate('old1', 'Chidi Eze')]}}}, 409);
    await open(t, rig);
    await fill(t);
    await t.tap(find.text('Register'));
    await t.pumpAndSettle();
    expect(find.text('This person is already registered.'), findsOneWidget);
    expect(find.text('This is a different person: register anyway'), findsNothing);
    await t.tap(find.text('Open'));
    await t.pumpAndSettle();
    expect(find.text('MRN GH-000100'), findsOneWidget);
  });

  testWidgets('with several facilities one must be chosen; with one it is chosen for you', (t) async {
    final rig = await rigFor();
    rig.server.routes['POST patients'] = (r) => json({'data': {'id': 'new1', 'mrn': 'GH-000451', 'first_name': 'Chidi', 'last_name': 'Eze', 'date_of_birth': '2001-07-09', 'sex': 'male', 'status': 'active'}}, 201);
    await open(t, rig, facilities: [FacilityInfo('f1', 'Main Hospital'), FacilityInfo('f2', 'Annex')]);
    await fill(t);
    await t.tap(find.text('Register'));
    await t.pumpAndSettle();
    expect(find.textContaining('Choose the facility'), findsOneWidget);
    await t.tap(find.text('Registered at'));
    await t.pumpAndSettle();
    await t.tap(find.text('Annex').last);
    await t.pumpAndSettle();
    await t.tap(find.text('Register'));
    await t.pumpAndSettle();
    expect(jsonDecodeMap(rig.server.last('POST patients').body)['registered_facility_id'], 'f2');
  });

  testWidgets('another server refusal is shown in words', (t) async {
    final rig = await rigFor();
    rig.server.routes['POST patients'] = (r) => json({'error': {'code': 'validation_failed', 'message': 'The given data was invalid.', 'details': {'email': ['The email field must be a valid email address.']}}}, 422);
    await open(t, rig);
    await fill(t);
    await t.tap(find.text('Register'));
    await t.pumpAndSettle();
    expect(find.textContaining('valid email address'), findsOneWidget);
  });

  testWidgets('the Register button is on the search screen only for people who may register, and not when choosing a patient', (t) async {
    final desk = await rigFor();
    await t.pumpWidget(appWith(desk.session, PatientSearchScreen(key: UniqueKey(), repository: PatientRepository(desk.api))));
    await t.pumpAndSettle();
    expect(find.text('Register'), findsOneWidget);

    await t.pumpWidget(appWith(desk.session, PatientSearchScreen(key: UniqueKey(), pickMode: true, repository: PatientRepository(desk.api))));
    await t.pumpAndSettle();
    expect(find.text('Register'), findsNothing);

    final nurse = await rigFor(permissions: ['patients.view']);
    await t.pumpWidget(appWith(nurse.session, PatientSearchScreen(key: UniqueKey(), repository: PatientRepository(nurse.api))));
    await t.pumpAndSettle();
    expect(find.text('Register'), findsNothing);
  });
}

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/core/parts.dart';
import 'package:salora_staff/core/theme.dart';
import 'package:salora_staff/features/lab/lab_repository.dart';
import 'package:salora_staff/features/lab/lab_screens.dart';
import 'package:salora_staff/features/patients/patient_detail_screen.dart';
import 'package:salora_staff/features/patients/patient_repository.dart';

import 'helpers.dart';

final _patient = PatientSummary(id: 'p1', mrn: 'MRN-1', name: 'Ada Okafor', dateOfBirth: '1990-01-01', sex: 'female', status: 'active');

Map<String, dynamic> req(String id, String status, {String priority = 'routine', String created = '2027-03-02T07:00:00Z'}) => {'id': id, 'patient_id': 'p1', 'facility_id': 'f1', 'priority': priority, 'status': status, 'encounter_id': null, 'created_at': created};

Map<String, dynamic> row(String parameter, Object value, {String? unit, String? flag, String? reference}) => {'id': 'r-$parameter', 'parameter': parameter, 'value': value, 'unit': unit, 'flag': flag, 'reference': reference};

void size(WidgetTester t) {
  t.view.physicalSize = const Size(800, 2400);
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
}

void main() {
  test('abnormal means anything the server flags other than normal', () {
    expect(LabResultRow.fromJson(row('Hb', 9.1, flag: 'L')).abnormal, true);
    expect(LabResultRow.fromJson(row('Hb', 13, flag: 'normal')).abnormal, false);
    expect(LabResultRow.fromJson(row('Hb', 13, flag: 'N')).abnormal, false);
    expect(LabResultRow.fromJson(row('Hb', 13, flag: 'unflagged')).abnormal, false, reason: 'there was no range to compare it with, so it is not a finding');
    expect(LabResultRow.fromJson(row('K', 6.9, flag: 'critical_high')).flagText, 'Critically high');
    expect(LabResultRow.fromJson(row('Hb', 13)).abnormal, false);
    expect(LabResultRow.fromJson(row('Hb', 13, flag: '')).abnormal, false);
  });

  test('values the server sends as numbers or text are both shown', () {
    expect(LabResultRow.fromJson(row('Hb', 13.5)).value, '13.5');
    expect(LabResultRow.fromJson(row('Malaria', 'Positive')).value, 'Positive');
  });

  testWidgets('requests are listed newest first with their stage and urgency; cancelled ones do not open', (t) async {
    size(t);
    final rig = await readyRig(['patients.view', 'lab-results.view']);
    rig.server.routes['GET lab-requests'] = (r) => json({'data': [req('old', 'completed', created: '2027-03-01T07:00:00Z'), req('new', 'collected', priority: 'stat', created: '2027-03-02T07:00:00Z'), req('gone', 'cancelled', created: '2027-02-01T07:00:00Z')]});
    await t.pumpWidget(appWith(rig.session, LabRequestListScreen(key: UniqueKey(), patient: _patient)));
    await t.pumpAndSettle();
    expect(rig.server.last('GET lab-requests').url.queryParameters['patient_id'], 'p1');
    final rows = [for (final w in t.widgetList<RowCard>(find.byType(RowCard))) w.pills.cast<Pill>().map((p) => p.text).join(' · ')];
    expect(rows, ['Sample collected · STAT (immediately)', 'Results ready · Routine', 'Cancelled · Routine']);
    await t.tap(find.text('Cancelled'));
    await t.pumpAndSettle();
    expect(find.text('Lab report'), findsNothing, reason: 'A cancelled request has no report.');
  });

  testWidgets('no requests and a failed load are both explained', (t) async {
    size(t);
    final rig = await readyRig(['patients.view', 'lab-results.view']);
    rig.server.routes['GET lab-requests'] = (r) => json({'data': []});
    await t.pumpWidget(appWith(rig.session, LabRequestListScreen(key: UniqueKey(), patient: _patient)));
    await t.pumpAndSettle();
    expect(find.text('No laboratory requests for this patient.'), findsOneWidget);

    final broken = await readyRig(['patients.view', 'lab-results.view']);
    broken.server.routes['GET lab-requests'] = (r) => json({'error': {'code': 'forbidden', 'message': 'This action is unauthorized.'}}, 403);
    await t.pumpWidget(appWith(broken.session, LabRequestListScreen(key: UniqueKey(), patient: _patient)));
    await t.pumpAndSettle();
    expect(find.textContaining('unauthorized'), findsOneWidget);
  });

  testWidgets('a report shows verified results with units, abnormal values marked, and the reference range', (t) async {
    size(t);
    final rig = await readyRig(['patients.view', 'lab-results.view']);
    rig.server.routes['GET lab-requests'] = (r) => json({'data': [req('r1', 'completed')]});
    rig.server.routes['GET lab-requests/r1/report'] = (r) => json({'data': {
          'request_id': 'r1', 'number': 'LAB-000001', 'patient_id': 'p1', 'status': 'completed', 'complete': true,
          'patient': {'name': 'Ada Okafor', 'mrn': 'MRN-1', 'date_of_birth': '1990-01-01', 'sex': 'female'},
          'tests': [
            {'test': 'Full blood count', 'results': [row('Haemoglobin', 9.1, unit: 'g/dL', flag: 'L', reference: '12.0 - 15.5'), row('White cells', 6.2, unit: '10^9/L', flag: 'normal', reference: '4.0 - 11.0')]},
            {'test': 'Urine culture', 'results': [], 'microbiology': {'version': 1, 'growth': 'growth', 'gram_stain': null, 'comment': null, 'isolates': [
              {'organism': 'Escherichia coli', 'colony_count': '>10^5 CFU/mL', 'susceptibilities': [{'antibiotic': 'Nitrofurantoin', 'interpretation': 'S'}, {'antibiotic': 'Ampicillin', 'interpretation': 'R'}, {'antibiotic': 'Gentamicin', 'interpretation': 'S'}]},
            ]}},
            {'test': 'Malaria film', 'results': [row('Parasites', 'Not seen')]},
            {'test': 'Lactate', 'results': [row('Lactate', 1.4, unit: 'mmol/L', flag: 'unflagged')]},
          ],
        }});
    await t.pumpWidget(appWith(rig.session, LabRequestListScreen(key: UniqueKey(), patient: _patient)));
    await t.pumpAndSettle();
    await t.tap(find.text('Results ready'));
    await t.pumpAndSettle();
    expect(find.text('All results are verified.'), findsOneWidget);
    expect(find.text('MRN-1 · born 1990-01-01 · female'), findsOneWidget, reason: 'a result page says whose results these are');
    expect(find.text('Escherichia coli · >10^5 CFU/mL'), findsOneWidget);
    expect(find.text('Susceptible: Nitrofurantoin, Gentamicin'), findsOneWidget);
    expect(find.text('Resistant: Ampicillin'), findsOneWidget);
    expect(find.text('Full blood count'), findsOneWidget);
    expect(find.text('Low'), findsOneWidget, reason: 'said in words, and only for the one value outside its range');
    expect(find.byIcon(Icons.warning_amber_rounded), findsOneWidget);
    expect(find.text('No reference range'), findsOneWidget);
    expect(t.widget<Text>(find.text('1.4 mmol/L')).style?.color, isNot(SaloraColors.red));
    expect(find.text('6.2 10^9/L'), findsOneWidget);
    expect(find.text('Reference 12.0 - 15.5'), findsOneWidget);
    expect(find.text('Not seen'), findsOneWidget);
    final low = t.widget<Text>(find.text('9.1 g/dL'));
    expect(low.style?.fontWeight, FontWeight.w700, reason: 'An abnormal value stands out.');
  });

  testWidgets('a report that is not complete says so, and shows only what is verified', (t) async {
    size(t);
    final rig = await readyRig(['patients.view', 'lab-results.view']);
    rig.server.routes['GET lab-requests/r1/report'] = (r) => json({'data': {'request_id': 'r1', 'patient_id': 'p1', 'status': 'in_progress', 'complete': false, 'tests': [], 'pending_tests': ['Potassium']}});
    await t.pumpWidget(appWith(rig.session, LabReportScreen(key: UniqueKey(), requestId: 'r1', status: 'in_progress')));
    await t.pumpAndSettle();
    expect(find.textContaining('Some results are not ready yet: Potassium.'), findsOneWidget);
    expect(find.text('No verified results yet.'), findsOneWidget);
  });

  testWidgets('the patient screen offers Lab results, Visits and notes only to those who may read them', (t) async {
    size(t);
    Future<void> show(List<String> perms) async {
      final rig = await readyRig(perms);
      rig.server.routes['GET patients/p1'] = (r) => json({'data': {'id': 'p1', 'mrn': 'MRN-1', 'name': 'Ada Okafor', 'date_of_birth': '1990-01-01', 'sex': 'female', 'status': 'active', 'contacts': [], 'identifiers': []}});
      rig.server.routes['GET patients/p1/medical-history'] = (r) => json({'data': {'allergies': [], 'conditions': [], 'alerts': []}});
      await t.pumpWidget(appWith(rig.session, PatientDetailScreen(key: UniqueKey(), patient: _patient)));
      await t.pumpAndSettle();
    }

    await show(['patients.view', 'lab-results.view', 'clinical-notes.view']);
    expect(find.text('Lab results'), findsOneWidget);
    expect(find.text('Visits and notes'), findsOneWidget);
    await show(['patients.view']);
    expect(find.text('Lab results'), findsNothing);
    expect(find.text('Visits and notes'), findsNothing);
  });
}

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/core/parts.dart';
import 'package:salora_staff/features/lab/lab_qc_screen.dart';
import 'package:salora_staff/features/lab/lab_repository.dart';
import 'package:salora_staff/features/lab/lab_request_screen.dart';
import 'package:salora_staff/features/lab/lab_screens.dart';
import 'package:salora_staff/features/lab/lab_worklist_screen.dart';

import 'helpers.dart';

/// The laboratory's own screens: what is offered to whom, what is sent, and what is said when the server refuses.
const scientist = ['patients.view', 'lab-requests.create', 'lab-results.view', 'lab-results.enter', 'lab-results.verify', 'lab-samples.collect', 'lab-samples.manage', 'lab-qc.manage'];
const nurse = ['patients.view', 'lab-results.view', 'lab-samples.collect'];

final _now = DateTime.utc(2027, 3, 2, 10).toLocal();
const _who = {'id': 'p1', 'mrn': 'MRN-1', 'name': 'Bola Ade', 'date_of_birth': '1990-05-17', 'sex': 'female'};

Map<String, dynamic> line(String id, List<String> needs, {String priority = 'routine', bool overdue = false, String status = 'ordered', String name = 'Bola Ade'}) =>
    {'id': id, 'request_number': 'LAB-$id', 'patient_id': 'p1', 'priority': priority, 'status': status, 'created_at': '2027-03-02T07:45:00Z', 'patient': {..._who, 'name': name}, 'tests': ['Haemoglobin', 'Malaria film'], 'overdue': overdue, 'needs': needs};

const _hb = {'id': 'hb', 'name': 'Haemoglobin', 'unit': 'g/dL', 'result_type': 'numeric', 'options': null, 'qc_problem': null};
const _film = {'id': 'mp', 'name': 'Parasites', 'unit': null, 'result_type': 'option', 'options': ['Not seen', 'Seen'], 'qc_problem': null};

Map<String, dynamic> item(String id, String test, String status, {List<Map<String, dynamic>> parameters = const [_hb], List<Map<String, dynamic>> results = const [], Map<String, dynamic> more = const {}}) =>
    {'id': id, 'test': test, 'status': status, 'kind': 'standard', 'specimen_type': 'blood', 'container': 'EDTA tube', 'parameters': parameters, 'results': results, 'due_at': null, 'overdue': false, ...more};

Map<String, dynamic> value(String parameter, String v, {String flag = 'normal', Map<String, dynamic> more = const {}}) => {'id': 'r-$parameter', 'parameter': parameter, 'value': v, 'unit': 'g/dL', 'flag': flag, 'reference': '12 - 16', ...more};
Map<String, dynamic> tube(String status, {String id = 's1', String? because}) => {'id': id, 'accession_number': 'ACC-20270302-0001', 'specimen_type': 'blood', 'status': status, 'collected_at': '2027-03-02T08:00:00Z', 'rejection_reason': because};

Map<String, dynamic> request(List<Map<String, dynamic>> items, {List<Map<String, dynamic>> samples = const [], String status = 'in_progress'}) => {
      'id': 'q1', 'request_number': 'LAB-000001', 'facility_id': 'f1', 'priority': 'stat', 'status': status, 'patient': _who, 'clinical_notes': 'Pale, tired for two weeks', 'ordered_by_name': 'Dr Musa', 'created_at': '2027-03-02T07:00:00Z', 'needs': [], 'items': items, 'samples': samples,
    };

void size(WidgetTester t) {
  t.view.physicalSize = const Size(900, 2600);
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
}

Future<Rig> openRequest(WidgetTester t, Map<String, dynamic> Function() answer, {List<String> may = scientist}) async {
  size(t);
  final rig = await readyRig(may);
  rig.server.routes['GET lab-requests/q1'] = (r) => json({'data': answer()});
  await t.pumpWidget(appWith(rig.session, const LabRequestScreen(requestId: 'q1')));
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

void main() {
  group('the worklist', () {
    Future<Rig> open(WidgetTester t, List<String> may, List<Map<String, dynamic>> rows, {Map<String, int> counts = const {}, Duration? every}) async {
      size(t);
      final rig = await readyRig(may);
      rig.server.routes['GET lab-requests'] = (r) => json({'data': rows, 'next_cursor': null, 'counts': counts});
      await t.pumpWidget(appWith(rig.session, LabWorklistScreen(now: () => _now, lookEvery: every)));
      await t.pumpAndSettle();
      return rig;
    }

    testWidgets('says what each request waits for, how urgent it is and for how long', (t) async {
      final rig = await open(t, scientist, [line('1', ['receive', 'enter'], priority: 'stat', overdue: true)], counts: {'open': 7, 'collect': 2, 'receive': 1, 'enter': 3, 'verify': 0, 'overdue': 1});
      expect(rig.server.last('GET lab-requests').url.queryParameters, {'needs': 'open', 'counts': '1'});
      final card = t.widget<RowCard>(find.byType(RowCard));
      expect(card.pills.cast<Pill>().map((p) => p.text), ['STAT (immediately)', 'Overdue', 'Sample to receive', 'Results to enter']);
      expect(card.text, 'Haemoglobin, Malaria film\nMRN-1 · LAB-1 · waiting 2 h 15 min');
      expect([for (final c in t.widgetList<ChoiceChip>(find.byType(ChoiceChip))) (c.label as Text).data], ['All open (7)', 'To collect (2)', 'To receive (1)', 'To enter (3)', 'To verify (0)', 'Overdue (1)']);

      await press(t, find.text('To verify (0)'));
      expect(rig.server.last('GET lab-requests').url.queryParameters['needs'], 'verify');
      await press(t, find.text('Overdue (1)'));
      expect(rig.server.last('GET lab-requests').url.queryParameters, {'overdue': '1', 'counts': '1'});
    });

    testWidgets('someone who only takes samples starts with those and is not offered bench work', (t) async {
      final rig = await open(t, nurse, const []);
      expect(rig.server.last('GET lab-requests').url.queryParameters['needs'], 'collect');
      expect([for (final c in t.widgetList<ChoiceChip>(find.byType(ChoiceChip))) (c.label as Text).data], ['To collect', 'All open', 'Overdue']);
      expect(find.text('No samples are waiting to be collected.'), findsOneWidget);
      expect(find.byTooltip('Quality control'), findsNothing);
    });

    testWidgets('a scanned tube opens its request; an unknown number says so', (t) async {
      final rig = await open(t, scientist, [line('1', ['enter']), line('2', ['enter'])]);
      rig.server.routes['GET lab-requests/1'] = (r) => json({'data': request([item('i1', 'Haemoglobin', 'pending')])});
      rig.server.routes['GET lab-requests'] = (r) => json({'data': r.url.queryParameters['q'] == 'ACC-1' ? [line('1', ['enter'])] : [], 'next_cursor': null});
      await t.enterText(find.byType(TextField), 'ACC-9');
      await t.testTextInput.receiveAction(TextInputAction.search);
      await t.pumpAndSettle();
      expect(find.text('Nothing has the number "ACC-9".'), findsOneWidget);
      await t.enterText(find.byType(TextField), ' ACC-1 ');
      await t.testTextInput.receiveAction(TextInputAction.search);
      await t.pumpAndSettle();
      expect(find.byType(LabRequestScreen), findsOneWidget);
    });

    testWidgets('further pages are added below', (t) async {
      size(t);
      final rig = await readyRig(scientist);
      rig.server.routes['GET lab-requests'] = (r) => json(r.url.queryParameters['cursor'] == 'c2' ? {'data': [line('2', ['enter'])], 'next_cursor': null} : {'data': [line('1', ['enter'])], 'next_cursor': 'c2'});
      await t.pumpWidget(appWith(rig.session, LabWorklistScreen(now: () => _now, lookEvery: null)));
      await t.pumpAndSettle();
      await press(t, find.text('Show more'));
      expect(find.byType(RowCard), findsNWidgets(2));
      expect(find.text('Show more'), findsNothing);
    });

    testWidgets('new work is announced, and the list does not move until it is asked for', (t) async {
      final rig = await open(t, scientist, [line('1', ['enter'])], every: const Duration(minutes: 1));
      await t.pump(const Duration(minutes: 1));
      await t.pumpAndSettle();
      expect(find.textContaining('The work has changed'), findsNothing, reason: 'nothing is different');

      rig.server.routes['GET lab-requests'] = (r) => json({'data': [line('9', ['collect'], priority: 'stat', name: 'Musa Bello'), line('1', ['enter'])], 'next_cursor': null, 'counts': {}});
      await t.pump(const Duration(minutes: 1));
      await t.pumpAndSettle();
      expect(find.text('Musa Bello'), findsNothing);
      await press(t, find.textContaining('The work has changed'));
      expect(find.text('Musa Bello'), findsOneWidget);
      expect(find.textContaining('The work has changed'), findsNothing);
    });

    testWidgets('a failure is said and can be retried', (t) async {
      size(t);
      final rig = await readyRig(scientist);
      rig.server.routes['GET lab-requests'] = (r) => json({'error': {'code': 'x', 'message': 'The laboratory list is not available.'}}, 500);
      await t.pumpWidget(appWith(rig.session, LabWorklistScreen(now: () => _now, lookEvery: null)));
      await t.pumpAndSettle();
      expect(find.text('The laboratory list is not available.'), findsOneWidget);
      rig.server.routes['GET lab-requests'] = (r) => json({'data': [line('1', ['enter'])], 'next_cursor': null});
      await press(t, find.byTooltip('Refresh'));
      expect(find.byType(RowCard), findsOneWidget);
    });
  });

  test('a waiting time is said in the largest unit that fits', () {
    final t = DateTime(2027, 3, 2, 10);
    expect([for (final d in const [Duration(seconds: 20), Duration(minutes: 5), Duration(hours: 3), Duration(hours: 3, minutes: 7), Duration(days: 1), Duration(days: 4)]) waited(t.subtract(d), t)],
        ['just now', 'waiting 5 min', 'waiting 3 h', 'waiting 3 h 7 min', 'waiting 1 day', 'waiting 4 days']);
  });

  group('samples', () {
    testWidgets('are recorded for the named patient, and the number for each tube is shown', (t) async {
      var tubes = <Map<String, dynamic>>[];
      final rig = await openRequest(t, () => request([item('i1', 'Haemoglobin', 'pending')], samples: tubes, status: 'ordered'), may: nurse);
      expect(find.text('Blood · EDTA tube · for Haemoglobin'), findsOneWidget);
      expect(find.text('Pale, tired for two weeks'), findsOneWidget);
      rig.server.routes['POST lab-requests/q1/samples'] = (r) {
        tubes = [tube('collected')];
        return json({'data': tubes}, 201);
      };
      await press(t, find.text('Record the collection'));
      expect(find.textContaining('This is recorded for Bola Ade, born 1990-05-17.'), findsOneWidget);
      await press(t, find.text('Samples taken'));
      expect(find.text('Write the number on the tube: Blood ACC-20270302-0001.'), findsOneWidget);
      expect(find.text('Not received yet'), findsOneWidget);
      expect(find.text('Receive'), findsNothing, reason: 'the laboratory receives them, not the ward');
      expect(find.text('Record the collection'), findsNothing);
    });

    testWidgets('are received, or rejected with a reason so that a new one is taken', (t) async {
      var state = tube('collected');
      final rig = await openRequest(t, () => request([item('i1', 'Haemoglobin', 'pending')], samples: [state], status: 'collected'));
      rig.server.routes['POST lab-samples/s1/receive'] = (r) {
        state = tube('received');
        return json({'data': state});
      };
      await press(t, find.text('Receive'));
      expect(find.text('ACC-20270302-0001 was received.'), findsOneWidget);
      expect(find.text('Results to enter'), findsOneWidget);

      rig.server.routes['POST lab-samples/s1/reject'] = (r) {
        state = tube('rejected', because: 'Clotted');
        return json({'data': state});
      };
      await press(t, find.text('Reject'));
      expect(t.widget<FilledButton>(find.widgetWithText(FilledButton, 'Reject the sample')).onPressed, isNull, reason: 'a reason is needed');
      await press(t, find.widgetWithText(ChoiceChip, 'Clotted'));
      await press(t, find.text('Reject the sample'));
      expect(sent(rig, 'POST lab-samples/s1/reject'), {'reason': 'Clotted'});
      expect(find.text('Needs a sample'), findsOneWidget);
      expect(find.text('Record the collection'), findsOneWidget);
    });
  });

  group('results', () {
    testWidgets('are all needed, checked for numbers, and a dangerous one is said at once', (t) async {
      var test = item('i1', 'Blood count and film', 'pending', parameters: const [_hb, _film]);
      final rig = await openRequest(t, () => request([test], samples: [tube('received')]));
      await press(t, find.text('Save results'));
      expect(find.text('Enter a result'), findsNWidgets(2));
      await t.enterText(find.widgetWithText(TextFormField, 'Haemoglobin (g/dL)'), '5,1');
      await press(t, find.text('Save results'));
      expect(find.text('Enter a number, such as 13.5'), findsOneWidget);
      expect(rig.server.requests.where((r) => r.method == 'POST' && r.url.path.contains('results')), isEmpty);

      await t.enterText(find.widgetWithText(TextFormField, 'Haemoglobin (g/dL)'), ' 5.1 ');
      await press(t, find.byType(DropdownButtonFormField<String>));
      await press(t, find.text('Seen').last);
      await press(t, find.text('Add a comment'));
      await t.enterText(find.widgetWithText(TextFormField, 'Comment on Haemoglobin (optional)'), 'Repeated twice');
      rig.server.routes['POST lab-request-items/i1/results'] = (r) {
        final rows = [value('Haemoglobin', '5.1', flag: 'critical_low', more: {'comment': 'Repeated twice'}), {'id': 'r2', 'parameter': 'Parasites', 'value': 'Seen', 'flag': 'unflagged'}];
        test = item('i1', 'Blood count and film', 'resulted', results: rows, more: {'second_person_needed': true});
        return json({'data': rows}, 201);
      };
      await press(t, find.text('Save results'));
      expect(sent(rig, 'POST lab-request-items/i1/results'), {'results': [{'parameter_id': 'hb', 'value': '5.1', 'comment': 'Repeated twice'}, {'parameter_id': 'mp', 'value': 'Seen'}]});
      expect(find.textContaining('Haemoglobin 5.1 g/dL is critically low.'), findsOneWidget);
      expect(find.text('Haemoglobin: Repeated twice'), findsOneWidget);
      expect(find.text('You entered these results, so someone else has to verify them.'), findsOneWidget);
      expect(find.text('Verify'), findsNothing);
    });

    testWidgets('a refusal is said beside the form and nothing typed is lost', (t) async {
      final rig = await openRequest(t, () => request([item('i1', 'Haemoglobin', 'pending')], samples: [tube('received')]));
      rig.server.routes['POST lab-request-items/i1/results'] = (r) => json({'error': {'code': 'qc_failed', 'message': 'The latest quality-control run for Haemoglobin failed.'}}, 409);
      await t.enterText(find.widgetWithText(TextFormField, 'Haemoglobin (g/dL)'), '13');
      await press(t, find.text('Save results'));
      expect(find.text('The latest quality-control run for Haemoglobin failed.'), findsOneWidget);
      expect(find.text('13'), findsOneWidget);
    });

    testWidgets('leaving with something typed asks first', (t) async {
      size(t);
      final rig = await readyRig(scientist);
      rig.server.routes['GET lab-requests/q1'] = (r) => json({'data': request([item('i1', 'Haemoglobin', 'pending')], samples: [tube('received')])});
      await t.pumpWidget(appWith(rig.session, Builder(builder: (c) => TextButton(onPressed: () => Navigator.of(c).push(MaterialPageRoute<void>(builder: (_) => const LabRequestScreen(requestId: 'q1'))), child: const Text('go')))));
      await press(t, find.text('go'));
      await t.enterText(find.widgetWithText(TextFormField, 'Haemoglobin (g/dL)'), '13');
      await t.pump();
      await press(t, find.byType(BackButton));
      expect(find.text('Leave without saving?'), findsOneWidget);
      await press(t, find.text('Stay'));
      expect(find.text('13'), findsOneWidget);
    });

    testWidgets('wait for a control that passed, which can be recorded there', (t) async {
      var blocked = true;
      final rig = await openRequest(t, () => request([item('i1', 'Haemoglobin', 'pending', parameters: [{..._hb, 'qc_problem': blocked ? 'No passing quality-control run for Haemoglobin in the last 24 hours.' : null}])], samples: [tube('received')]));
      expect(find.text('No passing quality-control run for Haemoglobin in the last 24 hours.'), findsOneWidget);
      expect(find.text('Save results'), findsNothing);
      await press(t, find.text('Record the control for Haemoglobin'));
      await t.enterText(find.widgetWithText(TextFormField, 'Measured (g/dL)'), '13.1');
      await t.enterText(find.widgetWithText(TextFormField, 'Lowest allowed (g/dL)'), '14');
      await t.enterText(find.widgetWithText(TextFormField, 'Highest allowed (g/dL)'), '12');
      await press(t, find.text('Record'));
      expect(find.text('Below the lowest allowed'), findsOneWidget);
      await t.enterText(find.widgetWithText(TextFormField, 'Lowest allowed (g/dL)'), '12');
      await t.enterText(find.widgetWithText(TextFormField, 'Highest allowed (g/dL)'), '14');
      rig.server.routes['POST lab-quality-controls'] = (r) {
        blocked = false;
        return json({'data': {'outcome': 'pass'}}, 201);
      };
      await press(t, find.text('Record'));
      expect(sent(rig, 'POST lab-quality-controls'), {'facility_id': 'f1', 'parameter_id': 'hb', 'level': 'normal', 'measured_value': 13.1, 'acceptable_low': 12.0, 'acceptable_high': 14.0});
      expect(find.text('The control for Haemoglobin passed. Results can be entered.'), findsOneWidget);
      expect(find.text('Save results'), findsOneWidget);
    });
  });

  group('verifying', () {
    testWidgets('a value far from the last one has to be looked at first', (t) async {
      var test = item('i1', 'Haemoglobin', 'resulted', results: [value('Haemoglobin', '8.8', flag: 'low', more: {'delta_flag': true, 'delta_previous': 13, 'delta_change_percent': -32.3})]);
      final rig = await openRequest(t, () => request([test], samples: [tube('processing')]));
      expect(find.textContaining('Haemoglobin was 13 g/dL the last time, a change of -32.3%.'), findsOneWidget);
      await press(t, find.text('Verify'));
      final yes = find.descendant(of: find.byType(AlertDialog), matching: find.widgetWithText(FilledButton, 'Verify'));
      expect(inDialog('Haemoglobin: 8.8 g/dL (low)'), findsOneWidget);
      expect(t.widget<FilledButton>(yes).onPressed, isNull);
      await press(t, find.byType(CheckboxListTile));
      rig.server.routes['POST lab-request-items/i1/verify'] = (r) {
        test = item('i1', 'Haemoglobin', 'verified', results: [value('Haemoglobin', '8.8', flag: 'low')]);
        return json({'data': {}});
      };
      await press(t, yes);
      expect(sent(rig, 'POST lab-request-items/i1/verify'), {'outcome': 'approved', 'delta_reviewed': true});
      expect(find.text('Verified'), findsOneWidget);
      expect(find.text('Report'), findsOneWidget);
    });

    testWidgets('sending back needs a reason, which the next person reads with the old values', (t) async {
      var test = item('i1', 'Haemoglobin', 'resulted', results: [value('Haemoglobin', '13')]);
      final rig = await openRequest(t, () => request([test], samples: [tube('processing')]));
      rig.server.routes['POST lab-request-items/i1/verify'] = (r) {
        test = item('i1', 'Haemoglobin', 'pending', results: [value('Haemoglobin', '13')], more: {'sent_back_because': 'Clotted sample'});
        return json({'data': {}});
      };
      await press(t, find.text('Send back'));
      await t.enterText(find.descendant(of: find.byType(AlertDialog), matching: find.byType(TextField)), 'Clotted sample');
      await t.pump();
      await press(t, inDialog('Send back'));
      expect(sent(rig, 'POST lab-request-items/i1/verify'), {'outcome': 'rejected', 'comment': 'Clotted sample'});
      expect(find.text('Sent back: Clotted sample\nThe values were Haemoglobin 13 g/dL.'), findsOneWidget);
      expect(find.text('Save results'), findsOneWidget);
      expect(find.text('Cancel this test'), findsNothing, reason: 'the server refuses that once there were results');
    });

    testWidgets('a verified value is corrected with a reason', (t) async {
      final rig = await openRequest(t, () => request([item('i1', 'Haemoglobin', 'verified', results: [value('Haemoglobin', '13')])], samples: [tube('processing')], status: 'completed'));
      rig.server.routes['POST lab-results/r-Haemoglobin/correct'] = (r) => json({'data': {}}, 201);
      await press(t, find.text('Correct a value'));
      expect(inDialog('Now: 13 g/dL'), findsOneWidget);
      await t.enterText(find.widgetWithText(TextFormField, 'Correct value (g/dL)'), '11.3');
      await press(t, inDialog('Correct'));
      expect(find.text('Say why, in at least 5 characters'), findsOneWidget);
      await t.enterText(find.widgetWithText(TextFormField, 'Why it was wrong'), 'Digits were swapped');
      await press(t, inDialog('Correct'));
      expect(sent(rig, 'POST lab-results/r-Haemoglobin/correct'), {'value': '11.3', 'reason': 'Digits were swapped'});
    });

    testWidgets('the ward sees that results are being checked, and no way to change them', (t) async {
      await openRequest(t, () => request([item('i1', 'Haemoglobin', 'resulted')], samples: [tube('processing')]), may: nurse);
      expect(find.text('The laboratory is checking the results. They appear here once they are verified.'), findsOneWidget);
      for (final word in ['Verify', 'Send back', 'Correct a value', 'Save results', 'Receive', 'Reject', 'Cancel this test']) {
        expect(find.text(word), findsNothing, reason: word);
      }
    });
  });

  testWidgets('a culture is reported with what grew and what works against it', (t) async {
    var test = item('i1', 'Urine culture', 'pending', parameters: const [], more: {'kind': 'microbiology'});
    final rig = await openRequest(t, () => request([test], samples: [tube('received')]));
    await press(t, find.text('Enter the culture report'));
    await press(t, find.text('Save the report'));
    expect(find.text('Choose whether anything grew.'), findsOneWidget);
    await press(t, find.widgetWithText(ChoiceChip, 'Growth'));
    await press(t, find.text('Save the report'));
    expect(find.text('Name the organism'), findsOneWidget);
    await t.enterText(find.widgetWithText(TextFormField, 'Name of the organism'), 'Escherichia coli');
    await press(t, find.text('Add a medicine'));
    await t.enterText(find.widgetWithText(TextFormField, 'Medicine 1'), 'Nitrofurantoin');
    await press(t, find.byType(DropdownButtonFormField<String>));
    await press(t, find.text('Susceptible').last);
    rig.server.routes['POST lab-request-items/i1/microbiology'] = (r) {
      test = item('i1', 'Urine culture', 'resulted', parameters: const [], more: {'kind': 'microbiology', 'second_person_needed': true, 'microbiology': {'growth': 'growth', 'isolates': [{'organism': 'Escherichia coli', 'susceptibilities': [{'antibiotic': 'Nitrofurantoin', 'interpretation': 'S'}]}]}});
      return json({'data': {}}, 201);
    };
    await press(t, find.text('Save the report'));
    expect(sent(rig, 'POST lab-request-items/i1/microbiology'), {'growth': 'growth', 'organisms': [{'name': 'Escherichia coli', 'susceptibilities': [{'antibiotic': 'Nitrofurantoin', 'interpretation': 'S'}]}]});
    expect(find.text('Susceptible: Nitrofurantoin'), findsOneWidget);

    await press(t, find.text('Correct the report'));
    await press(t, find.text('Save the report'));
    expect(find.text('Say why, in at least 5 characters'), findsOneWidget, reason: 'a report that exists is corrected, with a reason');
  });

  testWidgets('controls: a test read in words is answered with yes or no, and a failed one says what it blocks', (t) async {
    size(t);
    final rig = await readyRig(scientist);
    rig.server.routes['GET lab-quality-controls'] = (r) => json({'data': [{'id': 'c1', 'parameter': 'Haemoglobin', 'unit': 'g/dL', 'result_type': 'numeric', 'level': 'normal', 'lot_number': 'L7', 'measured_value': '13.5000', 'acceptable_low': '12.0000', 'acceptable_high': '14.0000', 'outcome': 'pass', 'performed_by_name': 'Ada', 'performed_at': '2027-03-02T07:00:00Z'}]});
    rig.server.routes['GET lab-tests'] = (r) => json({'data': [{'name': 'Malaria film', 'parameters': [_film]}]});
    rig.server.routes['GET facilities'] = (r) => json({'data': [{'id': 'f1', 'name': 'Main'}]});
    rig.server.routes['POST lab-quality-controls'] = (r) => json({'data': {'outcome': 'fail'}}, 201);
    await t.pumpWidget(appWith(rig.session, const LabQcScreen()));
    await t.pumpAndSettle();
    expect(t.widget<RowCard>(find.byType(RowCard)).text, startsWith('13.5 g/dL, limits 12 to 14\nNormal control · lot L7 · '));
    await press(t, find.text('Record a control'));
    await press(t, find.byType(DropdownButtonFormField<LabParameter>));
    await press(t, find.text('Malaria film: Parasites').last);
    await press(t, find.text('Record'));
    expect(find.text('Say whether the control gave the expected answer.'), findsOneWidget);
    await press(t, find.widgetWithText(ChoiceChip, 'No'));
    await press(t, find.text('Record'));
    expect(sent(rig, 'POST lab-quality-controls'), {'facility_id': 'f1', 'parameter_id': 'mp', 'level': 'normal', 'measured_value': 0, 'acceptable_low': 1, 'acceptable_high': 1});
    expect(find.textContaining('Patient results for it stay blocked until a control passes.'), findsOneWidget);
  });

  testWidgets('from a patient, unfinished work opens at the bench for the laboratory and as a report for a doctor', (t) async {
    for (final (may, bench) in [(scientist, true), (['patients.view', 'lab-results.view', 'lab-results.release'], false)]) {
      final rig = await readyRig(may);
      Type page(String status) => labRequestPage(rig.session, LabRequestSummary(id: 'q1', priority: 'routine', status: status)).runtimeType;
      expect(page('collected'), bench ? LabRequestScreen : LabReportScreen);
      expect(page('completed'), LabReportScreen);
    }
  });
}

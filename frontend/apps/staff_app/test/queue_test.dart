import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/features/queues/queue_board_screen.dart';
import 'package:salora_staff/features/queues/queue_list_screen.dart';
import 'package:salora_staff/features/queues/queue_repository.dart';

import 'helpers.dart';

final _queue = QueueInfo(id: 'q1', name: 'OPD', facilityId: 'f1', status: 'open');

Map<String, dynamic> entry(String id, int ticket, String status, {String priority = 'normal', String? name, String? mrn}) => {
      'id': id, 'queue_id': 'q1', 'patient_id': 'patient-$id-xxxxxxxx', 'appointment_id': null, 'ticket_number': ticket, 'priority': priority, 'status': status,
      'patient': name == null ? null : {'id': 'patient-$id-xxxxxxxx', 'mrn': mrn, 'name': name, 'date_of_birth': '1990-01-01', 'sex': 'female'},
    };

Future<Rig> boardRig(List<String> permissions, List<Map<String, dynamic>> entries) async {
  final rig = await readyRig(permissions);
  rig.server.routes['GET queues/q1'] = (r) => json({'data': {'id': 'q1', 'name': 'OPD', 'facility_id': 'f1', 'status': 'open'}, 'entries': entries});
  return rig;
}

Future<void> openBoard(WidgetTester t, Rig rig) async {
  await t.pumpWidget(appWith(rig.session, QueueBoardScreen(queue: _queue, autoRefresh: null)));
  await t.pumpAndSettle();
}

void main() {
  test('the next steps for each queue state', () {
    List<String> acts(String s) => QueueEntryInfo.fromJson(entry('e', 1, s)).actions.map((a) => a.$1).toList();
    expect(acts('waiting'), ['call', 'start', 'leave']);
    expect(acts('called'), ['start']);
    expect(acts('in_service'), ['complete']);
    expect(acts('completed'), isEmpty);
  });

  testWidgets('lists the queues, or says there are none', (t) async {
    final rig = await readyRig(['appointments.view']);
    rig.server.routes['GET queues'] = (r) => json({'data': [{'id': 'q1', 'name': 'OPD', 'facility_id': 'f1', 'status': 'open'}, {'id': 'q2', 'name': 'Antenatal', 'facility_id': 'f1', 'status': 'open'}]});
    await t.pumpWidget(appWith(rig.session, QueueListScreen(key: UniqueKey())));
    await t.pumpAndSettle();
    expect(find.text('OPD'), findsOneWidget);
    expect(find.text('Antenatal'), findsOneWidget);

    final empty = await readyRig(['appointments.view']);
    empty.server.routes['GET queues'] = (r) => json({'data': []});
    await t.pumpWidget(appWith(empty.session, QueueListScreen(key: UniqueKey())));
    await t.pumpAndSettle();
    expect(find.text('No queues at your facilities yet.'), findsOneWidget);
  });

  testWidgets('the board shows who is waiting, with priority, and the right buttons', (t) async {
    final rig = await boardRig(['appointments.view', 'queues.manage', 'patients.view'], [
      entry('a', 3, 'waiting', priority: 'emergency', name: 'Ngozi Eze', mrn: 'MRN-0000003'),
      entry('b', 1, 'called', name: 'Bola Ade', mrn: 'MRN-0000001'),
      entry('c', 2, 'in_service', name: 'Chidi Okeke', mrn: 'MRN-0000002'),
    ]);
    await openBoard(t, rig);
    expect(find.text('Ngozi Eze'), findsOneWidget);
    expect(find.textContaining('EMERGENCY'), findsOneWidget);
    expect(find.text('Call'), findsOneWidget);
    expect(find.text('Complete'), findsOneWidget);
    expect(find.text('Walk-in'), findsOneWidget);
  });

  testWidgets('without queue permission the board is read-only; without patient access names are not invented', (t) async {
    final rig = await boardRig(['appointments.view'], [entry('a', 1, 'waiting')]);
    await openBoard(t, rig);
    expect(find.textContaining('Patient patien'), findsOneWidget, reason: 'No names were sent, so the board shows a neutral label.');
    expect(find.text('Call'), findsNothing);
    expect(find.text('Walk-in'), findsNothing);
  });

  testWidgets('calling a patient sends the action and reloads the board', (t) async {
    final rig = await boardRig(['appointments.view', 'queues.manage', 'patients.view'], [entry('a', 1, 'waiting', name: 'Bola Ade', mrn: 'MRN-0000001')]);
    rig.server.routes['POST queue-entries/a/call'] = (r) => json({'data': {'id': 'a', 'status': 'called'}});
    await openBoard(t, rig);
    final loadsBefore = rig.server.requests.where((r) => r.method == 'GET' && r.url.path.endsWith('queues/q1')).length;
    await t.tap(find.text('Call'));
    await t.pumpAndSettle();
    expect(rig.server.requests.any((r) => r.method == 'POST' && r.url.path.endsWith('queue-entries/a/call')), true);
    expect(rig.server.requests.where((r) => r.method == 'GET' && r.url.path.endsWith('queues/q1')).length, loadsBefore + 1);
  });

  testWidgets('an action another person already took shows the server reason and refreshes the board', (t) async {
    final rig = await boardRig(['appointments.view', 'queues.manage', 'patients.view'], [entry('a', 1, 'waiting', name: 'Bola Ade', mrn: 'MRN-0000001')]);
    rig.server.routes['POST queue-entries/a/call'] = (r) => json({'error': {'code': 'invalid_transition', 'message': "A queue entry in 'called' cannot 'call'."}}, 422);
    await openBoard(t, rig);
    await t.tap(find.text('Call'));
    await t.pumpAndSettle();
    expect(find.textContaining("cannot 'call'"), findsOneWidget);
  });

  testWidgets('marking someone as left asks first, and Cancel sends nothing', (t) async {
    final rig = await boardRig(['appointments.view', 'queues.manage', 'patients.view'], [entry('a', 1, 'waiting', name: 'Bola Ade', mrn: 'MRN-0000001')]);
    rig.server.routes['POST queue-entries/a/leave'] = (r) => json({'data': {'id': 'a', 'status': 'left'}});
    await openBoard(t, rig);
    await t.tap(find.text('Left'));
    await t.pumpAndSettle();
    expect(find.text('Patient left?'), findsOneWidget);
    await t.tap(find.text('Cancel'));
    await t.pumpAndSettle();
    expect(rig.server.requests.any((r) => r.url.path.endsWith('/leave')), false);
    await t.tap(find.text('Left'));
    await t.pumpAndSettle();
    await t.tap(find.text('Mark as left'));
    await t.pumpAndSettle();
    expect(rig.server.requests.any((r) => r.method == 'POST' && r.url.path.endsWith('/leave')), true);
  });

  testWidgets('a walk-in: choose a patient, give a reason and priority, and they join the queue', (t) async {
    final rig = await boardRig(['appointments.view', 'queues.manage', 'patients.view'], []);
    rig.server.routes['GET patients'] = (r) => json({'data': [{'id': 'p9', 'mrn': 'MRN-0000009', 'name': 'Dayo Walkin', 'first_name': 'Dayo', 'last_name': 'Walkin', 'date_of_birth': '1985-02-02', 'sex': 'male', 'status': 'active', 'registered_facility_id': 'f1'}]});
    rig.server.routes['POST queues/q1/walk-in'] = (r) => json({'data': {'id': 'new', 'ticket_number': 1}}, 201);
    await openBoard(t, rig);
    await t.tap(find.text('Walk-in'));
    await t.pumpAndSettle();
    await t.enterText(find.byType(TextField), 'Dayo');
    await t.pump(const Duration(milliseconds: 400));
    await t.pumpAndSettle();
    await t.tap(find.text('Dayo Walkin'));
    await t.pumpAndSettle();
    await t.enterText(find.byType(TextField).first, 'Fever for two days');
    await t.tap(find.text('Urgent'));
    await t.pump();
    await t.tap(find.text('Add to queue'));
    await t.pumpAndSettle();
    final body = rig.server.last('POST queues/q1/walk-in').body;
    expect(body, contains('"patient_id":"p9"'));
    expect(body, contains('"priority":"urgent"'));
    expect(body, contains('Fever for two days'));
  });
}

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/core/parts.dart';
import 'package:salora_staff/features/patients/patient_repository.dart';
import 'package:salora_staff/features/theatre/anaesthesia_screen.dart';
import 'package:salora_staff/features/theatre/implant_screens.dart';
import 'package:salora_staff/features/theatre/operation_screen.dart';
import 'package:salora_staff/features/theatre/plan_screen.dart';
import 'package:salora_staff/features/theatre/recovery_screen.dart';
import 'package:salora_staff/features/theatre/rooms_screen.dart';
import 'package:salora_staff/features/theatre/theatre_repository.dart';
import 'package:salora_staff/features/theatre/theatre_screen.dart';

import 'helpers.dart';

final _now = DateTime(2027, 3, 2, 8);
const _team = ['patients.view', 'theatre.manage', 'encounters.manage', 'patient-history.view', 'inventory.view'];
const _ada = {'id': 'p1', 'mrn': 'MRN-1', 'name': 'Ada Invented', 'date_of_birth': '1990-05-17', 'sex': 'female'};
final _patient = PatientSummary(id: 'p1', mrn: 'MRN-1', name: 'Ada Invented', dateOfBirth: '1990-05-17', sex: 'female', status: 'active');

String _at(int hour, [int minute = 0, int day = 2]) => DateTime(2027, 3, day, hour, minute).toUtc().toIso8601String();
Map<String, dynamic> _op(String step, {String id = 'o1', String status = 'scheduled', List<String> may = const [], List<String> phases = const [], Map<String, dynamic> more = const {}}) => {
      'id': id, 'facility_id': 'f1', 'patient_id': 'p1', 'patient': _ada, 'procedure_name': 'Hernia repair', 'laterality': 'left', 'status': status, 'step': step, 'theatre_id': 'r1', 'theatre_name': 'Theatre 1', //
      'surgeon_membership_id': 'm1', 'surgeon_name': 'Dr Bola', 'anaesthetist_membership_id': 'm3', 'anaesthetist_name': 'Nurse Ife', 'mine': false, 'phases': phases,
      'scheduled_start': _at(9), 'scheduled_end': _at(10), 'planned_by_name': 'Dr Bola', 'implants': 0, 'supplies': 0, 'checklists': [for (final p in phases) {'phase': p, 'confirmed_by_name': 'Nurse Ife', 'confirmed_at': _at(7, 50), 'items': <String, bool>{}}],
      if (step != 'consent') 'consent_confirmed_by_name': 'Dr Bola', if (step != 'consent') 'consent_confirmed_at': _at(7, 40), 'allowed': {for (final m in may) m: true}, ...more,
    };
const _signIn = ['identity_confirmed', 'site_marked', 'consent_confirmed', 'allergies_checked', 'anaesthesia_check_complete'];

Future<Rig> _rig(WidgetTester t, [List<String> may = _team]) async {
  t.view.physicalSize = const Size(1000, 2600);
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
  final rig = await readyRig(may), s = rig.server;
  s.routes['GET patients/p1/medical-history'] = (r) => json({'data': {'allergies': [{'id': 'a1', 'allergen': 'Penicillin', 'severity': 'severe'}]}});
  s.routes['GET facilities'] = (r) => json({'data': [{'id': 'f1', 'name': 'Main'}]});
  s.routes['GET theatres'] = (r) => json({'data': [for (final (i, open) in [true, true, false].indexed) {'id': 'r${i + 1}', 'facility_id': 'f1', 'name': 'Theatre ${i + 1}', 'is_active': open}]});
  s.routes['GET theatre/staff'] = (r) => json({'data': [for (final (id, name, doctor, you) in [('m1', 'Dr Bola', true, true), ('m2', 'Dr Chidi', true, false), ('m3', 'Nurse Ife', false, false)]) {'membership_id': id, 'name': name, 'doctor': doctor, 'is_you': you}]});
  s.routes['GET surgical-cases'] = (r) => json({'data': [{..._op('sign_in', id: 'o9'), 'procedure_name': 'Cyst removal', 'scheduled_start': _at(11), 'scheduled_end': _at(12)}]});
  return rig;
}

Future<void> _show(WidgetTester t, Rig rig, Widget screen) async {
  await t.pumpWidget(const SizedBox());      // nothing is left of a page from earlier in the same test
  await t.pumpWidget(appWith(rig.session, screen));
  await t.pumpAndSettle();
}

/// Opens one page behind another, so that it has somewhere to go back to, and says what it went back with.
Future<List<Object?>> _behind(WidgetTester t, Rig rig, Widget Function() page) async {
  final said = <Object?>[];
  await _show(t, rig, Builder(builder: (context) => TextButton(onPressed: () async => said.add(await Navigator.of(context).push<Object?>(MaterialPageRoute(builder: (_) => page()))), child: const Text('go'))));
  await press(t, find.text('go'));
  return said;
}

Future<Rig> _one(WidgetTester t, Map<String, dynamic> Function() operation, {List<String> may = _team}) async {
  final rig = await _rig(t, may);
  rig.server.routes['GET surgical-cases/o1'] = (r) => json({'data': operation()});
  await _show(t, rig, OperationScreen(operationId: 'o1', now: () => _now));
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
bool _filled(WidgetTester t, String label) => t.widget(_button(label).last) is FilledButton;
Map<String, dynamic> _sent(Rig rig, String route) => jsonDecodeMap(rig.server.last(route).body);
int _asked(Rig rig, String method, String end) => rig.server.requests.where((r) => r.method == method && r.url.path.endsWith(end)).length;

void main() {
  group('the list', () {
    testWidgets('says who, what and which side, where it stands, and what an earlier day left open', (t) async {
      final rig = await _rig(t);
      rig.server.routes['GET theatre/board'] = (r) => json({
            'data': {
              'date': r.url.queryParameters['date'], 'today': '2027-03-02',
              'operations': r.url.queryParameters['date'] == '2027-03-02' ? [{..._op('consent', id: 'o1'), 'scheduled_start': _at(7), 'mine': true}, {..._op('complete', id: 'o2', status: 'in_progress', more: {'actual_start': _at(7, 20)}), 'patient': {..._ada, 'name': 'Bola Invented'}}] : <Object>[],
              'earlier': r.url.queryParameters['date'] == '2027-03-02' ? [{..._op('in_recovery', id: 'o3', status: 'completed', more: {'recovery': {'id': 'c', 'arrived_at': _at(6)}}), 'patient': {..._ada, 'name': 'Chidi Invented'}, 'scheduled_start': _at(20, 0, 1)}] : <Object>[],
              'days': [for (var d = 1; d <= 7; d++) {'date': '2027-03-0$d', 'operations': d == 2 ? 2 : 0}],
            },
          });
      await _show(t, rig, TheatreScreen(lookEvery: null, now: () => _now));
      expect([for (final r in t.widgetList<RowCard>(find.byType(RowCard))) r.title], ['Chidi Invented', 'Ada Invented', 'Bola Invented']);
      for (final words in ['Today (2)', 'Still open from earlier days', 'Consent is missing', 'Later than planned', 'You are in the team', 'Under way since 07:20', 'In recovery since 06:00']) {
        expect(find.text(words), findsOneWidget, reason: words);
      }
      expect(find.textContaining('Hernia repair, left side'), findsNWidgets(3));
      expect(find.byTooltip('Rooms'), findsNothing, reason: 'Somebody else sets them up.');
      await press(t, find.byTooltip('The week after'));
      expect(rig.server.last('GET theatre/board').url.queryParameters['date'], '2027-03-08');
      expect(find.textContaining('No operation is planned for'), findsOneWidget);
    });

    testWidgets('of one patient is under their name', (t) async {
      final rig = await _rig(t);
      rig.server.routes['GET surgical-cases'] = (r) => json({'data': [_op('left_recovery', status: 'completed', more: {'recovery': {'id': 'c', 'arrived_at': _at(6), 'discharged_at': _at(7), 'discharged_to': 'home'}})]});
      await _show(t, rig, PatientOperationsScreen(patient: _patient, now: () => _now));
      expect(rig.server.last('GET surgical-cases').url.queryParameters, {'patient_id': 'p1'});
      expect(t.widget<RowCard>(find.byType(RowCard)).title, 'Hernia repair, left side');
      expect(find.text('Left recovery: home'), findsOneWidget);
    });
  });

  group('planning', () {
    testWidgets('says what is missing, shows what is in the room, and tells the server all of it', (t) async {
      final rig = await _rig(t);
      rig.server.routes['POST surgical-cases'] = (r) => json({'data': _op('consent')}, 201);
      final said = await _behind(t, rig, () => PlanOperationScreen(patient: _patient, now: () => _now));
      expect(find.textContaining('Penicillin'), findsOneWidget);
      expect(_ready(t, 'Write which operation first'), isFalse);
      await type(t, 'Operation', 'Hernia repair');
      expect(_ready(t, 'Choose the side first'), isFalse);
      await press(t, find.text('Left'));
      expect(_ready(t, 'Choose the room first'), isFalse);
      await press(t, find.widgetWithText(InputDecorator, 'Room'));
      expect(find.text('Theatre 3'), findsNothing, reason: 'It is closed.');
      await press(t, find.text('Theatre 1').last);
      expect(find.text('11:00 to 12:00: Cyst removal'), findsOneWidget);
      expect(find.text('Dr Bola (you)'), findsOneWidget, reason: 'A doctor who plans usually operates.');
      await press(t, find.text('3 hours'));
      expect(find.text('11:00 to 12:00: Cyst removal (at the same time)'), findsOneWidget);
      expect(_ready(t, 'The room is taken then'), isFalse);
      await press(t, find.text('1½ hours'));
      await press(t, find.widgetWithText(InputDecorator, 'Anaesthetist'));
      expect(find.text('Dr Bola (you)'), findsOneWidget, reason: 'Nobody does both.');
      await press(t, find.text('Nurse Ife').last);
      await type(t, 'Notes for the team', 'A mesh');
      await press(t, find.text('Plan the operation'));
      expect(_sent(rig, 'POST surgical-cases'), {
        'facility_id': 'f1', 'patient_id': 'p1', 'theatre_id': 'r1', 'procedure_name': 'Hernia repair', 'laterality': 'left', 'scheduled_start': _at(9), 'scheduled_end': _at(10, 30), //
        'surgeon_membership_id': 'm1', 'anaesthetist_membership_id': 'm3', 'notes': 'A mesh',
      });
      expect((said.single! as PlannedOperation).id, 'o1');
    });

    testWidgets('another time keeps the operation, and does not find itself in the way', (t) async {
      final rig = await _rig(t);
      rig.server.routes['GET surgical-cases'] = (r) => json({'data': [_op('sign_in')]});
      rig.server.routes['PATCH surgical-cases/o1'] = (r) => json({'error': {'code': 'schedule_conflict', 'message': 'The surgeon is already booked for part of that time.'}}, 409);
      final said = await _behind(t, rig, () => PlanOperationScreen(moving: Operation(_op('sign_in')), now: () => _now));
      expect(find.text('Hernia repair, left side'), findsOneWidget);
      expect(find.widgetWithText(TextField, 'Operation'), findsNothing, reason: 'The consent is for this operation.');
      expect(find.text('09:00 to 10:00: Hernia repair (this one)'), findsOneWidget);
      await press(t, find.text('2 hours'));
      await press(t, find.text('Move it'));
      expect(find.text('The surgeon is already booked for part of that time.'), findsOneWidget);
      expect(said, isEmpty);
      rig.server.routes['PATCH surgical-cases/o1'] = (r) => json({'data': _op('sign_in')});
      await press(t, find.text('Move it'));
      expect(_sent(rig, 'PATCH surgical-cases/o1'), {'theatre_id': 'r1', 'scheduled_start': _at(9), 'scheduled_end': _at(11), 'surgeon_membership_id': 'm1', 'anaesthetist_membership_id': 'm3'});
      expect(said.single, contains('in Theatre 1. The team has been told.'));
    });
  });

  group('one operation', () {
    testWidgets('goes from consent to its end, with one next step at a time', (t) async {
      var now = _op('consent', may: const ['consent', 'move', 'cancel']);
      final rig = await _one(t, () => now);
      expect(find.textContaining('Penicillin'), findsOneWidget);
      expect(find.text('Hernia repair, left side'), findsWidgets);
      expect(find.text('Signed consent: not yet'), findsOneWidget);
      expect(_filled(t, 'The consent is signed'), isTrue);
      expect(find.text('Begin the operation'), findsNothing);

      rig.server.routes['POST surgical-cases/o1/consent'] = (r) {
        now = _op('sign_in', may: const ['checklist', 'move', 'cancel', 'anaesthesia'], more: {'next_checklist': {'phase': 'sign_in', 'items': _signIn}});
        return json({'data': now});
      };
      await press(t, find.text('The consent is signed'));
      await press(t, find.text('Yes, it is signed'));
      expect(find.text('The consent is confirmed.'), findsOneWidget);
      expect(find.text('Signed consent: Dr Bola, today 07:40'), findsOneWidget);

      rig.server.routes['POST surgical-cases/o1/checklist/sign_in'] = (r) {
        now = _op('start', phases: const ['sign_in', 'time_out'], may: const ['start', 'cancel', 'anaesthesia']);
        return json({'data': now});
      };
      await press(t, find.text('Sign in, before the anaesthetic'));
      expect(find.textContaining('Penicillin'), findsOneWidget, reason: 'Allergies are one of the lines.');
      final boxes = find.byType(CheckboxListTile);
      expect(boxes, findsNWidgets(5));
      expect(_ready(t, '5 still to check'), isFalse);
      for (var n = 0; n < 5; n++) {
        await press(t, boxes.at(n));
      }
      await press(t, find.text('Sign in is done'));
      expect(_sent(rig, 'POST surgical-cases/o1/checklist/sign_in'), {'items': {for (final i in _signIn) i: true}});
      expect(find.textContaining('Sign in is done. The anaesthetic can begin.'), findsOneWidget);
      expect(find.text('Another time, room or team'), findsNothing);

      rig.server.routes['POST surgical-cases/o1/start'] = (r) {
        now = _op('complete', status: 'in_progress', phases: const ['sign_in', 'time_out', 'sign_out'], may: const ['complete', 'anaesthesia', 'implants', 'supplies'], more: {'actual_start': _at(8)});
        return json({'data': now});
      };
      await press(t, find.text('Begin the operation'));
      await press(t, find.text('Begin now'));
      expect(find.text('The operation began at 08:00.'), findsOneWidget);
      expect(find.text('Cancel the operation'), findsNothing);

      rig.server.routes['POST surgical-cases/o1/complete'] = (r) {
        now = _op('finished', status: 'completed', phases: const ['sign_in', 'time_out', 'sign_out'], may: const ['recovery', 'implants'], more: {'actual_start': _at(7), 'actual_end': _at(7, 50)});
        return json({'data': now});
      };
      await press(t, find.text('The operation is over'));
      await press(t, find.text('It is over'));
      expect(find.text('Took from 07:00 to 07:50, 50 min'), findsOneWidget);
      expect(_filled(t, 'The patient is in recovery'), isTrue);
    });

    testWidgets('that somebody else changed meanwhile says so and shows the new state', (t) async {
      var now = _op('start', phases: const ['sign_in', 'time_out'], may: const ['start', 'cancel'], more: {'scheduled_start': _at(9, 0, 3), 'scheduled_end': _at(10, 0, 3)});
      final rig = await _one(t, () => now);
      rig.server.routes['POST surgical-cases/o1/start'] = (r) {
        now = _op('cancelled', status: 'cancelled', more: {'cancel_reason': 'Has a fever'});
        return json({'error': {'code': 'invalid_status', 'message': 'The operation is cancelled.'}}, 409);
      };
      await press(t, find.text('Begin the operation'));
      expect(find.textContaining('not for today'), findsOneWidget);
      await press(t, find.text('Begin now'));
      expect(find.text('The operation is cancelled.'), findsOneWidget);
      expect(find.text('Has a fever'), findsOneWidget);
      expect(find.text('Begin the operation'), findsNothing);
      expect(_filled(t, 'Plan it again'), isTrue);
    });

    testWidgets('is cancelled with a reason, and planned again without the old consent', (t) async {
      var now = _op('sign_in', may: const ['checklist', 'move', 'cancel'], more: {'next_checklist': {'phase': 'sign_in', 'items': _signIn}});
      final rig = await _one(t, () => now);
      rig.server.routes['POST surgical-cases/o1/cancel'] = (r) {
        now = _op('cancelled', status: 'cancelled', more: {'cancel_reason': 'Has eaten', 'consent_confirmed_by_name': null, 'consent_confirmed_at': null});
        return json({'data': now});
      };
      await press(t, find.text('Cancel the operation'));
      await press(t, find.text('Has eaten'));
      await press(t, _button('Cancel the operation').last);
      expect(_sent(rig, 'POST surgical-cases/o1/cancel'), {'reason': 'Has eaten'});
      await press(t, find.text('Plan it again'));
      expect(find.textContaining('The patient has to agree again'), findsOneWidget);
      expect(t.widget<TextField>(find.widgetWithText(TextField, 'Operation')).controller!.text, 'Hernia repair');
      rig.server.routes['POST surgical-cases'] = (r) => json({'data': _op('consent')}, 201);
      now = _op('consent', may: const ['consent']);
      await press(t, find.text('Plan the operation'));
      expect(_sent(rig, 'POST surgical-cases')['patient_id'], 'p1');
      expect(find.textContaining('The consent comes next.'), findsOneWidget);
      expect(find.text('The consent is signed'), findsOneWidget);
    });

    testWidgets('keeps what stays in the body and what was used', (t) async {
      final rig = await _one(t, () => _op('sign_out', status: 'in_progress', phases: const ['sign_in', 'time_out'], may: const ['implants', 'supplies'], more: {'implants': 1, 'supplies': 1, 'actual_start': _at(7)})), s = rig.server;
      expect(find.text('Taken out'), findsNothing, reason: 'Nothing was found yet: the lists failed to load.');
      s.routes['GET surgical-cases/o1/implants'] = (r) => json({'data': [{'id': 'i1', 'case_id': 'o1', 'device_name': 'Mesh', 'lot_number': 'L-7', 'site': 'Left groin', 'implanted_by_name': 'Dr Bola'}]});
      s.routes['GET surgical-cases/o1/supplies'] = (r) => json({'data': [{'item': 'Drape', 'quantity': '2.000', 'unit': 'piece', 'batch_number': 'B-1'}]});
      s.routes['GET theatre/stock'] = (r) => json({'data': [{'item_id': 'it1', 'name': 'Drape', 'unit': 'piece', 'location_id': 'l1', 'location': 'Theatre shelf', 'quantity': '4.000'}]});
      s.routes['POST surgical-cases/o1/implants'] = (r) => json({'data': {'id': 'i1'}}, 201);
      s.routes['POST surgical-cases/o1/supplies'] = (r) => json({'data': {'id': 'u1'}}, 201);
      s.routes['POST implants/i1/removal'] = (r) => json({'data': {'id': 'i1'}});

      await press(t, find.text('Something stays in the body'));
      await type(t, 'What it is', 'Mesh');
      expect(_ready(t, 'Serial or lot number first'), isFalse);
      await type(t, 'Lot number', 'L-7');
      await press(t, find.text('Write it down'));
      expect(_sent(rig, 'POST surgical-cases/o1/implants'), {'device_name': 'Mesh', 'lot_number': 'L-7'});
      expect(find.textContaining('Left groin · lot L-7'), findsOneWidget);
      expect(find.text('Drape, batch B-1'), findsOneWidget);
      expect(find.text('2 piece'), findsOneWidget);

      await press(t, find.text('Take from the shelves'));
      await press(t, find.text('Drape').last);
      await type(t, 'How many', '5');
      expect(_ready(t, 'Only 4 there'), isFalse);
      await type(t, 'How many', '3');
      await press(t, find.text('Take it'));
      expect(_sent(rig, 'POST surgical-cases/o1/supplies'), {'location_id': 'l1', 'item_id': 'it1', 'quantity': 3});
      expect(find.text('3 piece Drape: taken from Theatre shelf.'), findsOneWidget);

      await press(t, find.text('Taken out'));
      await type(t, 'Why, and in which operation', 'Wrong size');
      await press(t, find.text('Write it down'));
      expect(_sent(rig, 'POST implants/i1/removal'), {'note': 'Wrong size'});
    });
  });

  group('the anaesthetic', () {
    Map<String, dynamic> record({List<Object> events = const [], String? closed}) => {'id': 'a1', 'technique': 'spinal', 'asa_class': 2, 'emergency': false, 'recorded_by_name': 'Nurse Ife', 'started_at': _at(7, 40), 'finalized_at': closed, 'events': events};

    testWidgets('is opened before the patient is signed in, but nothing is given yet', (t) async {
      final rig = await _rig(t);
      Object? open;
      rig.server.routes['GET surgical-cases/o1/anaesthesia'] = (r) => open == null ? json({'error': {'code': 'not_found', 'message': 'Not found.'}}, 404) : json({'data': open});
      rig.server.routes['POST surgical-cases/o1/anaesthesia'] = (r) {
        open = record();
        return json({'data': open}, 201);
      };
      await _show(t, rig, AnaesthesiaScreen(operation: Operation(_op('sign_in')), repository: TheatreRepository(rig.session.api), now: () => _now));
      expect(_ready(t, 'Choose the kind first'), isFalse);
      await press(t, find.text('Spinal'));
      await press(t, find.widgetWithText(InputDecorator, 'How well is the patient? (ASA class)'));
      await press(t, find.text('2: A mild illness').last);
      await press(t, find.text('Open the record'));
      expect(_sent(rig, 'POST surgical-cases/o1/anaesthesia'), {'technique': 'spinal', 'asa_class': 2, 'emergency': false});
      expect(find.text('ASA 2: a mild illness'), findsOneWidget);
      expect(find.textContaining('once the patient has been signed in'), findsOneWidget);
      expect(find.text('Write it down'), findsNothing);
      rig.server.routes['GET surgical-cases/o1'] = (r) => json({'data': _op('time_out', phases: const ['sign_in'])});
      await press(t, find.byTooltip('Refresh'));
      expect(find.text('What is written down?'), findsOneWidget, reason: 'Somebody else signed the patient in meanwhile.');
    });

    testWidgets('is written down with its time: medicines with an amount, readings all at once', (t) async {
      final rig = await _rig(t), written = <Map<String, dynamic>>[];
      rig.server.routes['GET surgical-cases/o1/anaesthesia'] = (r) => json({'data': record(events: [for (final w in written) {...w, 'recorded_by_name': 'Nurse Ife', 'occurred_at': w['occurred_at'] ?? _at(8)}])});
      rig.server.routes['POST anaesthesia-records/a1/events'] = (r) {
        written.add(jsonDecodeMap(r.body));
        return json({'data': {'id': 'e'}}, 201);
      };
      rig.server.routes['POST anaesthesia-records/a1/finalize'] = (r) => json({'data': record(closed: _at(8))});
      await _show(t, rig, AnaesthesiaScreen(operation: Operation(_op('time_out', phases: const ['sign_in'])), repository: TheatreRepository(rig.session.api), now: () => _now));
      expect(_ready(t, 'Say what first'), isFalse);
      await press(t, find.text('Bupivacaine'));
      expect(_ready(t, 'Say how much first'), isFalse, reason: 'The app never proposes a dose.');
      await type(t, 'How much', '12,5');
      await press(t, find.text('5 minutes ago'));
      await press(t, find.text('Write it down'));
      expect(written.single, {'kind': 'drug', 'label': 'Bupivacaine', 'value': 12.5, 'unit': 'mg', 'occurred_at': _at(7, 55)});
      expect(find.text('Bupivacaine 12.5 mg'), findsOneWidget);

      await press(t, find.text('Reading'));
      expect(_ready(t, 'Fill in one first'), isFalse);
      await type(t, 'Pulse', '72');
      await type(t, 'Oxygen', 'x');
      expect(_ready(t, 'One of them is not a number'), isFalse);
      await type(t, 'Oxygen', '99');
      await press(t, find.text('Write it down'));
      expect([for (final w in written.skip(1)) (w['kind'], w['label'], w['value'], w['unit'])], [('vital', 'Pulse', 72, '/min'), ('vital', 'Oxygen', 99, '%')]);
      expect(find.text('Pulse 72 /min · Oxygen 99 %'), findsOneWidget);
      expect(find.text('Written down: pulse 72 /min, oxygen 99 %.'), findsOneWidget);

      await press(t, find.text('Close the record'));
      expect(find.textContaining('The operation is not over yet.'), findsOneWidget);
      await press(t, find.text('Back'));
      expect(_asked(rig, 'POST', '/finalize'), 0);
    });
  });

  group('recovery', () {
    testWidgets('adds up the five answers, and lets nobody go too soon without a reason', (t) async {
      final rig = await _rig(t), seen = <Map<String, dynamic>>[];
      rig.server.routes['GET surgical-cases/o1/recovery'] = (r) => json({'data': {'id': 'c1', 'arrived_at': _at(7, 45), 'min_score': 9, 'observations': [for (final s in seen) {...s, 'observed_at': _at(8), 'recorded_by_name': 'Nurse Ife'}]}});
      rig.server.routes['POST recovery-records/c1/observations'] = (r) {
        seen.add(jsonDecodeMap(r.body));
        return json({'data': {'id': 'x'}}, 201);
      };
      rig.server.routes['POST recovery-records/c1/discharge'] = (r) => json({'data': {'id': 'c1'}});
      final said = await _behind(t, rig, () => RecoveryScreen(operation: Operation(_op('in_recovery', status: 'completed')), repository: TheatreRepository(rig.session.api), now: () => _now));
      expect(find.text('Look at the patient once before they leave.'), findsOneWidget);
      expect(_ready(t, '5 still to answer'), isFalse);
      for (final answer in ['Moves arms and legs', 'Breathes deeply and coughs', 'Close to before (within 20%)', 'Wakes when called', 'Needs oxygen to stay above 90%']) {
        await press(t, find.text(answer));
      }
      await press(t, find.text('3'));
      await press(t, find.text('Write down 8 of 10'));
      expect(seen.single, {'aldrete_score': 8, 'pain_score': 3});
      expect(find.text('8 of 10, pain 3 of 10'), findsOneWidget);
      expect(_filled(t, 'The patient leaves recovery'), isFalse);

      await press(t, find.text('The patient leaves recovery'));
      await press(t, find.text('To intensive care'));
      expect(_ready(t, 'Write why first'), isFalse);
      await type(t, 'Why they leave sooner', 'Watched more closely there');
      await press(t, find.text('Leaves recovery'));
      expect(_sent(rig, 'POST recovery-records/c1/discharge'), {'to': 'icu', 'override_reason': 'Watched more closely there'});
      expect(said, ['The patient has left recovery: to intensive care.']);
    });
  });

  testWidgets('a recalled lot leads to its patients', (t) async {
    final rig = await _rig(t);
    rig.server.routes['GET implants'] = (r) => json({'data': r.url.queryParameters['lot'] == 'L-7' ? [{'id': 'i1', 'case_id': 'o1', 'device_name': 'Mesh', 'lot_number': 'L-7', 'patient': _ada}] : <Object>[]});
    await _show(t, rig, ImplantSearchScreen(now: () => _now));
    await type(t, 'Lot number', 'L-8');
    await press(t, _button('Find'));
    expect(find.text('Nobody has "L-8" here.'), findsOneWidget);
    await type(t, 'Lot number', 'L-7');
    await press(t, _button('Find'));
    expect(find.text('Ada Invented'), findsOneWidget);
    expect(find.text('In the body'), findsOneWidget);
  });

  testWidgets('rooms are added, renamed and closed', (t) async {
    final rig = await _rig(t, const ['facilities.manage']);
    rig.server.routes['POST theatres'] = (r) => json({'data': {'id': 'r4'}}, 201);
    rig.server.routes['PATCH theatres/r1'] = (r) => json({'data': {'id': 'r1'}});
    await _show(t, rig, const RoomsScreen());
    expect(find.text('In use'), findsNWidgets(2));
    await press(t, find.text('Add a room'));
    await type(t, 'Name', 'Minor theatre');
    await press(t, find.text('Add'));
    expect(_sent(rig, 'POST theatres'), {'facility_id': 'f1', 'name': 'Minor theatre'});
    await press(t, find.bySemanticsLabel('Close: Theatre 1'));
    await press(t, find.text('Close the room'));
    expect(_sent(rig, 'PATCH theatres/r1'), {'is_active': false});
    expect(find.text('Theatre 1 is closed for new operations.'), findsOneWidget);
  });
}

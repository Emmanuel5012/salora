import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/features/appointments/appointment_list_screen.dart';
import 'package:salora_staff/features/appointments/appointment_repository.dart';
import 'package:salora_staff/features/appointments/book_appointment_screen.dart';
import 'package:salora_staff/features/home/home_screen.dart';
import 'package:salora_staff/features/patients/patient_repository.dart';

import 'helpers.dart';

final _now = DateTime(2027, 3, 2, 8, 0);

Map<String, dynamic> appt(String id, String status, {String name = 'Ada Okafor', int hour = 9, int minute = 30, String? reason, String facility = 'f1', DateTime? day}) {
  final d = day ?? _now;
  return {
    'id': id, 'patient_id': 'p-$id', 'facility_id': facility, 'type': 'scheduled', 'status': status, 'reason': reason,
    'starts_at': DateTime(d.year, d.month, d.day, hour, minute).toUtc().toIso8601String(), 'ends_at': DateTime(d.year, d.month, d.day, hour, minute + 30).toUtc().toIso8601String(),
    'patient': {'id': 'p-$id', 'mrn': 'MRN-$id', 'name': name, 'date_of_birth': '1990-01-01', 'sex': 'female'},
  };
}

Future<Rig> rigWith(List<String> permissions, Map<String, List<Map<String, dynamic>>> byDay) async {
  final rig = await readyRig(permissions);
  rig.server.routes['GET appointments'] = (r) {
    final from = r.url.queryParameters['from']!;
    // Which day was asked for: the key is the local date of the "from" time.
    final key = byDay.keys.firstWhere((k) => serverTime(DateTime.parse(k)) == from, orElse: () => '');
    return json({'data': byDay[key] ?? [], 'next_cursor': null});
  };
  return rig;
}

Future<void> open(WidgetTester t, Rig rig) async {
  t.view.physicalSize = const Size(800, 2200);
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
  await t.pumpWidget(appWith(rig.session, AppointmentListScreen(key: UniqueKey(), repository: AppointmentRepository(rig.api, now: () => _now), now: () => _now)));
  await t.pumpAndSettle();
}

const _all = ['appointments.view', 'appointments.manage', 'queues.manage', 'patients.view'];

void main() {
  group('reading what the server sends', () {
    test('an appointment keeps who is coming, and copes with no patient card', () {
      final a = AppointmentInfo.fromJson(appt('a1', 'confirmed', reason: 'Review'));
      expect(a.patientName, 'Ada Okafor');
      expect(a.mrn, 'MRN-a1');
      expect(a.reason, 'Review');
      final bare = AppointmentInfo.fromJson({...appt('a2', 'confirmed'), 'patient': null});
      expect(bare.patientName, isNull);
    });

    test('what can be done next, by status and by permission', () {
      List<String> acts(String status, {bool manage = true, bool checkIn = true}) => AppointmentInfo.fromJson(appt('a', status)).actions(mayManage: manage, mayCheckIn: checkIn).map((a) => a.$1).toList();
      expect(acts('requested'), ['confirm', 'cancel']);
      expect(acts('confirmed'), ['check_in', 'cancel', 'no_show']);
      expect(acts('confirmed', manage: false), ['check_in']);
      expect(acts('confirmed', checkIn: false), ['cancel', 'no_show']);
      for (final done in ['checked_in', 'in_progress', 'completed', 'cancelled', 'no_show']) {
        expect(acts(done), isEmpty, reason: done);
      }
    });

    test('times for the server are UTC with a space, which is how it stores and compares them', () {
      expect(serverTime(DateTime.utc(2027, 3, 2, 8, 5, 9)), '2027-03-02 08:05:09');
      expect(serverTime(DateTime.utc(2027, 3, 2, 8)).contains('T'), false);
    });
  });

  group('the day list', () {
    testWidgets('shows who is coming, when and in what state, for the phone\'s day', (t) async {
      final rig = await rigWith(_all, {'2027-03-02': [appt('a1', 'confirmed', name: 'Ada Okafor', reason: 'Review'), appt('a2', 'checked_in', name: 'Bola Adeyemi', hour: 10)]});
      await open(t, rig);
      expect(find.text('Today · 2027-03-02'), findsOneWidget);
      expect(find.text('Ada Okafor'), findsOneWidget);
      expect(find.text('09:30'), findsOneWidget);
      for (final words in ['Booked', 'MRN-a1 · Review', 'Arrived', 'MRN-a2']) {
        expect(find.text(words), findsOneWidget, reason: words);
      }
      final asked = rig.server.last('GET appointments').url.queryParameters;
      expect(asked['from'], serverTime(DateTime(2027, 3, 2)));
      expect(asked['to'], serverTime(DateTime(2027, 3, 2, 23, 59, 59)));
    });

    testWidgets('says so when the day is empty, and moves between days', (t) async {
      final rig = await rigWith(_all, {'2027-03-02': [], '2027-03-03': [appt('a9', 'confirmed', name: 'Tomorrow Person', day: DateTime(2027, 3, 3))]});
      await open(t, rig);
      expect(find.text('No appointments on this day.'), findsOneWidget);
      await t.tap(find.byTooltip('Next day'));
      await t.pumpAndSettle();
      expect(find.text('Tomorrow · 2027-03-03'), findsOneWidget);
      expect(find.text('Tomorrow Person'), findsOneWidget);
      await t.tap(find.byTooltip('Previous day'));
      await t.pumpAndSettle();
      expect(find.text('Today · 2027-03-02'), findsOneWidget);
    });

    testWidgets('a failed load shows the problem', (t) async {
      final rig = await readyRig(_all);                      // no route: the fake answers 404
      await open(t, rig);
      expect(find.textContaining('No route in test'), findsOneWidget);
    });

    testWidgets('who sees what: Book and Cancel need appointments.manage, Check in needs queues.manage', (t) async {
      final viewer = await rigWith(['appointments.view'], {'2027-03-02': [appt('a1', 'confirmed')]});
      await open(t, viewer);
      expect(find.text('Book'), findsNothing);
      expect(find.text('Check in'), findsNothing);
      expect(find.byTooltip('More'), findsNothing);

      final desk = await rigWith(_all, {'2027-03-02': [appt('a1', 'confirmed')]});
      await open(t, desk);
      expect(find.text('Book'), findsOneWidget);
      expect(find.text('Check in'), findsOneWidget);
      expect(find.byTooltip('More'), findsOneWidget);
    });
  });

  group('acting on an appointment', () {
    testWidgets('checking in offers only open queues at the appointment\'s facility and posts the choice', (t) async {
      final rig = await rigWith(_all, {'2027-03-02': [appt('a1', 'confirmed')]});
      rig.server.routes['GET queues'] = (r) => json({'data': [
            {'id': 'q1', 'name': 'OPD', 'facility_id': 'f1', 'status': 'open'},
            {'id': 'q2', 'name': 'Closed one', 'facility_id': 'f1', 'status': 'closed'},
            {'id': 'q3', 'name': 'Elsewhere', 'facility_id': 'f2', 'status': 'open'},
          ]});
      rig.server.routes['POST appointments/a1/check-in'] = (r) {
        rig.server.routes['GET appointments'] = (r) => json({'data': [appt('a1', 'checked_in')], 'next_cursor': null});
        return json({'data': {'id': 'qe1', 'ticket_number': 4}}, 201);
      };
      await open(t, rig);
      await t.tap(find.text('Check in'));
      await t.pumpAndSettle();
      expect(find.text('OPD'), findsOneWidget);
      await t.tap(find.text('OPD'));
      await t.pumpAndSettle();
      expect(find.text('Closed one'), findsNothing);
      expect(find.text('Elsewhere'), findsNothing);
      await t.tap(find.text('OPD').last);
      await t.pumpAndSettle();
      await t.tap(find.descendant(of: find.byType(AlertDialog), matching: find.widgetWithText(FilledButton, 'Check in')));
      await t.pumpAndSettle();
      expect(jsonDecodeMap(rig.server.last('POST appointments/a1/check-in').body), {'queue_id': 'q1', 'priority': 'normal'});
      expect(find.text('Ada Okafor is checked in and in the queue.'), findsOneWidget);
      expect(find.textContaining('Arrived'), findsOneWidget, reason: 'The list reloaded and shows the new state.');
    });

    testWidgets('with no open queue at the facility it says so instead of showing an empty choice', (t) async {
      final rig = await rigWith(_all, {'2027-03-02': [appt('a1', 'confirmed')]});
      rig.server.routes['GET queues'] = (r) => json({'data': [{'id': 'q3', 'name': 'Elsewhere', 'facility_id': 'f2', 'status': 'open'}]});
      await open(t, rig);
      await t.tap(find.text('Check in'));
      await t.pumpAndSettle();
      expect(find.textContaining('no open queue at this appointment'), findsOneWidget);
      expect(find.byType(AlertDialog), findsNothing);
      expect(rig.server.requests.where((r) => r.url.path.endsWith('/check-in')), isEmpty);
    });

    testWidgets('cancelling needs a reason of at least 3 characters and sends it', (t) async {
      final rig = await rigWith(_all, {'2027-03-02': [appt('a1', 'requested')]});
      rig.server.routes['POST appointments/a1/cancel'] = (r) => json({'data': appt('a1', 'cancelled')});
      await open(t, rig);
      await t.tap(find.text('Confirm').first);                           // the primary action for a request is Confirm; Cancel is in the menu
      await t.pumpAndSettle();
      expect(rig.server.requests.where((r) => r.url.path.endsWith('/a1/confirm')), hasLength(1));

      await t.tap(find.byTooltip('More'));
      await t.pumpAndSettle();
      await t.tap(find.text('Cancel').last);
      await t.pumpAndSettle();
      final go = find.widgetWithText(FilledButton, 'Cancel appointment');
      expect(t.widget<FilledButton>(go).onPressed, isNull);
      await t.enterText(find.byType(TextField), 'ab');
      await t.pump();
      expect(t.widget<FilledButton>(go).onPressed, isNull);
      await t.enterText(find.byType(TextField), 'Patient called to cancel');
      await t.pump();
      await t.tap(go);
      await t.pumpAndSettle();
      expect(jsonDecodeMap(rig.server.last('POST appointments/a1/cancel').body)['reason'], 'Patient called to cancel');
      expect(find.text('Cancelled.'), findsOneWidget);
    });

    testWidgets('a refusal from the server is shown and stays on screen after the list reloads', (t) async {
      final rig = await rigWith(_all, {'2027-03-02': [appt('a1', 'confirmed')]});
      rig.server.routes['POST appointments/a1/no-show'] = (r) => json({'error': {'code': 'invalid_transition', 'message': 'It is too early to mark this appointment as a no-show.'}}, 422);
      await open(t, rig);
      await t.tap(find.byTooltip('More'));
      await t.pumpAndSettle();
      await t.tap(find.text('Did not come'));
      await t.pumpAndSettle();
      expect(find.textContaining('too early'), findsOneWidget);
      expect(find.text('Ada Okafor'), findsOneWidget);
    });
  });

  group('booking', () {
    final slot = {'id': 's1', 'facility_id': 'f1', 'provider_membership_id': 'm1', 'starts_at': DateTime(2027, 3, 2, 10).toUtc().toIso8601String(), 'ends_at': DateTime(2027, 3, 2, 10, 30).toUtc().toIso8601String(), 'status': 'open'};
    final patient = PatientSummary(id: 'p1', mrn: 'MRN-1', name: 'Ada Okafor', dateOfBirth: '1990-01-01', sex: 'female', status: 'active');

    Future<Rig> bookRig({List<Map<String, dynamic>>? facilities}) async {
      final rig = await readyRig(_all);
      rig.server.routes['GET facilities'] = (r) => json({'data': facilities ?? [{'id': 'f1', 'name': 'Main Hospital'}]});
      rig.server.routes['GET slots'] = (r) => json({'data': [slot]});
      return rig;
    }

    Future<void> openBook(WidgetTester t, Rig rig, {PatientSummary? withPatient}) async {
      t.view.physicalSize = const Size(800, 2200);
      t.view.devicePixelRatio = 1;
      addTearDown(t.view.reset);
      await t.pumpWidget(appWith(rig.session, BookAppointmentScreen(key: UniqueKey(), repository: AppointmentRepository(rig.api, now: () => _now), now: () => _now, patient: withPatient)));
      await t.pumpAndSettle();
    }

    testWidgets('a single facility is chosen for you, open times are listed, and Book stays off until patient and time are chosen', (t) async {
      final rig = await bookRig();
      await openBook(t, rig);
      expect(find.text('Facility'), findsNothing, reason: 'Only one facility: nothing to choose.');
      expect(find.text('10:00'), findsOneWidget);
      final book = find.widgetWithText(FilledButton, 'Book');
      expect(t.widget<FilledButton>(book).onPressed, isNull);
      await t.tap(find.text('10:00'));
      await t.pump();
      expect(t.widget<FilledButton>(book).onPressed, isNull, reason: 'No patient yet.');
      final q = rig.server.last('GET slots').url.queryParameters;
      expect(q['facility_id'], 'f1');
      expect(q['from'], serverTime(_now), reason: 'The day is today and it is 08:00: nothing earlier is offered.');
    });

    testWidgets('booking posts the patient, the slot and the reason, and returns true', (t) async {
      final rig = await bookRig();
      rig.server.routes['POST appointments'] = (r) => json({'data': {'id': 'a1', 'status': 'confirmed'}}, 201);
      bool? result;
      t.view.physicalSize = const Size(800, 2200);
      t.view.devicePixelRatio = 1;
      addTearDown(t.view.reset);
      await t.pumpWidget(appWith(rig.session, Builder(builder: (context) => Scaffold(body: Center(child: FilledButton(onPressed: () async => result = await Navigator.of(context).push<bool>(MaterialPageRoute(builder: (_) => BookAppointmentScreen(repository: AppointmentRepository(rig.api, now: () => _now), now: () => _now, patient: patient))), child: const Text('open')))))));
      await t.tap(find.text('open'));
      await t.pumpAndSettle();
      await t.tap(find.text('10:00'));
      await t.enterText(find.widgetWithText(TextField, 'Reason (optional)'), ' Review ');
      await t.pump();
      await t.tap(find.widgetWithText(FilledButton, 'Book'));
      await t.pumpAndSettle();
      expect(jsonDecodeMap(rig.server.last('POST appointments').body), {'patient_id': 'p1', 'slot_id': 's1', 'reason': 'Review'});
      expect(result, true);
    });

    testWidgets('a slot taken meanwhile is reported and the open times reload', (t) async {
      final rig = await bookRig();
      rig.server.routes['POST appointments'] = (r) {
        rig.server.routes['GET slots'] = (r) => json({'data': []});
        return json({'error': {'code': 'slot_unavailable', 'message': 'That time was just taken.'}}, 409);
      };
      await openBook(t, rig, withPatient: patient);
      await t.tap(find.text('10:00'));
      await t.pump();
      await t.tap(find.widgetWithText(FilledButton, 'Book'));
      await t.pumpAndSettle();
      expect(find.textContaining('just taken'), findsOneWidget);
      expect(find.text('10:00'), findsNothing);
      expect(find.text('No open times on this day. Try another day.'), findsOneWidget);
    });

    testWidgets('several facilities: choose one before times load; none assigned says so', (t) async {
      final rig = await bookRig(facilities: [{'id': 'f1', 'name': 'Main Hospital'}, {'id': 'f2', 'name': 'Annex'}]);
      await openBook(t, rig);
      expect(find.text('Facility'), findsOneWidget);
      expect(rig.server.requests.where((r) => r.url.path.endsWith('/slots')), isEmpty);
      await t.tap(find.text('Facility'));
      await t.pumpAndSettle();
      await t.tap(find.text('Annex').last);
      await t.pumpAndSettle();
      expect(rig.server.last('GET slots').url.queryParameters['facility_id'], 'f2');

      final none = await bookRig(facilities: []);
      await openBook(t, none);
      expect(find.textContaining('not assigned to a facility'), findsOneWidget);
    });

    testWidgets('the patient can be chosen from a search', (t) async {
      final rig = await bookRig();
      rig.server.routes['GET patients'] = (r) => json({'data': [{'id': 'p1', 'mrn': 'MRN-1', 'name': 'Ada Okafor', 'date_of_birth': '1990-01-01', 'sex': 'female', 'status': 'active'}]});
      await openBook(t, rig);
      await t.tap(find.text('Choose a patient'));
      await t.pumpAndSettle();
      await t.enterText(find.byType(TextField), 'Ada');
      await t.pump(const Duration(milliseconds: 600));
      await t.pumpAndSettle();
      await t.tap(find.text('Ada Okafor'));
      await t.pumpAndSettle();
      expect(find.text('MRN-1 · born 1990-01-01'), findsOneWidget);
    });
  });

  testWidgets('the Appointments tile is on the home screen for people who may view appointments', (t) async {
    final rig = await readyRig(['appointments.view']);
    await t.pumpWidget(appWith(rig.session, const HomeScreen()));
    await t.pumpAndSettle();
    expect(find.text('Appointments'), findsOneWidget);
    final none = await readyRig(['patients.view']);
    await t.pumpWidget(appWith(none.session, const HomeScreen()));
    await t.pumpAndSettle();
    expect(find.text('Appointments'), findsNothing);
  });
}

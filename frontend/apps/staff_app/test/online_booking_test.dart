import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/core/parts.dart';
import 'package:salora_staff/features/appointments/appointment_list_screen.dart';
import 'package:salora_staff/features/appointments/online_booking_repository.dart';
import 'package:salora_staff/features/appointments/online_bookings_screen.dart';

import 'helpers.dart';

final _now = DateTime(2027, 3, 2, 8, 0);
const _doctor = ['appointments.view', 'patients.view', 'queues.manage', 'encounters.manage'];
const _reception = ['appointments.view', 'appointments.manage', 'patients.view', 'patients.register', 'queues.manage'];

Map<String, dynamic> booking(String id, String status, DateTime at, [Map<String, dynamic> more = const {}]) => {
      'id': id, 'reference': 'BK-$id', 'status': status, 'starts_at': at.toUtc().toIso8601String(), 'name': 'Kemi Invented', 'service': 'General consultation', 'note': 'Headaches', 'created_at': '2027-03-01T10:00:00Z', ...more,
    };

Map<String, dynamic> _refused(String code, String message) => {'error': {'code': code, 'message': message}};

Future<Rig> _open(WidgetTester t, List<String> may, List<Map<String, dynamic>> Function() bookings, {Widget? screen, List<Map<String, dynamic>> appointments = const []}) async {
  t.view.physicalSize = const Size(900, 2200);
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
  final rig = await readyRig(may);
  rig.server.routes['GET appointments'] = (r) => json({'data': appointments, 'next_cursor': null});
  rig.server.routes['GET appointments/online'] = (r) => json({'data': bookings()});
  await t.pumpWidget(appWith(rig.session, screen ?? AppointmentListScreen(key: UniqueKey(), now: () => _now)));
  await t.pumpAndSettle();
  return rig;
}

Future<void> press(WidgetTester t, Finder f) async {
  await t.ensureVisible(f.first);
  await t.tap(f.first);
  await t.pumpAndSettle();
}

Finder button(String label) => find.ancestor(of: find.text(label), matching: find.bySubtype<ButtonStyleButton>());
Map<String, dynamic> sent(Rig rig, String route) => jsonDecodeMap(rig.server.last(route).body);

void main() {
  group('in the list of appointments', () {
    testWidgets('a doctor finds what a patient booked online: at the top on any day, and on its own day in the order of the clock', (t) async {
      final day = DateTime(2027, 3, 4, 9, 20);
      await _open(t, _doctor, () => [booking('b1', 'new', day)], appointments: [
        for (final (id, hour) in [('a1', 8), ('a2', 11)])
          {'id': id, 'patient_id': 'p1', 'facility_id': 'f1', 'status': 'confirmed', 'starts_at': DateTime(2027, 3, 4, hour).toUtc().toIso8601String(), 'patient': {'name': 'Patient $id', 'mrn': 'MRN-$id'}},
      ]);
      expect(find.text('1 online booking waits for reception'), findsOneWidget);
      expect(find.text('The first is 2027-03-04 09:20. Tap to see them all.'), findsOneWidget);
      expect(find.text('Kemi Invented'), findsNothing, reason: 'It is not for today.');
      await press(t, find.byTooltip('Next day'));
      await press(t, find.byTooltip('Next day'));
      expect([for (final r in t.widgetList<RowCard>(find.descendant(of: find.byType(Rows), matching: find.byType(RowCard)))) r.title], ['Patient a1', 'Kemi Invented', 'Patient a2']);
      expect(find.text('Booked online, not confirmed'), findsOneWidget);

      await press(t, find.text('Kemi Invented'));
      expect(find.textContaining('Reception confirms online bookings'), findsOneWidget);
      expect(button('Confirm this time'), findsNothing);
    });

    testWidgets('nothing is said when nothing waits, and it is said when they could not be loaded', (t) async {
      final rig = await _open(t, _reception, () => []);
      expect(find.textContaining('nline'), findsNothing);
      expect(find.text('No appointments on this day.'), findsOneWidget);
      rig.server.routes['GET appointments/online'] = (r) => json(_refused('server_error', 'Broken'), 500);
      await press(t, find.byTooltip('Next day'));
      expect(find.textContaining('Online bookings could not be loaded'), findsOneWidget);
      rig.server.routes['GET appointments/online'] = (r) => json({'data': [booking('b1', 'new', DateTime(2027, 3, 9, 9))]});
      await press(t, find.text('Try again'));
      expect(find.text('1 online booking to confirm'), findsOneWidget);
      expect(find.textContaining('could not be loaded'), findsNothing);
      rig.server.routes['GET appointments/online'] = (r) => json(_refused('not_found', 'Not found'), 404);
      await press(t, find.byTooltip('Next day'));
      expect(find.textContaining('nline'), findsNothing, reason: 'A server that does not have this yet.');
    });
  });

  test('the line at the top of the list', () {
    List<OnlineBooking> some(List<String> states) => [for (final s in states) OnlineBooking.fromJson(booking('x', s, DateTime(2027, 3, 4)))];
    expect(bookingsWaiting(some(['unpaid']), answers: true), isNull);
    expect(bookingsWaiting(some(['new', 'new', 'confirmed']), answers: true), '2 online bookings to confirm, 1 to match with a patient record');
    expect(bookingsWaiting(some(['confirmed']), answers: true), '1 online booking to match with a patient record');
    expect(bookingsWaiting(some(['new', 'confirmed']), answers: false), '2 online bookings wait for reception');
  });

  testWidgets('all days together, sorted by what is still to do', (t) async {
    await _open(t, _reception, () => [booking('b1', 'new', DateTime(2027, 3, 4, 9)), booking('b2', 'confirmed', DateTime(2027, 3, 5, 10), {'name': 'Second Person'}), booking('b3', 'unpaid', DateTime(2027, 3, 6, 11), {'name': 'Third Person'})], screen: const OnlineBookingsScreen());
    for (final words in ['To confirm (1)', 'To match with a patient record (1)', 'Waiting for payment (1)']) {
      expect(find.text(words), findsOneWidget, reason: words);
    }
    expect(find.text('2027-03-04 · General consultation · Headaches'), findsOneWidget);
  });

  group('answering one', () {
    Future<Rig> page(WidgetTester t, String status, {List<String> may = _reception, List<Map<String, dynamic>> matches = const [], Map<String, dynamic> more = const {}}) async {
      // Opened from the list, so that going back can be seen.
      final rig = await _open(t, may, () => [booking('b1', status, DateTime(2027, 3, 4, 9, 20), {'phone': '+2348030000000', 'date_of_birth': '1990-05-05', 'sex': 'female', ...more})], screen: const OnlineBookingsScreen());
      rig.server.routes['GET marketplace/booking-requests/b1/patient-matches'] = (r) => json({'data': matches});
      rig.server.routes['POST marketplace/booking-requests/b1/decision'] = (r) => json({'data': {}});
      rig.server.routes['POST marketplace/booking-requests/b1/patient'] = (r) => json({'data': {}});
      await press(t, find.text('Kemi Invented'));
      return rig;
    }

    testWidgets('confirming the time leads to the question which patient it is, and a new patient is registered', (t) async {
      final rig = await page(t, 'new');
      expect(find.text('+2348030000000'), findsOneWidget);
      expect(find.textContaining('born 1990-05-05'), findsOneWidget, reason: 'Compared with the ID.');
      expect(rig.server.requests.where((r) => r.url.path.endsWith('patient-matches')), isEmpty, reason: 'Each look is audited, so not before it is needed.');
      await press(t, button('Confirm this time'));
      expect(sent(rig, 'POST marketplace/booking-requests/b1/decision'), {'decision': 'confirm'});
      expect(find.text('Which patient is this?'), findsOneWidget);
      expect(find.text('No similar patient is registered.'), findsOneWidget);
      await press(t, button('Register as a new patient'));
      expect(sent(rig, 'POST marketplace/booking-requests/b1/patient'), {'register_new': true});
      expect(find.text('Kemi Invented is registered, and 2027-03-04 09:20 is now an appointment.'), findsOneWidget);
    });

    testWidgets('a similar patient is chosen with one press; registering a second record needs an answer first', (t) async {
      final rig = await page(t, 'confirmed', matches: [{'patient_id': 'p7', 'mrn': 'MRN-7', 'name': 'Kemi Invented-Ade', 'date_of_birth': '1990-05-05', 'reasons': ['same_phone']}]);
      expect(find.textContaining('Same: same phone', findRichText: true), findsOneWidget);
      await press(t, button('Register as a new patient'));
      expect(find.text('Is this really a new patient?'), findsOneWidget);
      await press(t, find.text('Back'));
      expect(rig.server.requests.where((r) => r.method == 'POST' && r.url.path.endsWith('/patient')), isEmpty);
      await press(t, button('This is the patient'));
      expect(sent(rig, 'POST marketplace/booking-requests/b1/patient'), {'patient_id': 'p7'});
      expect(find.text('2027-03-04 09:20 is now an appointment for Kemi Invented-Ade.'), findsOneWidget);
    });

    testWidgets('when the server finds a similar patient after all, it is asked and then sent again', (t) async {
      final rig = await page(t, 'confirmed');
      rig.server.routes['POST marketplace/booking-requests/b1/patient'] = (r) => jsonDecodeMap(r.body)['confirm_not_duplicate'] == true ? json({'data': {}}) : json(_refused('possible_duplicates', 'A similar patient is already registered.'), 409);
      await press(t, button('Register as a new patient'));
      await press(t, find.text('It is a different person'));
      expect(sent(rig, 'POST marketplace/booking-requests/b1/patient'), {'register_new': true, 'confirm_not_duplicate': true});
    });

    testWidgets('a known patient number is used', (t) async {
      final rig = await page(t, 'confirmed');
      expect(t.widget<OutlinedButton>(button('Use this number')).enabled, isFalse);
      await t.enterText(find.byType(TextField), ' MRN-12 ');
      await t.pumpAndSettle();
      await press(t, button('Use this number'));
      expect(sent(rig, 'POST marketplace/booking-requests/b1/patient'), {'mrn': 'MRN-12'});
    });

    testWidgets('declining needs a reason the patient can read, and says when money must go back', (t) async {
      final rig = await page(t, 'new', more: {'price_minor': 500000, 'paid': true});
      await press(t, button('Decline'));
      expect(find.textContaining('They have paid: the hospital must return the money.'), findsOneWidget);
      await press(t, find.text('Please choose another day'));
      await press(t, find.descendant(of: find.byType(AlertDialog), matching: button('Decline')));
      expect(sent(rig, 'POST marketplace/booking-requests/b1/decision'), {'decision': 'decline', 'note': 'Please choose another day'});
      expect(find.text('The booking of Kemi Invented is declined. The time is open again.'), findsOneWidget);
    });

    testWidgets('somebody who answers but may not see patients does not get the record to choose; an unpaid one waits', (t) async {
      final rig = await page(t, 'new', may: const ['appointments.view', 'marketplace.manage']);
      await press(t, button('Confirm this time'));
      expect(find.textContaining('Reception still has to choose the patient record.'), findsOneWidget);
      expect(rig.server.requests.where((r) => r.url.path.endsWith('patient-matches')), isEmpty);
    });

    testWidgets('when somebody else has answered already, that is said and nothing is lost', (t) async {
      final rig = await page(t, 'new');
      rig.server.routes['POST marketplace/booking-requests/b1/decision'] = (r) => json(_refused('already_decided', 'This request was already answered.'), 409);
      await press(t, button('Confirm this time'));
      expect(find.text('This request was already answered.'), findsOneWidget);
      expect(find.text('Which patient is this?'), findsNothing);
    });
  });
}

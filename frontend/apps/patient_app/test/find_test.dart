import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_patient/models.dart';
import 'package:salora_patient/parts.dart';
import 'package:salora_patient/words.dart';

import 'helpers.dart';

final _doctor = {'id': 'd1', 'title': 'Dr', 'full_name': 'Invented', 'specialty': 'Cardiology', 'bio': null, 'languages': ['English', 'Hausa'], 'years_experience': 12, 'licence_body': 'MDCN'};
final _at = {'slug': 'grace', 'display_name': 'Grace Hospital', 'city': 'Ikeja', 'state': 'Lagos', 'phone': '08030000000', 'verified': true};

void main() {
  testWidgets('doctors are searched on their own, and open the place where they work', (t) async {
    final p = Phone(size: const Size(400, 1300));
    p.server.routes['GET public/doctors'] = (_) => json({'data': [{'doctor': _doctor, 'facility': _at}], 'meta': {'total': 1}});
    await p.start(t);
    await p.search(t);
    await t.tapText('Doctors');
    expect(find.text('1 doctor'), findsOneWidget);
    expect(find.text('Dr Invented'), findsOneWidget);
    expect(find.text("12 years' experience"), findsOneWidget);
    expect(find.text('Speaks English, Hausa'), findsOneWidget);
    await t.tapText('Dr Invented');
    expect(find.text('Opening hours'), findsOneWidget);
  });

  testWidgets('medicines wait for a word, and say it is only what the pharmacy reported', (t) async {
    final p = Phone(size: const Size(400, 1300));
    p.server.routes['GET public/medicines'] = (_) => json({'data': [{'medicine': 'Paracetamol 500 mg', 'requires_prescription': true, 'availability': 'low', 'as_of': DateTime.now().toUtc().subtract(const Duration(hours: 3)).toIso8601String(), 'facility': _at}], 'meta': {'total': 1}});
    await p.start(t);
    await p.search(t);
    await t.tapText('Medicines');
    expect(find.text('Which medicine do you need?'), findsOneWidget);
    expect(p.asked('GET public/medicines'), isFalse);
    await t.enterText(find.byType(TextField).first, 'para');
    await t.testTextInput.receiveAction(TextInputAction.search);
    await t.pumpAndSettle();
    expect(find.text('Reported low'), findsOneWidget);
    expect(find.text('Reported 3 hours ago'), findsOneWidget);
    expect(find.text('Prescription needed'), findsOneWidget);
    expect(find.textContaining('Call to confirm before you travel'), findsOneWidget);
    await t.tapText('Call 08030000000');
    expect('${p.openedPages.single}', 'tel:08030000000');
  });

  testWidgets('a kind of test can be chosen instead of typing', (t) async {
    final p = Phone(size: const Size(400, 1300));
    p.server.routes['GET public/services'] = (_) => json({'data': [{'service': {'id': 's', 'name': 'Blood count', 'category': 'laboratory', 'description': null, 'price_from_minor': 350000, 'prep_instructions': 'No fasting needed.', 'turnaround_hours': 24}, 'facility': {..._at, 'verified': false}}], 'meta': {'total': 1}});
    await p.start(t);
    await p.search(t);
    await t.tapText('Tests');
    await t.chip('Laboratory tests');
    expect(p.server.last('GET public/services').url.queryParameters['category'], 'laboratory');
    expect(find.text('Results in about 1 day'), findsOneWidget);
    expect(find.text('Before you come: No fasting needed.'), findsOneWidget);
    expect(find.text('Not verified yet'), findsOneWidget);
  });

  testWidgets('places can be narrowed, and hours that were not checked are not repeated', (t) async {
    final p = Phone(size: const Size(400, 1300));
    final week = {for (final d in ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun']) d: '08:00-17:00'};
    p.server.routes['GET public/facilities'] = (_) => json({'data': [
          {...card, 'opening_hours': week, 'consultation_from_minor': 500000, 'service_names': ['Blood count']},
          {...card, 'slug': 'other', 'display_name': 'Other Clinic', 'verified': false, 'opening_hours': week},
        ], 'meta': {'total': 2}});
    await p.start(t);
    await p.search(t);
    expect(find.text('Verified listing'), findsOneWidget);
    expect(find.text('Not verified yet'), findsOneWidget);
    expect(find.text('Today: 08:00-17:00'), findsOneWidget);
    expect(find.textContaining('Consultation from ₦5,000'), findsOneWidget);
    await t.chip('Pharmacies');
    await t.chip('Filters');
    await t.tapText('Verified');
    await t.tapText('Show places');
    expect(find.text('Filters: 1 on'), findsOneWidget);
    final q = p.server.last('GET public/facilities').url.queryParameters;
    expect((q['type'], q['verified'], q['bookable']), ('pharmacy', '1', null));
  });

  testWidgets('typing suggests what the words could mean, and choosing one looks for exactly that', (t) async {
    final p = Phone(size: const Size(400, 1300));
    p.server.routes['GET public/suggest'] = (_) => json({'data': {
          'facilities': [{'slug': 'grace', 'name': 'Grace Hospital', 'facility_type': 'hospital', 'city': 'Ikeja', 'state': 'Lagos', 'verified': true}],
          'doctors': [], 'specialties': ['Cardiology'], 'services': [], 'medicines': [], 'locations': [{'city': null, 'state': 'Lagos'}],
        }});
    p.server.routes['GET public/doctors'] = (_) => json({'data': [{'doctor': _doctor, 'facility': _at}], 'meta': {'total': 1}});
    await p.start(t);
    await p.search(t);
    await t.enterText(find.byType(TextField), 'c');
    await t.pump(const Duration(milliseconds: 400));
    expect(p.asked('GET public/suggest'), isFalse, reason: 'One letter says too little.');
    await t.enterText(find.byType(TextField), 'card');
    await t.pump(const Duration(milliseconds: 400));
    await t.pumpAndSettle();
    expect(find.text('Hospital · Ikeja'), findsOneWidget);
    await t.tapText('Cardiology');
    expect(p.server.last('GET public/doctors').url.queryParameters['q'], 'Cardiology');
    expect(find.text('Dr Invented'), findsOneWidget);

    await t.enterText(find.byType(TextField), 'lag');
    await t.pump(const Duration(milliseconds: 400));
    await t.pumpAndSettle();
    await t.tapText('Lagos');
    final q = p.server.last('GET public/facilities').url.queryParameters;
    expect((q['q'], q['state']), (null, 'Lagos'));

    await t.enterText(find.byType(TextField), 'grace');
    await t.pump(const Duration(milliseconds: 400));
    await t.pumpAndSettle();
    await t.tapText('Hospital · Ikeja');
    expect(find.text('Opening hours'), findsOneWidget);
  });

  testWidgets('suggestions that fail are left out, and the search still works', (t) async {
    final p = Phone();
    p.server.slowRoutes['GET public/suggest'] = (_) async => throw Exception('no network');
    await p.start(t);
    await p.search(t);
    await t.enterText(find.byType(TextField), 'grace');
    await t.pump(const Duration(milliseconds: 400));
    await t.testTextInput.receiveAction(TextInputAction.search);
    await t.pumpAndSettle();
    expect(find.text('1 place'), findsOneWidget);
  });

  testWidgets('an older server without a search says so and leaves the rest working', (t) async {
    final p = Phone(size: const Size(400, 1300));
    p.server.routes['GET public/doctors'] = (_) => json({'error': {'code': 'not_found', 'message': 'Not found.'}}, 404);
    await p.start(t);
    await p.search(t);
    await t.tapText('Doctors');
    expect(find.text('Try again'), findsOneWidget);
    await t.tapText('Places');
    expect(find.text('1 place'), findsOneWidget);
  });

  test('progress follows the booking, and shows no later steps for one that stopped', () {
    String said(String status, {bool pays = false}) => visitSteps(status, paysOnline: pays).map((s) => '${s.label} ${s.said}').join(', ');
    expect(said('unpaid', pays: true), 'Booked done, Paid now, Confirmed still to come, Your visit still to come');
    expect(said('new', pays: true), 'Booked done, Paid done, Confirmed now, Your visit still to come');
    expect(said('confirmed'), 'Booked done, Confirmed done, Your visit now');
    expect(said('completed'), 'Booked done, Confirmed done, Your visit done');
    expect(said('declined', pays: true), 'Booked done, Not going ahead stopped');
  });

  test('the week is in order whatever the server sends, and today is the day it is in Nigeria', () {
    final week = openingWeek({'sun': 'Emergency only', 'monday': '08:00-16:00', 'tue': null});
    expect(week.map((d) => d.day), ['Monday', 'Sunday']);
    expect(hoursToday(week, DateTime.parse('2026-12-27T23:30:00Z')), '08:00-16:00');
    expect(openingWeek(null), isEmpty);
  });

  test('initials and small words', () {
    expect(['Grace Specialist Hospital', '(St) Mary', 'X', ''].map(Initials.of), ['GS', 'SM', 'X', '']);
    expect([turnaround(null), turnaround(1), turnaround(24), turnaround(72)], [null, 'Results in about 1 hour', 'Results in about 1 day', 'Results in about 3 days']);
    expect(Doctor.fromJson(_doctor).years, 12);
  });
}

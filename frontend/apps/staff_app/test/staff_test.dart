import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/core/parts.dart';
import 'package:salora_staff/features/staff/appraisal_screen.dart';
import 'package:salora_staff/features/staff/my_work_screen.dart';
import 'package:salora_staff/features/staff/person_screen.dart';
import 'package:salora_staff/features/staff/staff_repository.dart';
import 'package:salora_staff/features/staff/staff_screen.dart';

import 'helpers.dart';

/// Tuesday 2 March 2027, ten in the morning.
final _now = DateTime(2027, 3, 2, 10);
const _hr = ['hr.manage'];

String _at(int day, int hour, [int minute = 0]) => DateTime(2027, 3, day, hour, minute).toUtc().toIso8601String();
Map<String, dynamic> _shift(String id, String who, int day, int from, int hours, {String kind = 'day', bool leave = false, String? came, String? left}) => {
      'id': id, 'membership_id': who, 'facility_id': 'f1', 'name': _names[who], 'job_title': 'Nurse', 'facility_name': 'Main', 'kind': kind, 'status': 'planned', 'on_leave': leave, //
      'starts_at': _at(day, from), 'ends_at': _at(day, from + hours), 'in_at': came, 'out_at': left,
    };
const _names = {'m1': 'Ada Invented', 'm2': 'Bola Invented', 'm3': 'Chi Invented'};
Map<String, dynamic> _person(String id, {bool record = true, Map<String, dynamic> more = const {}}) => {
      'membership_id': id, 'name': _names[id], 'roles': ['Nurse'], 'has_profile': record, 'job_title': record ? 'Senior nurse' : null, 'employment_type': record ? 'permanent' : null, 'licence_expired': false, 'licence_ends_soon': false, //
      'facilities': [{'id': 'f1', 'name': 'Main'}], 'is_you': false, ...more,
    };
Map<String, dynamic> _leave(String id, String who, String status, String from, String to, {int days = 5, int clashes = 0, bool mine = false, Map<String, dynamic> more = const {}}) => {
      'id': id, 'membership_id': who, 'name': _names[who], 'type': 'annual', 'starts_on': '${from}T00:00:00.000000Z', 'ends_on': '${to}T00:00:00.000000Z', 'reason': 'Wedding', 'status': status, 'working_days': days, //
      'clashing_shifts': clashes, 'mine': mine, 'allowance': status == 'requested' ? {'allowed': 20, 'approved': 5, 'pending': days, 'remaining': 15 - days} : null, ...more,
    };
Map<String, dynamic> _appraisal(String status, {Map<String, int> ratings = const {}, String? goals}) =>
    {'id': 'a1', 'membership_id': 'm1', 'period_start': '2026-01-01', 'period_end': '2026-12-31', 'appraiser_name': 'Hawa HR', 'ratings': ratings.isEmpty ? null : ratings, 'overall': ratings.isEmpty ? null : 4.5, 'goals': goals, 'status': status};

Future<Rig> _rig(WidgetTester t, {double width = 1300, List<String> may = _hr}) async {
  t.view.physicalSize = Size(width, 2600);
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
  final rig = await readyRig(may);
  void answer(String path, Object value) => rig.server.routes['GET $path'] = (r) => json({'data': value});
  answer('facilities', [{'id': 'f1', 'name': 'Main'}]);
  answer('hr/today', {
    'planned': [_shift('s1', 'm1', 2, 8, 8, came: _at(2, 7, 54)), _shift('s2', 'm2', 2, 8, 8), _shift('s3', 'm3', 2, 19, 5, kind: 'night')],
    'also_here': [{'membership_id': 'm4', 'name': 'Dele Invented', 'in_at': _at(2, 8, 20)}],
    'on_leave': [{'membership_id': 'm5', 'name': 'Efe Invented', 'until': '2027-03-05'}],
  });
  answer('hr/staff', [_person('m1'), _person('m2', more: {'licence_expires_on': '2027-02-18', 'licence_expired': true, 'here_since': _at(2, 7)}), _person('m3', record: false)]);
  answer('hr/leave-requests', [_leave('l1', 'm1', 'requested', '2027-03-08', '2027-03-12', clashes: 2)]);
  answer('hr/training/compliance', {'mandatory_courses': 1, 'staff_checked': 3, 'gaps': [{'membership_id': 'm3', 'name': 'Chi Invented', 'course_id': 'c1', 'course': 'Fire safety', 'status': 'missing', 'expires_on': null}]});
  answer('hr/training-courses', [{'id': 'c1', 'name': 'Fire safety', 'validity_months': 24, 'mandatory': true, 'is_active': true}]);
  answer('hr/public-holidays', <Object>[]);
  answer('hr/shifts', [_shift('s1', 'm1', 2, 8, 8), _shift('s4', 'm2', 4, 19, 12, kind: 'night', leave: true)]);
  return rig;
}

/// Laid out for a computer, unless the window is as narrow as a phone.
Future<void> _show(WidgetTester t, Rig rig, Widget screen) async {
  await t.pumpWidget(const SizedBox());
  await t.pumpWidget(appWith(rig.session, Desk(on: t.view.physicalSize.width > 600, child: screen)));
  await t.pumpAndSettle();
}

Future<void> press(WidgetTester t, Finder f) async {
  await t.ensureVisible(f.first);
  await t.tap(f.first);
  await t.pumpAndSettle();
}

Finder _button(String label) => find.ancestor(of: find.text(label), matching: find.bySubtype<ButtonStyleButton>());
bool _ready(WidgetTester t, String label) => t.widget<ButtonStyleButton>(_button(label).last).onPressed != null;
Map<String, dynamic> _sent(Rig rig, String route) => jsonDecodeMap(rig.server.last(route).body);

void main() {
  testWidgets('today says who is here, who is late, who is away and what waits', (t) async {
    final rig = await _rig(t);
    await _show(t, rig, StaffScreen(now: () => _now));
    for (final words in ['Here since 07:54', 'Not here yet', 'Comes at 19:00', 'Bola Invented is not here yet. The shift began at 08:00.', 'Here without a shift', 'Dele Invented', 'Efe Invented, until Fri 5 Mar', '1 request for leave to decide', 'Bola Invented: licence ended Thu 18 Feb', '1 certificate is missing, has ended or ends soon']) {
      expect(find.text(words), findsOneWidget, reason: words);
    }
    await press(t, find.text('1 request for leave to decide'));
    expect(find.text('2 shifts planned then'), findsOneWidget);
  });

  testWidgets('the roster of a week shows shifts by person and day, and who has none', (t) async {
    final rig = await _rig(t);
    await _show(t, rig, StaffScreen(part: 'roster', now: () => _now));
    final asked = rig.server.last('GET hr/shifts').url.queryParameters;
    expect([asked['facility_id'], asked['status']], ['f1', 'planned']);
    expect([find.text('Mon 1 Mar to Sun 7 Mar'), find.text('08:00–16:00'), find.text('19:00–07:00'), find.text('On leave')].every((f) => f.evaluate().length == 1), isTrue);
    expect(find.widgetWithText(ActionChip, 'Chi Invented'), findsOneWidget);
    expect(find.byTooltip('Plan Ada Invented on Mon 1 Mar'), findsNothing, reason: 'That day is over.');
    expect(find.byTooltip('Plan Ada Invented on Wed 3 Mar'), findsOneWidget);
    await press(t, find.byTooltip('The week after'));
    expect(find.text('Mon 8 Mar to Sun 14 Mar'), findsOneWidget);
    await press(t, find.text('This week'));

    rig.server.routes['POST hr/shifts/s4/cancel'] = (r) => json({'data': {}});
    await press(t, find.text('19:00–07:00'));
    expect(find.textContaining('Leave was approved after this shift was planned.'), findsOneWidget);
    await press(t, find.text('Cancel the shift'));
    await press(t, find.text('Cancel the shift'));
    expect(rig.server.requests.where((r) => r.url.path.endsWith('hr/shifts/s4/cancel')), hasLength(1));
    expect(find.text('The shift of Bola Invented on Thu 4 Mar is cancelled.'), findsOneWidget);
  });

  testWidgets('shifts are planned for several days at once, and the days that were not possible are named', (t) async {
    final rig = await _rig(t);
    rig.server.routes['POST hr/shifts/plan'] = (r) => json({'data': {'planned': 4, 'refused': [{'starts_at': _at(4, 19), 'code': 'on_leave', 'message': 'x'}]}}, 201);
    await _show(t, rig, StaffScreen(part: 'roster', now: () => _now));
    await press(t, find.byTooltip('Plan Ada Invented on Wed 3 Mar'));
    expect(find.text('Plan 1 shift'), findsOneWidget);
    await press(t, find.widgetWithText(ChoiceChip, 'Night'));
    expect(find.text('Ends the next day.'), findsOneWidget);
    expect(find.widgetWithText(FilterChip, 'Mon 1 Mar'), findsNothing, reason: 'Nobody plans a day that is over.');
    await press(t, find.text('Monday to Friday').last);
    await press(t, find.widgetWithText(FilterChip, 'Fri 12 Mar'));
    await press(t, find.text('Plan 5 shifts'));
    final sent = _sent(rig, 'POST hr/shifts/plan');
    expect([sent['membership_id'], sent['kind'], (sent['times'] as List).length], ['m1', 'night', 5]);
    expect((sent['times'] as List).first, {'starts_at': _at(3, 19), 'ends_at': _at(4, 7)});
    expect(find.text('4 shifts planned for Ada Invented. Not possible: Thu 4 Mar (on leave).'), findsOneWidget);
  });

  testWidgets('on a phone the roster shows one day at a time', (t) async {
    final rig = await _rig(t, width: 390);
    await _show(t, rig, StaffScreen(part: 'roster', now: () => _now));
    expect(find.byType(RowCard), findsOneWidget);
    expect(find.text('Ada Invented'), findsOneWidget);
    await press(t, find.widgetWithText(ChoiceChip, 'Thu 4 Mar (1)'));
    expect(find.text('Bola Invented'), findsOneWidget);
    expect(find.text('On leave then'), findsOneWidget);
    await press(t, find.widgetWithText(ChoiceChip, 'Fri 5 Mar (0)'));
    expect(find.text('No shifts are planned for this day.'), findsOneWidget);
  });

  testWidgets('leave is approved, or declined with a reason, and never one\'s own', (t) async {
    final rig = await _rig(t);
    rig.server.routes['POST hr/leave-requests/l1/decision'] = (r) => json({'data': {}});
    await _show(t, rig, StaffScreen(part: 'leave', now: () => _now));
    await press(t, find.text('Ada Invented'));
    expect(find.text('10 of 20 days left in 2027'), findsOneWidget);
    expect(find.textContaining('2 shifts planned in this time.'), findsOneWidget);
    await press(t, find.text('Decline'));
    expect(find.text('Write why it is not possible. They will read it.'), findsOneWidget);
    expect(rig.server.requests.where((r) => r.url.path.endsWith('decision')), isEmpty, reason: 'Not without a reason.');
    await t.enterText(find.byType(TextField), 'Too few people');
    await t.pumpAndSettle();
    await press(t, find.text('Decline'));
    expect(_sent(rig, 'POST hr/leave-requests/l1/decision'), {'decision': 'reject', 'note': 'Too few people'});
    expect(find.text('The leave of Ada Invented was declined.'), findsOneWidget);

    await press(t, find.text('Ada Invented'));
    await press(t, find.text('Approve'));
    expect(_sent(rig, 'POST hr/leave-requests/l1/decision'), {'decision': 'approve'});
    expect(find.text('The leave of Ada Invented is approved. 2 shifts on the roster need somebody else.'), findsOneWidget);

    rig.server.routes['GET hr/leave-requests'] = (r) => json({'data': [_leave('l1', 'm1', 'requested', '2027-03-08', '2027-03-12', mine: true)]});
    await _show(t, rig, StaffScreen(part: 'leave', now: () => _now));
    await press(t, find.text('Ada Invented'));
    expect(find.text('Approve'), findsNothing);
    expect(find.textContaining('This is your own request.'), findsOneWidget);
  });

  testWidgets('people are found by name, and by what needs doing', (t) async {
    final rig = await _rig(t);
    await _show(t, rig, StaffScreen(part: 'people', now: () => _now));
    expect(find.byType(RowCard), findsNWidgets(3));
    await press(t, find.text('Licence ended or ending (1)'));
    expect([for (final r in t.widgetList<RowCard>(find.byType(RowCard))) r.title], ['Bola Invented']);
    await press(t, find.text('No record yet (1)'));
    expect([for (final r in t.widgetList<RowCard>(find.byType(RowCard))) r.title], ['Chi Invented']);
    await press(t, find.text('Everybody (3)'));
    await t.enterText(find.byType(TextField), 'ada');
    await t.pumpAndSettle();
    expect(find.byType(RowCard), findsOneWidget);
  });

  testWidgets('a missing certificate is written down from the list', (t) async {
    final rig = await _rig(t);
    rig.server.routes['POST hr/staff/m3/training'] = (r) => json({'data': {}}, 201);
    await _show(t, rig, StaffScreen(part: 'training', now: () => _now));
    expect(find.text('Never done'), findsOneWidget);
    await press(t, find.text('Write down'));
    expect(find.text('The certificate holds for 24 months.'), findsOneWidget);
    await press(t, find.text('Save'));
    expect(_sent(rig, 'POST hr/staff/m3/training'), {'course_id': 'c1', 'completed_on': '2027-03-02'});
    expect(find.text('Fire safety is written down for Chi Invented.'), findsOneWidget);
  });

  testWidgets('the page of a person has their record, and it can be changed', (t) async {
    final rig = await _rig(t);
    void answer(String path, Object value) => rig.server.routes['GET $path'] = (r) => json({'data': value});
    answer('hr/staff/m1', _person('m1', more: {'licence_body': 'NMCN', 'licence_number': 'X-1', 'licence_expires_on': '2028-01-31', 'hired_on': '2022-05-01'}));
    answer('hr/staff/m1/leave-balance', {'year': 2027, 'balances': {'annual': {'allowed': 20, 'approved': 5, 'pending': 2, 'remaining': 13}}});
    answer('hr/staff/m1/training', [
      {'course_id': 'c2', 'course': 'Life support', 'completed_on': '2026-04-10', 'expires_on': '2027-04-10', 'status': 'expiring'},
      {'course_id': 'c2', 'course': 'Life support', 'completed_on': '2025-04-10', 'expires_on': '2026-04-10', 'status': 'expired'},
      {'course_id': 'c1', 'course': 'Fire safety', 'completed_on': '2024-01-10', 'expires_on': '2026-01-10', 'status': 'expired'},
    ]);
    answer('hr/appraisals', [_appraisal('draft')]);
    answer('departments', [{'id': 'd1', 'name': 'Surgery', 'is_active': true}]);
    rig.server.routes['PUT hr/staff/m1/profile'] = (r) => json({'data': {}});
    rig.server.routes['PUT hr/staff/m1/leave-entitlements'] = (r) => json({'data': {}});
    await _show(t, rig, PersonScreen(personId: 'm1', now: () => _now));
    for (final words in ['NMCN X-1', 'Mon 31 Jan 2028', '1 May 2022', '13 days left', '5 days approved, 2 days asked for, of 20 days in 2027', 'Ended Sat 10 Jan 2026', 'Ends Sat 10 Apr', 'Renewed since', 'Still being written']) {
      expect(find.text(words), findsOneWidget, reason: words);
    }
    await press(t, find.text('Change the record'));
    await t.enterText(find.widgetWithText(TextField, 'Job title'), 'Matron');
    await t.pumpAndSettle();
    await press(t, find.text('Save'));
    expect(_sent(rig, 'PUT hr/staff/m1/profile'), {'job_title': 'Matron', 'employment_type': 'permanent', 'department_id': null, 'hired_on': '2022-05-01', 'licence_body': 'NMCN', 'licence_number': 'X-1', 'licence_expires_on': '2028-01-31'});

    await press(t, find.text('Change the allowance'));
    await t.enterText(find.widgetWithText(TextField, 'Sick leave'), '7,5');
    await t.pumpAndSettle();
    await press(t, find.text('Save'));
    expect(_sent(rig, 'PUT hr/staff/m1/leave-entitlements'), {'year': 2027, 'allowances': {'annual': 20.0, 'sick': 7.5}});
  });

  testWidgets('an appraisal is handed over once something is rated and the goals are written', (t) async {
    final rig = await _rig(t);
    rig.server.routes['PATCH hr/appraisals/a1'] = (r) => json({'data': {}});
    rig.server.routes['POST hr/appraisals/a1/submit'] = (r) => json({'data': {}});
    await _show(t, rig, AppraisalScreen(appraisal: Appraisal(_appraisal('draft')), name: 'Ada Invented', now: () => _now));
    expect(_ready(t, 'Hand it over'), isFalse);
    await press(t, find.text('4 Very good').at(2));
    await t.enterText(find.widgetWithText(TextField, 'Goals'), 'Lead a shift');
    await t.pumpAndSettle();
    await press(t, find.text('Hand it over'));
    expect(find.text('Hand it over to Ada Invented?'), findsOneWidget);
    await press(t, find.text('Hand it over').last);
    expect(_sent(rig, 'PATCH hr/appraisals/a1'), {'ratings': {'Teamwork': 4}, 'strengths': null, 'improvement_areas': null, 'goals': 'Lead a shift'});
    expect(rig.server.requests.last.url.path, endsWith('hr/appraisals/a1/submit'));
  });

  group('my work', () {
    Future<Rig> mine(WidgetTester t, {Map<String, dynamic>? clock}) async {
      final rig = await _rig(t, may: const []);
      void answer(String path, Object value) => rig.server.routes['GET $path'] = (r) => json({'data': value});
      answer('my/attendance', clock ?? {'here_since': null, 'facility_id': null, 'events': <Object>[]});
      answer('my/shifts', [_shift('s9', 'm1', 3, 19, 12, kind: 'night')]);
      answer('my/leave', [_leave('l2', 'm1', 'approved', '2027-03-20', '2027-03-24'), _leave('l3', 'm1', 'rejected', '2027-01-10', '2027-01-12', more: {'decision_note': 'Too few people', 'decided_by_name': 'Hawa HR'})]);
      answer('my/leave/balance', {'year': 2027, 'balances': {'annual': {'allowed': 20, 'approved': 5, 'pending': 0, 'remaining': 3}}});
      answer('my/training', <Object>[]);
      answer('my/appraisals', [_appraisal('submitted', ratings: {'Teamwork': 5, 'Reliability': 4}, goals: 'Lead a shift')]);
      return rig;
    }

    testWidgets('clocks in, and shows shifts and leave', (t) async {
      final rig = await mine(t);
      rig.server.routes['POST my/attendance'] = (r) {
        rig.server.routes['GET my/attendance'] = (r) => json({'data': {'here_since': _at(2, 9, 58), 'facility_id': 'f1', 'events': [{'event': 'in', 'occurred_at': _at(2, 9, 58), 'facility_name': 'Main'}]}});
        return json({'data': {}}, 201);
      };
      await _show(t, rig, MyWorkScreen(now: () => _now));
      for (final words in ['You are not clocked in', 'Tomorrow', 'until 07:00 the next day', '3 days left', 'To read']) {
        expect(find.text(words), findsOneWidget, reason: words);
      }
      expect(find.textContaining('“Too few people” (Hawa HR)'), findsOneWidget);
      expect(find.text('Take back'), findsOneWidget, reason: 'Only what is still to come.');
      await press(t, find.text('Clock in'));
      expect(_sent(rig, 'POST my/attendance'), {'facility_id': 'f1', 'event': 'in'});
      expect([find.text('You are at work').evaluate().length, find.text('Since 09:58').evaluate().length, find.text('Clock out').evaluate().length], [1, 1, 1]);
    });

    testWidgets('leave says what it costs before it is asked for', (t) async {
      final rig = await mine(t);
      rig.server.routes['GET hr/public-holidays'] = (r) => json({'data': r.url.queryParameters['year'] == '2027' ? [{'id': 'h1', 'holiday_date': '2027-03-03', 'name': 'Invented day'}] : <Object>[]});
      rig.server.routes['POST my/leave'] = (r) => json({'data': {}}, 201);
      await _show(t, rig, MyWorkScreen(now: () => _now));
      await press(t, find.text('Ask for leave'));
      expect(_ready(t, 'Send'), isFalse);
      Future<void> pick(String field, String day) async {
        await press(t, find.text(field));
        await t.tap(find.descendant(of: find.byType(DatePickerDialog), matching: find.text(day)));
        await t.tap(find.text('OK'));
        await t.pumpAndSettle();
      }

      await pick('First day', '3');
      expect(find.textContaining('No working days'), findsOneWidget);
      await pick('Last day', '9');
      expect(find.text('That is 4 days in 2027: 1 day more than you have left.'), findsOneWidget);
      expect(_ready(t, 'Send'), isFalse);
      await pick('Last day', '8');
      expect(find.text('3 working days, without weekends and public holidays. After this you have 0 days left in 2027.'), findsOneWidget);
      await press(t, find.text('Send'));
      expect(_sent(rig, 'POST my/leave'), {'type': 'annual', 'starts_on': '2027-03-03', 'ends_on': '2027-03-08'});
      expect(find.textContaining('You asked for annual leave, Wed 3 Mar to Mon 8 Mar.'), findsOneWidget);
    });

    testWidgets('an appraisal is read and confirmed with a comment', (t) async {
      final rig = await mine(t);
      rig.server.routes['POST my/appraisals/a1/acknowledge'] = (r) => json({'data': {}});
      await _show(t, rig, MyWorkScreen(now: () => _now));
      await press(t, find.text('To read'));
      expect(find.text('How the work is done: 4.5 of 5'), findsOneWidget);
      expect(find.text('5 Outstanding'), findsOneWidget);
      await t.enterText(find.byType(TextField), 'Agreed');
      await press(t, find.text('I have read it'));
      expect(_sent(rig, 'POST my/appraisals/a1/acknowledge'), {'comment': 'Agreed'});
      expect(find.text('You have confirmed that you read your appraisal.'), findsOneWidget);
    });
  });

  test('a day inside a sentence keeps the capitals of a date', () {
    expect([for (final d in [2, 3, 4]) dayInText(DateTime(2027, 3, d, 19), _now)], ['today', 'tomorrow', 'Thu 4 Mar']);
  });

  test('working days leave out weekends and public holidays', () {
    final holiday = [(id: 'h', day: DateTime(2027, 3, 3), name: 'x')];
    expect(workingDays(DateTime(2027, 3, 1), DateTime(2027, 3, 14), holiday), 9);
    expect(workingDays(DateTime(2027, 3, 6), DateTime(2027, 3, 7), const []), 0);
    expect([mondayOf(DateTime(2027, 3, 7, 23)), plusDays(DateTime(2027, 2, 28), 1)], [DateTime(2027, 3, 1), DateTime(2027, 3, 1)]);
  });
}

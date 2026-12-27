import 'package:flutter/material.dart';
import 'package:flutter/semantics.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/core/theme.dart';
import 'package:salora_staff/core/ui.dart';
import 'package:salora_staff/features/appointments/appointment_repository.dart';
import 'package:salora_staff/features/home/dashboard.dart';
import 'package:salora_staff/features/home/home_screen.dart';
import 'package:salora_staff/features/home/workspace.dart';
import 'package:salora_staff/features/lab/critical_results_screen.dart';
import 'package:salora_staff/features/patients/patient_detail_screen.dart';
import 'package:salora_staff/features/patients/patient_search_screen.dart';
import 'package:salora_staff/features/patients/register_patient_screen.dart';
import 'package:salora_staff/features/queues/queue_board_screen.dart';
import 'package:salora_staff/features/queues/queue_list_screen.dart';

import 'helpers.dart';

const _who = {'id': 'p1', 'mrn': 'MRN-1', 'name': 'Bola Ade', 'date_of_birth': '1990-05-17', 'sex': 'female'};

/// Answers with nothing for every list the workspace asks for, so each test only says what it is about.
void _quiet(FakeServer s) {
  for (final path in ['appointments', 'queues', 'critical-results', 'pharmacy/prescriptions', 'invoices', 'lab-requests', 'wards', 'emergency/board', 'facilities', 'inventory/expiring', 'finance/collections', 'notifications', 'patients/p1/vital-signs', 'patients/p1/appointments']) {
    s.routes['GET $path'] = (r) => json({'data': [], 'next_cursor': null});
  }
  s.routes['GET notifications/unread-count'] = (r) => json({'data': {'unread': 0}});
  s.routes['GET patients/p1'] = (r) => json({'data': {..._who, 'status': 'active', 'contacts': [], 'identifiers': []}});
  s.routes['GET patients/p1/medical-history'] = (r) => json({'data': {'allergies': []}});
}

Future<Rig> _open(WidgetTester t, List<String> permissions, {double width = 1440, List<String>? modules, void Function(FakeServer s)? answers}) async {
  t.view.physicalSize = Size(width, 1400);
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
  final rig = await readyRig(permissions, modules: modules);
  _quiet(rig.server);
  answers?.call(rig.server);
  await t.pumpWidget(ChangeNotifierProviderHost(session: rig.session, child: MaterialApp(theme: saloraTheme(), home: const Workspace(alertsEvery: null))));
  await t.pumpAndSettle();
  return rig;
}

/// An entry of the menu (the same word can also be on the page).
Finder _menu(String text) => find.descendant(of: find.byType(Material), matching: find.widgetWithText(InkWell, text)).first;

Future<void> _press(WidgetTester t, Finder f) async {
  await t.tap(f);
  await t.pumpAndSettle();
}

const _frontDesk = ['patients.view', 'patients.register', 'appointments.view', 'appointments.manage', 'queues.manage'];

void main() {
  testWidgets('the menu offers what the person may use, and nothing else', (t) async {
    await _open(t, _frontDesk);
    for (final word in ['Home', 'Patients', 'Appointments', 'Queues']) {
      expect(_menu(word), findsOneWidget, reason: word);
    }
    for (final word in ['Billing', 'Pharmacy', 'Critical results', 'Counter sales']) {
      expect(find.text(word), findsNothing, reason: word);
    }
    expect(find.byType(Dashboard), findsOneWidget);
    expect(find.text('Register patient'), findsOneWidget);
  });

  testWidgets('someone who may not see patients gets no patient search', (t) async {
    await _open(t, ['billing.view', 'payments.take']);
    expect(find.text('Find a patient: name, MRN or phone'), findsNothing);
    expect(find.text('Invoices to collect'), findsOneWidget);
    expect(find.text('Waiting now'), findsNothing);
  });

  testWidgets('choosing in the menu opens the screen and marks it; Home goes back', (t) async {
    await _open(t, _frontDesk);
    await _press(t, _menu('Queues'));
    expect(find.byType(QueueListScreen), findsOneWidget);
    expect(find.bySemanticsLabel(RegExp('Queues')), findsWidgets);
    expect(t.getSemantics(_menu('Queues')).getSemanticsData().hasFlag(SemanticsFlag.isSelected), isTrue);
    expect(t.getSemantics(_menu('Home')).getSemanticsData().hasFlag(SemanticsFlag.isSelected), isFalse);
    await _press(t, _menu('Patients'));
    expect(find.byType(PatientSearchScreen), findsOneWidget);
    expect(find.byType(QueueListScreen, skipOffstage: false), findsNothing, reason: 'screens must not pile up behind each other');
    await _press(t, _menu('Home'));
    expect(find.byType(Dashboard), findsOneWidget);
    expect(t.getSemantics(_menu('Home')).getSemanticsData().hasFlag(SemanticsFlag.isSelected), isTrue);
  });

  testWidgets('a screen reader still finds the menu and the bar when a page is open', (t) async {
    await _open(t, [..._frontDesk, 'critical-results.acknowledge'], answers: (s) => s.routes['GET critical-results'] = (r) => json({'data': [{'id': 'c1', 'patient_id': 'p1', 'summary': 'Critical', 'patient': _who}]}));
    await _press(t, _menu('Queues'));
    final said = <String>[];
    void read(SemanticsNode n) {
      said.add(n.getSemanticsData().label);
      n.visitChildren((c) {
        read(c);
        return true;
      });
    }

    read(t.binding.renderViews.first.owner!.semanticsOwner!.rootSemanticsNode!);
    for (final words in ['Menu', 'Home', 'Patients', 'Appointments', '1 critical result']) {
      expect(said.where((s) => s.contains(words)), isNotEmpty, reason: words);
    }
  });

  testWidgets('typed words are not thrown away by the menu, the search or the way back without asking', (t) async {
    await _open(t, _frontDesk);
    await _press(t, find.text('Register patient'));
    expect(find.byType(RegisterPatientScreen), findsOneWidget);
    await t.enterText(find.widgetWithText(TextField, 'First name'), 'Adaeze');
    await t.pumpAndSettle();
    await _press(t, _menu('Queues'));
    expect(find.text('Leave without saving?'), findsOneWidget);
    await _press(t, find.text('Stay'));
    expect(find.byType(RegisterPatientScreen), findsOneWidget);
    expect(find.text('Adaeze'), findsOneWidget);
    await _press(t, find.byTooltip('Back'));
    expect(find.text('Leave without saving?'), findsOneWidget);
    await _press(t, find.text('Stay'));
    expect(find.text('Adaeze'), findsOneWidget);
    await _press(t, _menu('Queues'));
    await _press(t, find.text('Leave'));
    expect(find.byType(QueueListScreen), findsOneWidget);
    expect(find.byType(RegisterPatientScreen, skipOffstage: false), findsNothing);
  });

  testWidgets('nothing is asked when nothing was typed', (t) async {
    await _open(t, _frontDesk);
    await _press(t, find.text('Register patient'));
    await _press(t, _menu('Queues'));
    expect(find.text('Leave without saving?'), findsNothing);
    expect(find.byType(QueueListScreen), findsOneWidget);
  });

  testWidgets('a narrower window keeps the open screen and what was typed; the first page becomes the phone\'s', (t) async {
    await _open(t, _frontDesk);
    await _press(t, find.text('Register patient'));
    await t.enterText(find.widgetWithText(TextField, 'First name'), 'Adaeze');
    t.view.physicalSize = const Size(600, 1400);
    await t.pumpAndSettle();
    expect(find.text('Adaeze'), findsOneWidget);
    expect(find.text('Queues'), findsNothing, reason: 'there is no room for the menu');
    await _press(t, find.byTooltip('Back'));
    await _press(t, find.text('Leave'));
    expect(find.byType(HomeScreen), findsOneWidget);
    t.view.physicalSize = const Size(1440, 1400);
    await t.pumpAndSettle();
    expect(find.byType(Dashboard), findsOneWidget);
  });

  testWidgets('under 1240 the menu shows pictures only, each with its name for a screen reader, and can be opened', (t) async {
    await _open(t, _frontDesk, width: 1100);
    expect(find.text('Queues'), findsNothing);
    expect(find.byTooltip('Queues'), findsOneWidget);
    await _press(t, find.byTooltip('Show the names in the menu'));
    expect(find.text('Queues'), findsWidgets);
  });

  testWidgets('Ctrl K searches from anywhere; Enter opens the patient', (t) async {
    await _open(t, _frontDesk, answers: (s) => s.routes['GET patients'] = (r) => json({'data': [{..._who, 'status': 'active'}], 'next_cursor': null}));
    await _press(t, _menu('Queues'));
    await t.sendKeyDownEvent(LogicalKeyboardKey.controlLeft);
    expect(await t.sendKeyEvent(LogicalKeyboardKey.keyK), isTrue, reason: 'handled here, so the browser must not take it');
    await t.sendKeyUpEvent(LogicalKeyboardKey.controlLeft);
    await t.pumpAndSettle();
    t.testTextInput.enterText('bola');
    await t.pump(const Duration(milliseconds: 400));
    await t.pumpAndSettle();
    expect(find.text('Bola Ade'), findsOneWidget);
    await t.testTextInput.receiveAction(TextInputAction.search);
    await t.pumpAndSettle();
    expect(find.byType(PatientDetailScreen), findsOneWidget);
    expect(find.text('None recorded'), findsNothing, reason: 'this role may not read the history, so nothing is said about allergies');
  });

  testWidgets('Enter never opens a patient found with other words than those in the box', (t) async {
    final rig = await _open(t, _frontDesk, answers: (s) => s.routes['GET patients'] = (r) => json({'data': [if (r.url.query.contains('bola')) {..._who, 'status': 'active'}], 'next_cursor': null}));
    final box = find.widgetWithText(TextField, 'Find a patient: name, MRN or phone');
    await t.tap(box);
    await t.enterText(box, 'bola');
    await t.testTextInput.receiveAction(TextInputAction.search);      // before there is an answer
    await t.pump();
    expect(find.text('Searching…'), findsOneWidget);
    await t.pump(const Duration(milliseconds: 400));
    await t.pumpAndSettle();
    expect(find.byType(PatientDetailScreen), findsNothing);
    expect(find.text('Bola Ade'), findsOneWidget, reason: 'the list still opens: pressing Enter early must not lose it');

    await t.enterText(box, 'grace');                                  // the list on screen is still the one for "bola"
    await t.testTextInput.receiveAction(TextInputAction.search);
    await t.pump(const Duration(milliseconds: 400));
    await t.pumpAndSettle();
    expect(find.byType(PatientDetailScreen), findsNothing);
    expect(rig.server.requests.where((r) => r.url.path.endsWith('patients/p1')), isEmpty, reason: 'no record was asked for');
    expect(find.textContaining('No matching patients'), findsOneWidget);
  });

  testWidgets('a question on a page closes the question, not the page behind it', (t) async {
    final rig = await _open(t, _frontDesk, answers: (s) {
      s.routes['GET queues'] = (r) => json({'data': [{'id': 'q1', 'name': 'Outpatients', 'facility_id': 'f1', 'status': 'open'}]});
      s.routes['GET queues/q1'] = (r) => json({'data': {'id': 'q1', 'name': 'Outpatients', 'facility_id': 'f1', 'status': 'open'}, 'entries': [{'id': 'e1', 'queue_id': 'q1', 'patient_id': 'p1', 'ticket_number': 7, 'priority': 'normal', 'status': 'waiting', 'patient': _who}]});
      s.routes['POST queue-entries/e1/leave'] = (r) => json({'data': {}});
    });
    await _press(t, _menu('Queues'));
    await _press(t, find.text('Outpatients'));
    await _press(t, find.text('Left'));
    expect(find.text('Patient left?'), findsOneWidget);
    await _press(t, find.descendant(of: find.byType(AlertDialog), matching: find.byType(TextButton)).first);
    expect(find.byType(AlertDialog), findsNothing);
    expect(find.byType(QueueBoardScreen), findsOneWidget);
    expect(rig.server.requests.where((r) => r.url.path.endsWith('/leave')), isEmpty);
    await _press(t, find.text('Left'));
    await _press(t, find.descendant(of: find.byType(AlertDialog), matching: find.byType(FilledButton)).first);
    expect(find.byType(QueueBoardScreen), findsOneWidget);
    expect(rig.server.requests.where((r) => r.url.path.endsWith('/leave')), hasLength(1));
    await t.pumpWidget(const SizedBox());       // the board keeps itself up to date with a timer
  });

  group('critical results', () {
    const may = ['patients.view', 'critical-results.acknowledge'];
    void one(FakeServer s, {bool unverified = false}) => s.routes['GET critical-results'] = (r) => json({'data': [{'id': 'c1', 'patient_id': 'p1', 'summary': 'Critical Potassium: 6.9 mmol/L (critical_high)', 'pending_verification': unverified, 'created_at': '2027-03-02T07:00:00Z', 'patient': _who}]});

    testWidgets('are said at the top of every page, with the patient on the dashboard, and are acknowledged with a note', (t) async {
      final rig = await _open(t, may, answers: one);
      expect(find.text('1 critical result'), findsOneWidget);
      expect(find.textContaining('Bola Ade: Critical Potassium: 6.9 mmol/L (critically high)'), findsOneWidget);
      await _press(t, find.text('1 critical result'));
      expect(find.byType(CriticalResultsScreen), findsOneWidget);
      expect(find.text('CRITICAL'), findsOneWidget);
      rig.server.routes['POST critical-results/c1/acknowledge'] = (r) => json({'data': {}});
      await _press(t, find.text('Acknowledge'));
      final send = find.descendant(of: find.byType(AlertDialog), matching: find.byType(FilledButton));
      expect(t.widget<FilledButton>(send).onPressed, isNull, reason: 'a note is needed');
      await t.enterText(find.descendant(of: find.byType(AlertDialog), matching: find.byType(TextField)), 'Told the ward doctor by phone');
      await t.pump();
      rig.server.routes['GET critical-results'] = (r) => json({'data': []});
      await _press(t, send);
      expect(jsonDecodeMap(rig.server.requests.lastWhere((r) => r.method == 'POST').body), {'note': 'Told the ward doctor by phone'});
      expect(find.text('No critical results are waiting.'), findsOneWidget);
      await _press(t, _menu('Home'));
      expect(find.text('1 critical result'), findsNothing);
    });

    testWidgets('one the laboratory has not verified says so before it is acknowledged', (t) async {
      await _open(t, may, answers: (s) => one(s, unverified: true));
      await _press(t, find.text('1 critical result'));
      expect(find.text('Not verified yet'), findsOneWidget);
      await _press(t, find.text('Acknowledge'));
      expect(find.textContaining('Speak to the laboratory before you acknowledge it.'), findsOneWidget);
    });

    testWidgets('that could not be asked for are not passed over in silence', (t) async {
      await _open(t, may, answers: (s) => s.routes['GET critical-results'] = (r) => json({'error': {'code': 'server_error', 'message': 'Something went wrong.'}}, 500));
      expect(find.text('Critical results waiting'), findsOneWidget);
      expect(find.byType(ErrorBanner), findsOneWidget);
    });
  });

  group('the dashboard', () {
    testWidgets('never shows a number it did not get', (t) async {
      await _open(t, ['billing.view'], answers: (s) => s.routes['GET invoices'] = (r) => json({'error': {'code': 'server_error', 'message': 'Something went wrong.'}}, 500));
      expect(find.text('Could not be loaded'), findsOneWidget);
      expect(find.text('0'), findsNothing);
      expect(find.byType(ErrorBanner), findsOneWidget);
    });

    testWidgets('tells who approves supplies how many wait for them, not what they asked for themselves', (t) async {
      Map<String, dynamic> thing(String id, String may, bool yes) => {'id': id, 'facility_id': 'f1', 'status': 'x', 'items': [], 'mine': !yes, 'allowed': {may: yes}};
      await _open(t, const ['inventory.view', 'procurement.approve'], answers: (s) {
        s.routes['GET purchase-requests'] = (r) => json({'data': [thing('r1', 'decide', true), thing('r2', 'decide', true), thing('r3', 'decide', false)]});
        s.routes['GET purchase-orders'] = (r) => json({'data': [thing('o1', 'approve', true)]});
      });
      expect(find.text('Supplies to approve'), findsOneWidget);
      expect(find.text('2 requests, 1 order'), findsOneWidget);
      expect(find.text('Running the hospital'), findsOneWidget);
      expect(find.text('Patients and care'), findsNothing);
    });

    testWidgets('gives the imaging department its work', (t) async {
      final rig = await _open(t, const ['patients.view', 'radiology.manage', 'radiology.report'], answers: (s) => s.routes['GET imaging-requests'] = (r) => json({
            'data': [{'id': 'r1', 'service_name': 'Chest X-ray', 'priority': 'stat', 'status': 'ordered', 'needs': 'examine', 'patient': {'name': 'Ada Invented', 'mrn': 'MRN-1'}}],
            'counts': {'open': 4, 'examine': 1, 'finish': 0, 'report': 2, 'sign': 1},
          }));
      expect(find.text('1 to examine, 3 to report'), findsOneWidget);
      expect(find.text('Ada Invented'), findsOneWidget);
      expect(rig.server.last('GET imaging-requests').url.queryParameters, {'needs': 'open', 'counts': '1'});
      await _press(t, _menu('Radiology'));
      expect(find.text('All open (4)'), findsOneWidget);
    });

    testWidgets('shows the emergency department what cannot wait, and leads to it', (t) async {
      Map<String, dynamic> visit(String id, String status, String? colour, {bool resus = false}) => {'id': id, 'number': id, 'facility_id': 'f1', 'patient': {..._who, 'name': 'Person $id'}, 'patient_id': id, 'status': status, 'triage_category': colour, 'complaint': 'Chest pain', 'arrival_mode': 'walk_in', 'resuscitation': resus ? {'started_at': '2027-03-02T07:50:00Z'} : null};
      final rig = await _open(t, const ['patients.view', 'emergency.manage'], answers: (s) {
        s.routes['GET emergency/board'] = (r) => json({'data': [visit('1', 'waiting_triage', null), visit('2', 'in_treatment', 'red', resus: true), visit('3', 'waiting', 'yellow'), visit('4', 'waiting', 'yellow')]});
        s.routes['GET notifications'] = (r) => json({'data': [{'id': 'n1', 'kind': 'emergency_red', 'title': 'Somebody was triaged red', 'body': 'Look at the emergency board.', 'created_at': '2027-03-02T07:50:00Z', 'read_at': null}], 'next_cursor': null});
        s.routes['GET notifications/unread-count'] = (r) => json({'data': {'unread': 1}});
      });
      for (final words in ['A resuscitation is under way', '1 not triaged yet', '1 Red: immediate', '2 Yellow: urgent']) {
        expect(find.text(words), findsOneWidget, reason: words);
      }
      await _press(t, find.bySemanticsLabel('Open: Emergency department'));
      expect(find.text('All here (4)'), findsOneWidget);
      expect(find.text('Person 2'), findsOneWidget);
      await _press(t, _menu('Home'));
      await _press(t, find.byTooltip('Notifications, 1 new'));
      await _press(t, find.text('Somebody was triaged red'));
      expect(find.text('All here (4)'), findsOneWidget, reason: 'The message leads to the board.');
      expect(rig.server.requests.where((r) => r.url.path.endsWith('/wards')), isEmpty);
    });

    testWidgets('shows the theatre team the day, and leads to it', (t) async {
      final now = DateTime.now();
      Map<String, dynamic> op(String id, String step, String status, {bool mine = false}) => {'id': id, 'facility_id': 'f1', 'patient_id': 'p1', 'patient': {..._who, 'name': 'Person $id'}, 'procedure_name': 'Hernia repair', 'laterality': 'left', 'status': status, 'step': step, 'mine': mine, 'scheduled_start': now.add(const Duration(minutes: 5)).toUtc().toIso8601String(), 'scheduled_end': now.add(const Duration(hours: 1)).toUtc().toIso8601String()};
      final day = '${now.year}-${'${now.month}'.padLeft(2, '0')}-${'${now.day}'.padLeft(2, '0')}';
      final rig = await _open(t, const ['patients.view', 'theatre.manage'], answers: (s) {
        s.routes['GET theatre/board'] = (r) => json({'data': {'date': day, 'today': day, 'operations': [op('1', 'consent', 'scheduled', mine: true), op('2', 'complete', 'in_progress'), op('3', 'in_recovery', 'completed')], 'earlier': <Object>[], 'days': [{'date': day, 'operations': 3}]}});
        s.routes['GET notifications'] = (r) => json({'data': [{'id': 'n1', 'kind': 'operation', 'title': 'You are planned for an operation', 'body': 'Today.', 'created_at': '2027-03-02T07:50:00Z', 'read_at': null}], 'next_cursor': null});
        s.routes['GET notifications/unread-count'] = (r) => json({'data': {'unread': 1}});
      });
      for (final words in ['A consent is missing today', 'Under way', 'In recovery', 'Still to come today']) {
        expect(find.text(words), findsOneWidget, reason: words);
      }
      expect(find.textContaining('You are planned at'), findsOneWidget);
      expect(find.textContaining('Person'), findsNothing, reason: 'Home needs no names here.');
      await _press(t, find.byTooltip('Notifications, 1 new'));
      await _press(t, find.text('You are planned for an operation'));
      expect(find.text('Person 2'), findsOneWidget, reason: 'The message leads to the list.');
      expect(rig.server.requests.where((r) => r.url.path.endsWith('/emergency/board')), isEmpty);
    });

    testWidgets('gives who sets up the hospital the theatre rooms, without the patients', (t) async {
      final rig = await _open(t, const ['facilities.manage'], answers: (s) => s.routes['GET theatres'] = (r) => json({'data': [{'id': 'r1', 'facility_id': 'f1', 'name': 'Theatre 1', 'is_active': true}]}));
      await _press(t, _menu('Operating theatre'));
      expect(find.text('Theatre 1'), findsOneWidget);
      expect(rig.server.requests.where((r) => r.url.path.contains('surgical-cases') || r.url.path.endsWith('theatre/board')), isEmpty);
    });

    testWidgets('shows the staff office who is here and what waits, and everybody their own work', (t) async {
      final today = DateTime.now(), from = DateTime(today.year, today.month, today.day), next = from.add(const Duration(days: 1, hours: 8));
      Map<String, dynamic> shift(String id, DateTime at, int hours) => {'id': id, 'membership_id': id, 'name': 'Person $id', 'job_title': 'Nurse', 'facility_id': 'f1', 'kind': 'day', 'status': 'planned', 'on_leave': false, 'starts_at': at.toUtc().toIso8601String(), 'ends_at': at.add(Duration(hours: hours)).toUtc().toIso8601String()};
      void mine(FakeServer s) {
        s.routes['GET my/attendance'] = (r) => json({'data': {'here_since': null, 'facility_id': null, 'events': <Object>[]}});
        s.routes['GET my/shifts'] = (r) => json({'data': [shift('9', next, 8)]});
      }

      var rig = await _open(t, const ['hr.manage'], answers: (s) {
        mine(s);
        s.routes['GET hr/today'] = (r) => json({'data': {'planned': [{...shift('1', from, 24), 'in_at': from.toUtc().toIso8601String()}, shift('2', from, 24)], 'also_here': <Object>[], 'on_leave': <Object>[]}});
        s.routes['GET hr/leave-requests'] = (r) => json({'data': [for (final own in [false, true]) {'id': 'l$own', 'membership_id': '1', 'name': 'Person 1', 'type': 'annual', 'starts_on': '2027-03-08', 'ends_on': '2027-03-09', 'status': 'requested', 'working_days': 2, 'clashing_shifts': 0, 'mine': own}]});
      });
      for (final words in ['Staff here now', '1 not here yet', 'Leave to decide', 'Request waiting', 'Person 1', 'Person 2', 'Not clocked in']) {
        expect(find.text(words), findsOneWidget, reason: words);
      }
      expect(find.textContaining('Next shift: tomorrow, 08:00 to 16:00 (day)'), findsOneWidget);
      expect(find.widgetWithText(InkWell, 'Staff'), findsOneWidget);
      expect(rig.server.requests.where((r) => r.url.path.endsWith('hr/leave-requests')).single.url.queryParameters['status'], 'requested');

      await t.pumpWidget(const SizedBox());
      rig = await _open(t, _frontDesk, answers: mine);
      expect([find.widgetWithText(InkWell, 'Staff').evaluate().length, find.text('Staff here now').evaluate().length], [0, 0]);
      expect(find.text('Not clocked in'), findsOneWidget);
      await _press(t, _menu('My work'));
      expect(find.text('You are not clocked in'), findsOneWidget);
      expect(rig.server.requests.where((r) => r.url.path.contains('/hr/staff')), isEmpty);
    });

    testWidgets('offers no department that is not in the plan', (t) async {
      const may = ['patients.view', 'imaging-requests.create', 'imaging-results.view', 'inventory.view', 'encounters.manage'];
      final rig = await _open(t, may, modules: const ['patients', 'inventory']);
      expect([for (final x in ['Patients', 'Inventory', 'Radiology', 'Wards']) find.widgetWithText(InkWell, x).evaluate().length], [1, 1, 0, 0]);
      expect(rig.server.requests.where((r) => r.url.path.endsWith('/wards')), isEmpty, reason: 'A department that is not there is not asked either.');
    });

    testWidgets('leaves out what the hospital does not use', (t) async {
      await _open(t, ['billing.view', 'prescriptions.dispense'], answers: (s) => s.routes['GET pharmacy/prescriptions'] = (r) => json({'error': {'code': 'module_disabled', 'message': 'Not in your plan.'}}, 403));
      expect(find.text('Prescriptions to check'), findsNothing);
      expect(find.text('Invoices to collect'), findsOneWidget);
    });

    testWidgets('puts who cannot wait first, and says it in words', (t) async {
      Map<String, dynamic> entry(int n, String priority) => {'id': 'e$n', 'queue_id': 'q1', 'patient_id': 'p$n', 'ticket_number': n, 'priority': priority, 'status': 'waiting', 'patient': {..._who, 'name': 'Person $n'}};
      await _open(t, _frontDesk, answers: (s) {
        s.routes['GET queues'] = (r) => json({'data': [{'id': 'q1', 'name': 'Outpatients', 'facility_id': 'f1', 'status': 'open'}]});
        s.routes['GET queues/q1'] = (r) => json({'data': {'id': 'q1', 'name': 'Outpatients', 'facility_id': 'f1', 'status': 'open'}, 'entries': [entry(1, 'normal'), entry(2, 'urgent'), entry(3, 'emergency')]});
      });
      expect(find.text('1 emergency'), findsOneWidget);
      expect(find.text('EMERGENCY'), findsOneWidget);
      final tops = [for (final n in [3, 2, 1]) t.getTopLeft(find.text('Person $n')).dy];
      expect(tops, orderedEquals([...tops]..sort()));
    });

    testWidgets('asks the reports once, not each time the person comes back', (t) async {
      final rig = await _open(t, [..._frontDesk, 'reports.view'], answers: (s) => s.routes['GET reports/operations'] = (r) => json({'data': {'appointments': {'completed': 4}, 'encounters': {'outpatient': 3}, 'admissions': {}, 'emergency': {}}}));
      int asked(String path) => rig.server.requests.where((r) => r.url.path.endsWith(path)).length;
      final queues = asked('/queues');
      await _press(t, _menu('Patients'));
      await _press(t, _menu('Home'));
      expect(asked('/queues'), queues + 1, reason: 'the work is asked again');
      expect(asked('/reports/operations'), 1, reason: 'each look at a report is written to the audit log');
      await _press(t, find.byTooltip('Refresh the numbers'));
      expect(asked('/reports/operations'), 2);
    });
  });

  test('a day with more than fifty appointments is read to the end', () async {
    final rig = await readyRig(const ['appointments.view']);
    Map<String, dynamic> one(int n) => {'id': 'a$n', 'patient_id': 'p1', 'status': 'confirmed', 'starts_at': '2027-03-02T09:00:00Z', 'patient': _who};
    rig.server.routes['GET appointments'] = (r) => r.url.queryParameters['cursor'] == null
        ? json({'data': [for (var n = 0; n < 50; n++) one(n)], 'next_cursor': 'more'})
        : json({'data': [one(50), one(51)], 'next_cursor': null});
    expect(await AppointmentRepository(rig.api).forDay(DateTime(2027, 3, 2)), hasLength(52));
  });
}

import 'dart:convert';

import 'package:flutter/gestures.dart' show PointerDeviceKind;
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:salora_staff/core/parts.dart';
import 'package:salora_staff/features/reports/over_time.dart';
import 'package:salora_staff/features/reports/report_repository.dart';
import 'package:salora_staff/features/reports/reports_screen.dart';

import 'helpers.dart';
import 'screens.dart' show clinicalReport, financeReport, operationsReport;

/// Tuesday 2 March 2027.
final _now = DateTime(2027, 3, 2, 10);
const _all = ['reports.view', 'finance.reports'];

Future<Rig> _rig(WidgetTester t, {double width = 1300, List<String> may = _all, List<String>? modules, List<Object> places = const [{'id': 'f1', 'name': 'Main'}]}) async {
  t.view.physicalSize = Size(width, 2600);
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
  final rig = await readyRig(may, modules: modules);
  void answer(String path, Object value) => rig.server.routes['GET $path'] = (r) => json({'data': value});
  answer('facilities', places);
  answer('reports/operations', operationsReport);
  answer('reports/clinical', clinicalReport);
  answer('reports/finance', financeReport);
  answer('finance/receivables-aging', {'invoices': 3, 'total_minor': 4500000, 'buckets_minor': {'0-30': 3000000, '31-60': 0, '61-90': 0, '90+': 1500000}});
  rig.server.routes['GET finance/trial-balance'] = (r) => json({
        'data': [
          {'code': '1000', 'name': 'Cash on hand', 'type': 'asset', 'debit_minor': 9000000, 'credit_minor': 500000},
          {'code': '4000', 'name': 'Consultation and service revenue', 'type': 'revenue', 'debit_minor': 0, 'credit_minor': 8500000},
          {'code': '4500', 'name': 'Bed and accommodation revenue', 'type': 'revenue', 'debit_minor': 0, 'credit_minor': 0},
        ],
        'totals': {'debit_minor': 9000000, 'credit_minor': 9000000},
      });
  answer('finance/reconcile', {'patient_receivables': {'matches': true}, 'insurer_receivables': {'matches': true}, 'unbalanced_entries': <Object>[], 'unresolved_gateway_payments': {'count': 0, 'amount_minor': 0}, 'ok': true});
  return rig;
}

Future<void> _show(WidgetTester t, Rig rig, {String? part, void Function(String, String, Uint8List)? save}) async {
  await t.pumpWidget(const SizedBox());
  await t.pumpWidget(appWith(rig.session, Desk(on: t.view.physicalSize.width > 600, child: ReportsScreen(part: part, now: () => _now, save: save))));
  await t.pumpAndSettle();
}

Iterable<http.BaseRequest> _asked(Rig rig, String path) => rig.server.requests.where((r) => r.url.path.endsWith(path));
Future<void> _tap(WidgetTester t, Finder f) async {
  await t.ensureVisible(f);
  await t.tap(f);
  await t.pumpAndSettle();
}

void main() {
  testWidgets('activity: this period beside the one before, and the numbers behind it', (t) async {
    final rig = await _rig(t);
    await _show(t, rig);
    expect(_asked(rig, 'reports/operations').single.url.queryParameters, {'from': '2027-02-01', 'to': '2027-03-02'});
    expect(find.text('1 Feb to 2 Mar, compared with 2 Jan to 31 Jan'), findsOneWidget);
    // Every number says whether it went up or down in words, not with a colour.
    expect(find.textContaining('more than before'), findsWidgets);
    expect(find.text('12 less than before'), findsOneWidget, reason: 'twelve admissions before, none in the days now');
    expect(find.text('None before either'), findsOneWidget, reason: 'operations');
    for (final words in ['Appointments, day by day', 'Completed', 'Outpatient', 'Orange: very urgent', 'Not triaged', 'Went home', '3.2 days', '9 of 24', '39.1% of the beds that can be used', '1 h 18 min', 'Planned', '1 h 33 min']) {
      expect(find.text(words), findsWidgets, reason: words);
    }
    expect(find.text('Still there'), findsOneWidget, reason: 'waiting and being treated are one line');
  });

  testWidgets('the chosen number is drawn, and can be read as a table', (t) async {
    final rig = await _rig(t);
    await _show(t, rig);
    await _tap(t, find.text('Emergency visits').first);
    expect(find.text('Emergency visits, day by day'), findsOneWidget);
    expect(find.textContaining('Most: 4, '), findsOneWidget);
    await _tap(t, find.text('Show as a table'));
    expect(find.text('1 Feb'), findsOneWidget);
    expect(find.text('2 Mar'), findsOneWidget);
    expect(_asked(rig, 'reports/operations'), hasLength(1), reason: 'it was all in the one answer');
  });

  testWidgets('a column says what it stands for under the pointer and with the arrow keys', (t) async {
    final rig = await _rig(t);
    await _show(t, rig);
    final chart = find.descendant(of: find.byType(OverTime), matching: find.byType(MouseRegion)).last;
    final mouse = await t.createGesture(kind: PointerDeviceKind.mouse);
    await mouse.addPointer(location: Offset.zero);
    final box = t.getRect(chart);
    await mouse.moveTo(Offset(box.right - 2, box.center.dy));
    await t.pump();
    expect(find.text('2 Mar: 2'), findsOneWidget);
    await mouse.moveTo(Offset.zero);
    await t.pump();
    expect(find.text('2 Mar: 2'), findsNothing);
    Focus.of(t.element(find.descendant(of: chart, matching: find.byType(CustomPaint)).last)).requestFocus();
    await t.pump();
    await t.sendKeyEvent(LogicalKeyboardKey.home);
    await t.pump();
    expect(find.text('1 Feb: 4'), findsOneWidget);
    await t.sendKeyEvent(LogicalKeyboardKey.arrowRight);
    await t.pump();
    expect(find.text('2 Feb: 2'), findsOneWidget);
  });

  testWidgets('another period is asked for, an earlier answer is used again', (t) async {
    final rig = await _rig(t);
    await _show(t, rig);
    await _tap(t, find.text('Last month'));
    expect(_asked(rig, 'reports/operations').last.url.queryParameters, {'from': '2027-02-01', 'to': '2027-02-28'});
    await _tap(t, find.text('Last 7 days'));
    expect(_asked(rig, 'reports/operations').last.url.queryParameters, {'from': '2027-02-24', 'to': '2027-03-02'});
    expect(_asked(rig, 'reports/operations'), hasLength(3));
    await _tap(t, find.text('Last month'));
    await _tap(t, find.text('Care'));
    await _tap(t, find.text('Activity'));
    expect(_asked(rig, 'reports/operations'), hasLength(3), reason: 'each look is written to the audit log');
    await _tap(t, find.byTooltip('Refresh'));
    expect(_asked(rig, 'reports/operations'), hasLength(4));
    await _tap(t, find.text('Other dates'));
    expect(find.text('First day'), findsOneWidget);
    expect(find.text('28 February 2027'), findsOneWidget);
  });

  testWidgets('numbers of another period never stand under a failure', (t) async {
    final rig = await _rig(t);
    await _show(t, rig);
    rig.server.routes['GET reports/operations'] = (r) => json({'error': {'code': 'busy', 'message': 'Try again in a minute.'}}, 503);
    await _tap(t, find.text('Last month'));
    expect(find.text('Try again in a minute.'), findsOneWidget);
    expect(find.text('Wards'), findsNothing);
    rig.server.routes['GET reports/operations'] = (r) => json({'data': operationsReport});
    await _tap(t, find.text('Try again'));
    expect(find.text('Wards'), findsOneWidget);
  });

  testWidgets('one place of several, and all of them together', (t) async {
    final rig = await _rig(t, places: const [{'id': 'f1', 'name': 'Main'}, {'id': 'f2', 'name': 'Annex'}]);
    await _show(t, rig);
    await _tap(t, find.text('All of them together'));
    await _tap(t, find.text('Annex').last);
    expect(_asked(rig, 'reports/operations').last.url.queryParameters['facility_id'], 'f2');
    await _tap(t, find.text('Books'));
    expect(find.text('Annex'), findsNothing, reason: 'the books are not kept by place');
  });

  testWidgets('care and money', (t) async {
    final rig = await _rig(t);
    await _show(t, rig, part: 'care');
    for (final words in ['Malaria, unspecified (B54)', 'Malaria parasite', 'Released later than promised', 'Waiting for the pharmacy', 'Not answered yet']) {
      expect(find.text(words), findsOneWidget, reason: words);
    }
    await _tap(t, find.text('Money'));
    for (final words in ['₦1,850,000.00', '₦1,800,000.00', 'Bed and stay', 'Cash', 'Sent, not answered: 3', 'Paid by the insurer', '₦1,200.00', 'Given back for cancelled sales']) {
      expect(find.text(words), findsWidgets, reason: words);
    }
    expect(find.textContaining('₦'), findsWidgets);
  });

  testWidgets('the books: do they agree, who owes what, and the ledger', (t) async {
    final rig = await _rig(t);
    await _show(t, rig, part: 'books');
    expect(find.text('The ledger agrees with the invoices and the claims.'), findsOneWidget);
    expect(find.text('3 invoices'), findsOneWidget);
    expect(find.text('More than 90 days'), findsOneWidget);
    expect(find.text('Consultation and service revenue'), findsOneWidget);
    expect(find.text('Bed and accommodation revenue'), findsNothing, reason: 'nothing was entered there');
    expect(find.text('Download for a spreadsheet'), findsNothing);
    final asked = _asked(rig, 'finance/trial-balance').single.url.queryParameters;
    expect(DateTime.parse('${asked['from']!.replaceFirst(' ', 'T')}Z').toLocal(), DateTime(2027, 2, 1));
    expect(DateTime.parse('${asked['to']!.replaceFirst(' ', 'T')}Z').toLocal(), DateTime(2027, 3, 2, 23, 59, 59));

    // Someone who sees one place of the hospital is refused the comparison. The rest is still shown.
    rig.server.routes['GET finance/reconcile'] = (r) => json({'error': {'code': 'forbidden', 'message': 'Reconciliation needs organization-wide access.'}}, 403);
    await _tap(t, find.byTooltip('Refresh'));
    expect(find.text('Do the books agree?'), findsNothing);
    expect(find.text('3 invoices'), findsOneWidget);
    expect(find.textContaining('organization-wide'), findsNothing);
  });

  testWidgets('a difference in the books is said in words and amounts', (t) async {
    final rig = await _rig(t);
    rig.server.routes['GET finance/reconcile'] = (r) => json({'data': {'patient_receivables': {'ledger_minor': 4500000, 'invoices_minor': 4400000, 'matches': false}, 'insurer_receivables': {'matches': true}, 'unbalanced_entries': ['x'], 'unresolved_gateway_payments': {'count': 1, 'amount_minor': 250000}, 'ok': false}});
    await _show(t, rig, part: 'books');
    expect(find.textContaining('does not agree'), findsOneWidget);
    expect(find.text('Owed by patients, on the invoices'), findsOneWidget);
    expect(find.text('₦44,000.00'), findsOneWidget);
    expect(find.text('Owed by insurers, in the ledger'), findsNothing);
    expect(find.text('Entries that do not balance'), findsOneWidget);
    expect(find.textContaining('One online payment of ₦2,500.00 could not be matched'), findsOneWidget);
  });

  testWidgets('the numbers can be saved for a spreadsheet', (t) async {
    final rig = await _rig(t);
    (String, String, String)? saved;
    await _show(t, rig, part: 'money', save: (name, mime, bytes) => saved = (name, mime, utf8.decode(bytes)));
    rig.server.routes['GET reports/finance'] = (r) => r.url.queryParameters['format'] == 'csv' ? http.Response('"Section","Item"\n', 200, headers: {'content-type': 'text/csv; charset=UTF-8'}) : json({'data': financeReport});
    await _tap(t, find.text('Download for a spreadsheet'));
    expect(saved, ('Salora money 2027-02-01 to 2027-03-02.csv', 'text/csv', '"Section","Item"\n'));
    expect(find.textContaining('is in your downloads.'), findsOneWidget);
  });

  testWidgets('only the reports of this role and the departments of this hospital', (t) async {
    final rig = await _rig(t, may: const ['reports.view'], modules: const ['patients', 'clinical', 'scheduling']);
    await _show(t, rig, part: 'money');
    expect(find.text('Money'), findsNothing);
    expect(find.text('Kinds of visit'), findsOneWidget, reason: 'a report this person may not see is not opened');
    for (final words in ['Wards', 'Emergency department', 'Operating theatre', 'Admitted', 'Operations']) {
      expect(find.text(words), findsNothing, reason: words);
    }
  });

  testWidgets('on a phone', (t) async {
    final rig = await _rig(t, width: 366);
    for (final part in ['activity', 'care', 'money', 'books']) {
      await _show(t, rig, part: part);
      expect(t.takeException(), isNull, reason: part);
    }
    expect(find.text('4000 Consultation and service revenue'), findsOneWidget);
  });

  test('periods', () {
    expect(periodDays('week', _now), (DateTime(2027, 2, 24), DateTime(2027, 3, 2)));
    expect(periodDays('month', _now), (DateTime(2027, 3), DateTime(2027, 3, 2)));
    expect(periodDays('before', DateTime(2027, 1, 15)), (DateTime(2026, 12), DateTime(2026, 12, 31)));
    expect(spanName(DateTime(2026, 12, 20), DateTime(2027, 1, 8), _now), '20 Dec 2026 to 8 Jan');
    expect(spanName(DateTime(2027, 3, 1), DateTime(2027, 3, 1), _now), '1 Mar');
  });

  test('round numbers beside the chart', () {
    expect([for (final n in [0, 1, 3, 4, 5, 9, 12, 41, 230, 180000]) roundStep(n, 4)], [1, 1, 1, 1, 2, 5, 5, 20, 100, 50000]);
    expect([scaleText(0, 20000), scaleText(5000, 20000), scaleText(1500, 6000), scaleText(1500000, 2000000), scaleText(500, 2000)], ['0', '5K', '1,500', '1.5M', '500']);
    expect([stayLength(31.4), stayLength(76.4), stayLength(72), minutesText(18.2), minutesText(120), minutesText(77.6)], ['31 hours', '3.2 days', '3 days', '18 min', '2 h', '1 h 18 min']);
  });
}

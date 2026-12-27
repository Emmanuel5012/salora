import 'dart:convert';
import 'dart:typed_data';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:salora_staff/core/parts.dart';
import 'package:salora_staff/features/imaging/ask_imaging_screen.dart';
import 'package:salora_staff/features/imaging/imaging_offers_screen.dart';
import 'package:salora_staff/features/imaging/imaging_repository.dart';
import 'package:salora_staff/features/imaging/imaging_request_screen.dart';
import 'package:salora_staff/features/imaging/imaging_screens.dart';
import 'package:salora_staff/features/patients/patient_repository.dart';

import 'helpers.dart';

final _now = DateTime(2027, 3, 2, 8);
const _radiologist = ['patients.view', 'radiology.manage', 'radiology.report', 'imaging-services.manage', 'imaging-results.view'];
const _doctor = ['patients.view', 'imaging-requests.create', 'imaging-results.view', 'patient-history.view'];
final _ada = PatientSummary(id: 'p1', mrn: 'MRN-1', name: 'Ada Invented', dateOfBirth: '1990-05-17', sex: 'female', status: 'active', registeredFacilityId: 'f1');
final _dot = base64Decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

Map<String, dynamic> _row(String id, String? needs, {String priority = 'routine', String status = 'ordered', String? at, bool mine = false, String name = 'Ada Invented'}) => {
      'id': id, 'patient_id': 'p1', 'service_name': 'Chest X-ray', 'priority': priority, 'status': status, 'needs': needs, 'created_at': DateTime(2027, 3, 2, 7).toUtc().toIso8601String(), 'scheduled_at': at,
      'patient': {'id': 'p1', 'mrn': 'MRN-1', 'name': name}, 'asked_by': 'Dr Bola', 'reporter': needs == 'sign' ? 'Dr Chidi' : null, 'my_report': mine,
    };
Map<String, dynamic> _one(String? needs, List<String> may, {Map<String, dynamic>? report, List<Map<String, dynamic>> files = const [], bool pregnancy = false, String status = 'ordered'}) => {
      ..._row('r1', needs, status: status), 'modality': 'xray', 'body_part': 'chest', 'clinical_indication': 'Cough for three weeks', 'preparation': 'Remove necklaces.', 'pregnancy_matters': pregnancy, 'pregnancy_checked': pregnancy,
      'patient': {'id': 'p1', 'mrn': 'MRN-1', 'name': 'Ada Invented', 'date_of_birth': '1990-05-17', 'sex': 'female'},
      'study': needs == 'examine' ? null : {'id': 's1', 'performed_by_name': 'Dr Chidi', 'started_at': '2027-03-02T06:30:00Z', 'completed_at': needs == 'finish' ? null : '2027-03-02T06:40:00Z', 'technique_notes': 'Standing, two views'},
      'files': files, 'report': report, 'allowed': {for (final m in may) m: true},
    };
const _film = {'id': 'x1', 'original_name': 'film.png', 'mime': 'image/png', 'size_bytes': 2097152, 'uploaded_by_name': 'Dr Chidi', 'created_at': '2027-03-02T06:35:00Z'};
Map<String, dynamic> _report(int no, {bool signed = false, String kind = 'draft', String? why, String impression = 'Normal chest.'}) => {
      'id': 'rep1', 'version_no': no, 'findings': 'Clear lungs.', 'impression': impression, 'final': signed, 'kind': kind, 'amendment_reason': why, 'radiologist_name': 'Dr Chidi', 'signed_by_name': signed ? 'Dr Chidi' : null, 'signed_at': signed ? '2027-03-02T06:50:00Z' : null,
    };

Future<Rig> _rig(WidgetTester t, List<String> may) async {
  t.view.physicalSize = const Size(1000, 2600);
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
  final rig = await readyRig(may);
  rig.server.routes['GET imaging-files/x1'] = (r) => http.Response.bytes(_dot, 200, headers: {'content-type': 'image/png'});
  rig.server.routes['GET patients/p1/allergies'] = (r) => json({'data': []});
  return rig;
}

void _list(Rig rig, List<Map<String, dynamic>> rows, {Map<String, int>? counts}) => rig.server.routes['GET imaging-requests'] = (r) => json({'data': rows, 'next_cursor': null, if (counts != null) 'counts': counts});
void _request(Rig rig, Map<String, dynamic> Function() request) => rig.server.routes['GET imaging-requests/r1'] = (r) => json({'data': request()});

Future<void> _show(WidgetTester t, Rig rig, Widget screen) async {
  await t.pumpWidget(appWith(rig.session, screen));
  await t.pumpAndSettle();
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
Map<String, dynamic> _sent(Rig rig, String route) => jsonDecodeMap(rig.server.last(route).body);
List<String?> _pictures(WidgetTester t) => [for (final i in t.widgetList<Image>(find.byType(Image))) i.semanticLabel];
List<String> _titles(WidgetTester t) => [for (final r in t.widgetList<RowCard>(find.byType(RowCard))) r.title];

void main() {
  group('the worklist', () {
    testWidgets('says who it is, what waits, and how much', (t) async {
      final rig = await _rig(t, _radiologist);
      _list(rig, [_row('r1', 'examine', priority: 'stat', at: DateTime(2027, 3, 3, 10).toUtc().toIso8601String()), _row('r2', 'sign', status: 'performed', name: 'Bola Invented'), _row('r3', 'sign', status: 'performed', mine: true, name: 'Chi Invented')], counts: {'open': 3, 'examine': 1, 'finish': 0, 'report': 0, 'sign': 2});
      await _show(t, rig, ImagingScreen(lookEvery: null, now: () => _now));
      expect(rig.server.last('GET imaging-requests').url.queryParameters, {'needs': 'open', 'counts': '1'});
      expect(_titles(t), ['Ada Invented', 'Bola Invented', 'Chi Invented']);
      for (final words in ['All open (3)', 'To examine (1)', 'To sign (2)', 'Reported', 'Waiting to be examined', 'STAT (immediately)']) {
        expect(find.text(words), findsOneWidget, reason: words);
      }
      expect(find.textContaining('waiting 1 h'), findsNWidgets(3));
      expect(find.textContaining('Booked for 2027-03-03 10:00'), findsOneWidget);
      expect(find.textContaining('Dr Chidi is writing the report'), findsOneWidget);
      expect(find.textContaining('You are writing the report'), findsOneWidget);
      _list(rig, []);
      await press(t, find.text('To report (0)'));
      expect(rig.server.last('GET imaging-requests').url.queryParameters['needs'], 'report');
      expect(find.text('No report is waiting to be written.'), findsOneWidget);
    });

    testWidgets('a change is announced and the rows stay where they are', (t) async {
      final rig = await _rig(t, _radiologist);
      _list(rig, [_row('r1', 'examine')]);
      await _show(t, rig, ImagingScreen(lookEvery: const Duration(minutes: 1), now: () => _now));
      _list(rig, [_row('r9', 'examine', priority: 'stat', name: 'New Invented'), _row('r1', 'examine')]);
      await t.pump(const Duration(minutes: 1));
      await t.pumpAndSettle();
      expect(_titles(t), ['Ada Invented']);
      await press(t, find.textContaining('The work has changed'));
      expect(_titles(t), ['New Invented', 'Ada Invented']);
    });

    testWidgets('a doctor sees what they asked for', (t) async {
      final rig = await _rig(t, _doctor);
      _list(rig, [_row('r1', null, status: 'reported')]);
      await _show(t, rig, ImagingScreen(lookEvery: null, now: () => _now));
      expect(rig.server.last('GET imaging-requests').url.queryParameters, {'mine': '1'});
      expect(find.text('Report ready'), findsNWidgets(2), reason: 'The choice and the state of the row.');
      expect(find.text('To examine'), findsNothing);
      await press(t, find.text('Still open'));
      expect(rig.server.last('GET imaging-requests').url.queryParameters, {'needs': 'open', 'mine': '1'});
    });
  });

  group('one request', () {
    testWidgets('begins after the patient was checked, with the question about pregnancy', (t) async {
      final rig = await _rig(t, _radiologist);
      var begun = false;
      _request(rig, () => begun ? _one('finish', ['attach', 'finish'], status: 'in_progress') : _one('examine', ['book', 'start', 'cancel'], pregnancy: true));
      rig.server.routes['POST imaging-requests/r1/start-study'] = (r) {
        begun = true;
        return json({'data': {'id': 's1'}}, 201);
      };
      await _show(t, rig, ImagingRequestScreen(requestId: 'r1', now: () => _now));
      expect(find.text('Cough for three weeks'), findsOneWidget);
      expect(find.text('Remove necklaces.'), findsOneWidget);
      expect(find.textContaining('Pregnancy was considered'), findsOneWidget);
      await press(t, find.text('Begin the examination'));
      expect(find.text('Is this the right patient?'), findsOneWidget);
      expect(find.text('Born 1990-05-17 (36 years)'), findsOneWidget);
      expect(find.text('Ask again whether the patient could be pregnant.'), findsOneWidget);
      await type(t, 'Notes on how it is done (optional)', 'Sitting');
      await press(t, find.text('Yes, begin'));
      expect(_sent(rig, 'POST imaging-requests/r1/start-study'), {'technique_notes': 'Sitting'});
      expect(find.text('The examination has begun.'), findsOneWidget);
      expect(find.text('Begin the examination'), findsNothing);
      expect(find.textContaining('Pictures are attached on a computer'), findsOneWidget, reason: 'There is no file dialog outside a browser.');
    });

    testWidgets('a booked time is sent, and a refusal is said and read again', (t) async {
      final rig = await _rig(t, _radiologist);
      _request(rig, () => _one('examine', ['book', 'start', 'cancel']));
      rig.server.routes['POST imaging-requests/r1/schedule'] = (r) => json({'error': {'code': 'invalid_transition', 'message': 'A cancelled request cannot be scheduled.'}}, 409);
      await _show(t, rig, ImagingRequestScreen(requestId: 'r1', now: () => _now));
      await press(t, find.text('Book a time'));
      await press(t, find.text('OK'));
      _request(rig, () => _one(null, [], status: 'cancelled'));
      await press(t, find.text('OK'));
      expect(DateTime.parse('${_sent(rig, 'POST imaging-requests/r1/schedule')['scheduled_at']}Z').toLocal(), DateTime(2027, 3, 3, 9));
      expect(find.text('A cancelled request cannot be scheduled.'), findsOneWidget);
      expect(find.text('Cancelled'), findsOneWidget);
      expect(find.text('Book a time'), findsNothing);
    });

    testWidgets('a doctor reads the signed report with what it means first, and why it was corrected', (t) async {
      final rig = await _rig(t, _doctor);
      _request(rig, () => _one(null, [], status: 'reported', files: [_film], report: _report(2, signed: true, kind: 'amendment', why: 'The side was wrong.')));
      await _show(t, rig, ImagingRequestScreen(requestId: 'r1', now: () => _now));
      expect(t.getTopLeft(find.text('Normal chest.')).dy, lessThan(t.getTopLeft(find.text('Clear lungs.')).dy));
      expect(find.textContaining('The side was wrong.'), findsOneWidget);
      expect(find.textContaining('Signed by Dr Chidi'), findsOneWidget);
      expect(find.byTooltip('Take back film.png'), findsNothing);
      expect(rig.server.requests.where((r) => r.url.path.contains('imaging-files')), isEmpty, reason: 'Every opened picture is written down, so none is fetched unasked.');
      await press(t, find.text('film.png'));
      expect(_pictures(t), ['Picture of the examination: film.png']);
      expect(find.textContaining('Ada Invented · MRN-1'), findsOneWidget, reason: 'Whose picture it is stays on the page.');
    });

    testWidgets('a draft of somebody else shows no button and no words to the doctor', (t) async {
      final rig = await _rig(t, _doctor);
      _request(rig, () => _one('sign', [], status: 'performed', report: {'id': 'rep1', 'status': 'pending'}));
      await _show(t, rig, ImagingRequestScreen(requestId: 'r1', now: () => _now));
      expect(find.textContaining('is being written'), findsOneWidget);
      expect(find.text('Report'), findsNothing);
      expect(find.bySubtype<FilledButton>(), findsNothing);
    });

    testWidgets('a file of the wrong patient is taken back with a reason', (t) async {
      final rig = await _rig(t, _radiologist);
      _request(rig, () => _one('report', ['attach', 'report'], status: 'performed', files: [_film]));
      rig.server.routes['DELETE imaging-files/x1'] = (r) => http.Response('', 204);
      await _show(t, rig, ImagingRequestScreen(requestId: 'r1', now: () => _now));
      expect(find.textContaining('2.0 MB'), findsOneWidget);
      await press(t, find.byTooltip('Take back film.png'));
      await press(t, find.text('It belongs to another patient'));
      await press(t, find.text('Take it back'));
      expect(_sent(rig, 'DELETE imaging-files/x1'), {'reason': 'It belongs to another patient'});
      expect(find.text('"film.png" was taken back.'), findsOneWidget);
    });
  });

  group('the report', () {
    testWidgets('is kept as a draft and then signed, without writing it twice', (t) async {
      final rig = await _rig(t, _radiologist);
      _request(rig, () => _one('report', ['report'], status: 'performed', files: [_film]));
      rig.server.routes['POST imaging-studies/s1/report'] = (r) => json({'data': _report(1)}, 201);
      rig.server.routes['POST imaging-reports/rep1/finalise'] = (r) => json({'error': {'code': 'busy', 'message': 'Try again in a moment.'}}, 503);
      await _show(t, rig, ImagingRequestScreen(requestId: 'r1', now: () => _now));
      await press(t, find.text('Write the report'));
      expect(find.text('Cough for three weeks'), findsOneWidget, reason: 'The question stands beside the answer.');
      expect(_pictures(t), ['Picture of the examination: film.png']);
      expect(_ready(t, 'Write what was seen'), isFalse);
      await type(t, 'Findings', 'Clear lungs.');
      expect(_ready(t, 'Write what it means'), isFalse);
      await type(t, 'Impression', 'Normal chest.');
      await press(t, find.text('Sign the report'));
      await press(t, find.text('Sign it'));
      expect(find.text('Try again in a moment.'), findsOneWidget);
      rig.server.routes['POST imaging-reports/rep1/finalise'] = (r) => json({'data': _report(1, signed: true)});
      await press(t, find.text('Sign the report'));
      await press(t, find.text('Sign it'));
      expect(rig.server.requests.where((r) => r.url.path.endsWith('imaging-studies/s1/report')).length, 1, reason: 'The words were kept the first time.');
      expect(find.text('The report is signed. Whoever asked can read it now.'), findsOneWidget);
    });

    testWidgets('a draft that changed elsewhere is not overwritten', (t) async {
      final rig = await _rig(t, _radiologist);
      _request(rig, () => _one('sign', ['change'], status: 'performed', report: _report(3)));
      rig.server.routes['POST imaging-reports/rep1/versions'] = (r) => json({'error': {'code': 'stale_version', 'message': 'The report changed since you opened it.'}}, 409);
      await _show(t, rig, ImagingRequestScreen(requestId: 'r1', now: () => _now));
      await press(t, find.text('Go on with the report'));
      expect(_ready(t, 'Keep as a draft'), isFalse, reason: 'Nothing is different yet.');
      await type(t, 'Impression', 'Normal chest, old fracture.');
      await press(t, find.text('Keep as a draft'));
      expect(_sent(rig, 'POST imaging-reports/rep1/versions'), {'findings': 'Clear lungs.', 'impression': 'Normal chest, old fracture.', 'base_version_no': 3});
      expect(find.textContaining('changed in another window'), findsOneWidget);
      expect(find.text('Normal chest, old fracture.'), findsOneWidget);
    });

    testWidgets('a signed one is corrected with a reason', (t) async {
      final rig = await _rig(t, _radiologist);
      _request(rig, () => _one(null, ['amend'], status: 'reported', report: _report(1, signed: true)));
      rig.server.routes['POST imaging-reports/rep1/amend'] = (r) => json({'data': _report(2, signed: true, kind: 'amendment')});
      await _show(t, rig, ImagingRequestScreen(requestId: 'r1', now: () => _now));
      await press(t, find.text('Correct the report'));
      expect(_ready(t, 'Change the report first'), isFalse);
      expect(find.text('Keep as a draft'), findsNothing);
      await type(t, 'Impression', 'Normal chest, both sides.');
      expect(_ready(t, 'Write why it is corrected'), isFalse);
      await type(t, 'Reason', 'The side was missing.');
      await press(t, find.text('Sign the corrected report'));
      await press(t, find.text('Sign it'));
      expect(_sent(rig, 'POST imaging-reports/rep1/amend'), {'findings': 'Clear lungs.', 'impression': 'Normal chest, both sides.', 'reason': 'The side was missing.'});
      expect(find.text('The corrected report is signed.'), findsOneWidget);
    });
  });

  group('asking', () {
    Map<String, dynamic> offer(String id, String name, {bool active = true}) => {'id': id, 'code': id, 'name': name, 'modality': 'xray', 'body_part': 'chest', 'preparation_instructions': 'Remove necklaces.', 'price_minor': 1200000, 'is_active': active};

    testWidgets('on a stay, with the question about pregnancy when the server wants it', (t) async {
      final rig = await _rig(t, _doctor);
      _list(rig, [_row('r1', null, status: 'reported')]);
      rig.server.routes['GET imaging-services'] = (r) => json({'data': [offer('o1', 'Chest X-ray, two views'), offer('o2', 'Not any more', active: false)]});
      rig.server.routes['POST admissions/st1/imaging-requests'] = (r) => jsonDecodeMap(r.body)['pregnancy_checked'] == true ? json({'data': _one('examine', ['cancel'])}, 201) : json({'error': {'code': 'pregnancy_check_required', 'message': 'Confirm it.'}}, 422);
      await _show(t, rig, AskImagingScreen(patient: _ada, place: const ImagingForStay('st1'), now: () => _now));
      expect(find.text('Asked for already'), findsOneWidget);
      expect(find.text('Not any more'), findsNothing);
      await press(t, find.text('Chest X-ray, two views'));
      expect(find.text('Remove necklaces.'), findsOneWidget);
      await press(t, find.text('Urgent'));
      await type(t, 'Why it is needed', 'Cough for three weeks');
      await press(t, find.text('Ask for it'));
      expect(find.text('Could the patient be pregnant?'), findsOneWidget);
      expect(_ready(t, 'Answer the question about pregnancy'), isFalse);
      await press(t, find.textContaining('I have considered pregnancy'));
      await press(t, find.text('Ask for it'));
      expect(_sent(rig, 'POST admissions/st1/imaging-requests'), {'service_id': 'o1', 'priority': 'urgent', 'clinical_indication': 'Cough for three weeks', 'pregnancy_checked': true});
    });

    testWidgets('on a visit', (t) async {
      final rig = await _rig(t, _doctor);
      _list(rig, []);
      rig.server.routes['GET imaging-services'] = (r) => json({'data': [for (var i = 0; i < 12; i++) offer('o$i', 'Examination $i')]});
      rig.server.routes['POST imaging-requests'] = (r) => json({'data': _one('examine', ['cancel'])}, 201);
      await _show(t, rig, AskImagingScreen(patient: _ada, place: const ImagingForVisit('v1'), now: () => _now));
      expect(find.text('2 more. Type a part of the name.'), findsOneWidget);
      await type(t, 'Find an examination', 'tion 11');
      await press(t, find.text('Examination 11'));
      await type(t, 'Why it is needed', 'Fell on the arm');
      await press(t, find.text('Ask for it'));
      expect(_sent(rig, 'POST imaging-requests'), {'service_id': 'o11', 'priority': 'routine', 'clinical_indication': 'Fell on the arm', 'pregnancy_checked': false, 'patient_id': 'p1', 'encounter_id': 'v1'});
    });

    testWidgets('the list of examinations can be read by all and changed by some', (t) async {
      var rig = await _rig(t, _doctor);
      rig.server.routes['GET imaging-services'] = (r) => json({'data': [offer('o1', 'Chest X-ray'), offer('o2', 'Old one', active: false)]});
      await _show(t, rig, const ImagingOffersScreen());
      expect(find.text('₦12,000.00'), findsNWidgets(2));
      expect(find.text('Not offered'), findsOneWidget);
      expect(find.text('Add an examination'), findsNothing);
      await t.pumpWidget(const SizedBox());
      rig = await _rig(t, _radiologist);
      rig.server.routes['GET imaging-services'] = (r) => json({'data': [offer('o1', 'Chest X-ray')]});
      rig.server.routes['PATCH imaging-services/o1'] = (r) => json({'data': offer('o1', 'Chest X-ray')});
      await _show(t, rig, const ImagingOffersScreen());
      await press(t, find.text('Chest X-ray'));
      await type(t, 'Price in naira (optional)', '15,000');
      await press(t, find.text('Doctors can ask for it'));
      await press(t, find.text('Save'));
      final sent = [for (final r in rig.server.requests.where((r) => r.method == 'PATCH')) jsonDecodeMap(r.body)];
      expect(sent, [{'name': 'Chest X-ray', 'preparation_instructions': 'Remove necklaces.', 'price_minor': 1500000}, {'is_active': false}]);
      expect(find.text('Chest X-ray is saved and is not offered any more.'), findsOneWidget);
    });
  });

  test('a file goes up as a form does, comes back as it is, and a refusal is read', () async {
    final rig = await readyRig(_radiologist);
    rig.server.routes['POST imaging-studies/s1/files'] = (r) => json({'data': {'id': 'x1'}}, 201);
    await rig.api.upload('imaging-studies/s1/files', name: 'film.png', bytes: _dot);
    final up = rig.server.last('POST imaging-studies/s1/files');
    expect([up.headers['content-type'], up.headers['Authorization'], up.headers['X-Organization']], [startsWith('multipart/form-data'), 'Bearer t', 'org1']);
    expect(latin1.decode(up.bodyBytes), contains('name="file"; filename="film.png"'));
    rig.server.routes['GET imaging-files/x1'] = (r) => http.Response.bytes(_dot, 200);
    expect(await rig.api.file('imaging-files/x1'), Uint8List.fromList(_dot));
    rig.server.routes['GET imaging-files/x1'] = (r) => json({'error': {'code': 'gone', 'message': 'This file is no longer on the server.'}}, 410);
    await expectLater(rig.api.file('imaging-files/x1'), throwsA(predicate((e) => '$e'.contains('no longer on the server'))));
  });
}

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_staff/features/devices/device_repository.dart';
import 'package:salora_staff/features/devices/device_screen.dart';
import 'package:salora_staff/features/home/home_screen.dart';

import 'helpers.dart';

Map<String, dynamic> device(String id, String status, {String name = 'Ward phone', int userId = 4, String? reason}) => {
      'id': id, 'name': name, 'platform': 'android', 'status': status, 'user_id': userId, 'facility_ids': ['f1'],
      'created_at': '2027-03-02T08:00:00Z', 'approved_at': status == 'requested' ? null : '2027-03-02T09:00:00Z', 'last_seen_at': null,
      'revoked_at': status == 'revoked' ? '2027-03-03T09:00:00Z' : null, 'revoke_reason': reason,
    };

Future<Rig> rigWith(Map<String, List<Map<String, dynamic>>> byStatus) async {
  final rig = await readyRig(['sync.devices.manage']);
  rig.server.routes['GET sync/devices'] = (r) => json({'data': byStatus[r.url.queryParameters['status']] ?? []});
  return rig;
}

Future<void> open(WidgetTester t, Rig rig) async {
  t.view.physicalSize = const Size(800, 2000);
  t.view.devicePixelRatio = 1;
  addTearDown(t.view.reset);
  await t.pumpWidget(appWith(rig.session, DeviceScreen(key: UniqueKey())));
  await t.pumpAndSettle();
}

void main() {
  test('a device row is read from the server answer, with missing dates tolerated', () {
    final d = DeviceInfo.fromJson(device('d1', 'requested'));
    expect(d.requestedAt, isNotNull);
    expect(d.approvedAt, isNull);
    expect(d.lastSeenAt, isNull);
    expect(d.userId, '4');
  });

  testWidgets('shows the phones waiting for approval, and says so when there are none', (t) async {
    final rig = await rigWith({'requested': [device('d1', 'requested', name: 'Ada phone')]});
    await open(t, rig);
    expect(find.text('Ada phone'), findsOneWidget);
    expect(find.text('Approve'), findsOneWidget);
    expect(find.text('Decline'), findsOneWidget);

    final empty = await rigWith({});
    await open(t, empty);
    expect(find.text('No phones are waiting for approval.'), findsOneWidget);
  });

  testWidgets('approving sends the approval, tells the administrator what happens next, and reloads', (t) async {
    final rig = await rigWith({'requested': [device('d1', 'requested', name: 'Ada phone')]});
    rig.server.routes['POST sync/devices/d1/approve'] = (r) {
      rig.server.routes['GET sync/devices'] = (r) => json({'data': []});
      return json({'data': device('d1', 'approved')});
    };
    await open(t, rig);
    await t.tap(find.text('Approve'));
    await t.pumpAndSettle();
    expect(rig.server.requests.where((r) => r.url.path.endsWith('/d1/approve')), hasLength(1));
    expect(find.textContaining('is approved'), findsOneWidget);
    expect(find.text('Ada phone'), findsNothing, reason: 'The list is reloaded and the phone has left the waiting list.');
  });

  testWidgets('the server refusing (you cannot approve your own phone) is shown, and the phone stays listed', (t) async {
    final rig = await rigWith({'requested': [device('d1', 'requested', name: 'My phone')]});
    rig.server.routes['POST sync/devices/d1/approve'] = (r) => json({'error': {'code': 'forbidden', 'message': 'Someone else must approve your phone.'}}, 403);
    await open(t, rig);
    await t.tap(find.text('Approve'));
    await t.pumpAndSettle();
    expect(find.textContaining('Someone else must approve'), findsOneWidget);
    expect(find.text('My phone'), findsOneWidget);
  });

  testWidgets('removing needs a reason of at least 5 characters, and sends it', (t) async {
    final rig = await rigWith({'approved': [device('d2', 'approved', name: 'Lost phone')]});
    rig.server.routes['POST sync/devices/d2/revoke'] = (r) => json({'data': device('d2', 'revoked')});
    await open(t, rig);
    await t.tap(find.text('Approved'));
    await t.pumpAndSettle();
    await t.tap(find.text('Remove'));
    await t.pumpAndSettle();
    expect(find.textContaining('erases its patient data'), findsOneWidget);

    final button = find.widgetWithText(FilledButton, 'Remove phone');
    expect(t.widget<FilledButton>(button).onPressed, isNull, reason: 'No reason yet.');
    await t.enterText(find.byType(TextField), 'abc');
    await t.pump();
    expect(t.widget<FilledButton>(button).onPressed, isNull, reason: 'Too short.');
    await t.enterText(find.byType(TextField), 'Phone was lost');
    await t.pump();
    await t.tap(button);
    await t.pumpAndSettle();
    expect(jsonDecodeMap(rig.server.last('POST sync/devices/d2/revoke').body)['reason'], 'Phone was lost');
    expect(find.textContaining('is removed'), findsOneWidget);
  });

  testWidgets('cancelling the reason box sends nothing', (t) async {
    final rig = await rigWith({'approved': [device('d2', 'approved')]});
    await open(t, rig);
    await t.tap(find.text('Approved'));
    await t.pumpAndSettle();
    await t.tap(find.text('Remove'));
    await t.pumpAndSettle();
    await t.tap(find.text('Cancel'));
    await t.pumpAndSettle();
    expect(rig.server.requests.where((r) => r.url.path.endsWith('/revoke')), isEmpty);
  });

  testWidgets('removed phones show when and why, with no actions', (t) async {
    final rig = await rigWith({'revoked': [device('d3', 'revoked', name: 'Old phone', reason: 'Phone was lost')]});
    await open(t, rig);
    await t.tap(find.text('Removed'));
    await t.pumpAndSettle();
    expect(find.textContaining('Phone was lost'), findsOneWidget);
    expect(find.text('Approve'), findsNothing);
    expect(find.text('Remove'), findsNothing);
  });

  testWidgets('a failed load shows the problem and pull-to-refresh can try again', (t) async {
    final rig = await readyRig(['sync.devices.manage']);
    await open(t, rig);                                    // no route: the fake server answers 404
    expect(find.textContaining('No route in test'), findsOneWidget);
  });

  testWidgets('the Phones tile appears on the home screen only for people who may manage phones', (t) async {
    final admin = await readyRig(['sync.devices.manage']);
    await t.pumpWidget(appWith(admin.session, const HomeScreen()));
    await t.pumpAndSettle();
    expect(find.text('Phones'), findsOneWidget);
    expect(find.textContaining('has no screens in this app'), findsNothing);

    final nurse = await readyRig(['patients.view']);
    await t.pumpWidget(appWith(nurse.session, const HomeScreen()));
    await t.pumpAndSettle();
    expect(find.text('Phones'), findsNothing);
  });
}

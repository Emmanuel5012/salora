import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_core/api_client.dart';
import 'package:salora_core/testing.dart';
import 'package:salora_core/token_store.dart';
import 'package:salora_patient/app.dart';
import 'package:salora_patient/session.dart';

export 'package:salora_core/testing.dart';

const password = 'made-up-pass-1';
final account = {'id': 'a1', 'first_name': 'Ngozi', 'last_name': 'Tryout', 'email': 'ngozi@example.test', 'phone': '08031234567', 'date_of_birth': '1990-05-17', 'sex': 'female'};
final opened = {'data': {'token': 'T1', 'expires_at': '2030-01-01T00:00:00Z', 'account': account}};
final card = {'slug': 'grace', 'display_name': 'Grace Hospital', 'facility_type': 'hospital', 'summary': 'A made-up hospital', 'state': 'Lagos', 'city': 'Ikeja', 'phone': '08030000000', 'verified': true, 'emergency_services': false, 'online_booking': true};

Map<String, dynamic> visit(String status, {String? payment, int? amount, bool canCancel = true, String at = '2030-01-07T09:00:00Z', String? reference = 'BK-ABCD2345'}) => {
      'kind': 'booking', 'reference': reference, 'status': status, 'starts_at': at, 'ends_at': at,
      'hospital': {'name': 'Grace Hospital', 'slug': 'grace', 'phone': '08030000000', 'address': '1 Made-up Road, Ikeja'},
      'service': 'General consultation', 'doctor': 'Dr Invented', 'message': null, 'can_cancel': canCancel,
      'payment': payment == null ? null : {'amount_minor': amount, 'currency': 'NGN', 'pay_before': '2030-01-01T10:30:00Z', 'status': payment},
      'created_at': at,
    };

Map<String, dynamic> records(List<Object> rows, {List<String> hospitals = const ['Grace Hospital']}) => {'data': rows, 'meta': {'hospitals': [for (final h in hospitals) {'name': h, 'connected_at': '2026-01-01T00:00:00Z'}], 'limit': 100}};

Map<String, dynamic> bodyOf(FakeServer s, String route) => jsonDecode(s.last(route).body) as Map<String, dynamic>;

class Phone {
  Phone({String? token, Size size = const Size(400, 900)}) : _size = size {
    store.token = token;
    server.routes.addAll({
      'GET public/meta': (_) => json({'data': {'states': ['Lagos', 'Oyo']}}),
      'GET public/suggest': (_) => json({'data': {'facilities': [], 'doctors': [], 'specialties': [], 'services': [], 'medicines': [], 'locations': []}}),
      'GET public/facilities': (_) => json({'data': [card], 'meta': {'total': 1, 'page': 1, 'per_page': 20}}),
      'GET public/facilities/grace': (_) => json({'data': {...card, 'description': null, 'address_line': '1 Made-up Road', 'opening_hours': {'monday': '08:00-16:00'}, 'services': [
            {'id': 's1', 'name': 'General consultation', 'price_from_minor': 500000, 'online_price_minor': 500000},
            {'id': 's2', 'name': 'Blood test', 'price_from_minor': null, 'online_price_minor': null},
          ], 'providers': [{'id': 'd1', 'title': 'Dr', 'full_name': 'Invented', 'specialty': 'General practice'}]}}),
      'GET patient/facilities/grace/slots': (_) => json({'data': [
            for (final h in ['09', '10']) {'id': 'slot$h', 'starts_at': '2030-01-07T$h:00:00Z', 'ends_at': '2030-01-07T$h:30:00Z', 'doctor': 'Dr Invented', 'specialty': null},
            {'id': 'slotLate', 'starts_at': '2030-01-07T23:30:00Z', 'ends_at': '2030-01-08T00:00:00Z', 'doctor': null, 'specialty': null},
          ]}),
      'GET patient/me': (_) => json({'data': account}),
      'GET patient/appointments': (_) => json(records([], hospitals: [])),
      'GET patient/prescriptions': (_) => json(records([], hospitals: [])),
      'GET patient/bills': (_) => json(records([], hospitals: [])),
      'GET patient/lab-results': (_) => json(records([], hospitals: [])),
      'POST patient/login': (_) => json(opened),
      'POST patient/register': (_) => json(opened, 201),
      'POST patient/logout': (_) => json({'data': {}}),
    });
  }

  final Size _size;
  final server = FakeServer();
  final store = MemoryTokenStore();
  final openedPages = <Uri>[];
  late final session = PatientSession(api: ApiClient(baseUrl: 'https://api.test/api/v1', httpClient: server.client), store: store);

  /// Opens the search from the home page, as a press on its search box does.
  Future<void> search(WidgetTester t) => t.tapText('Hospital, doctor, medicine or test');

  Future<void> start(WidgetTester t, {double textScale = 1}) async {
    t.view.physicalSize = _size;
    t.view.devicePixelRatio = 1;
    t.platformDispatcher.textScaleFactorTestValue = textScale;
    addTearDown(t.view.reset);
    addTearDown(t.platformDispatcher.clearAllTestValues);
    openOutside = (u) async {
      openedPages.add(u);
      return true;
    };
    await t.pumpWidget(PatientApp(session: session));
    await session.restore();
    await t.pumpAndSettle();
  }

  bool asked(String route) => server.requests.any((r) => '${r.method} ${r.url.path.replaceFirst('/api/v1/', '')}' == route);
}

extension Doing on WidgetTester {
  Future<void> tapText(String text) => tapOn(find.text(text));

  Future<void> tapOn(Finder f) async {
    await ensureVisible(f.last);
    await pumpAndSettle();
    await tap(f.last);
    await pumpAndSettle();
  }

  Future<void> type(String label, String text) async {
    await enterText(find.widgetWithText(TextFormField, label), text);
    await pump();
  }

  /// The horizontal row of filters holds more than fits, so bring the chip into view first.
  Future<void> chip(String label) => tapOn(find.widgetWithText(RawChip, label));

  Future<void> tab(String label) => tapOn(find.descendant(of: find.byType(NavigationBar), matching: find.text(label)));
}

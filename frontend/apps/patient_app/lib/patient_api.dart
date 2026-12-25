import 'package:salora_core/api_client.dart';

import 'models.dart';

/// Every request the screens make, apart from signing in and account settings (see PatientSession).
class PatientApi {
  PatientApi(this._api);

  final ApiClient _api;

  Future<({List<Facility> items, int total})> search({String text = '', String? state, int page = 1}) async {
    final r = await _api.get('public/facilities', query: {if (text.trim().isNotEmpty) 'q': text.trim(), if (state != null) 'state': state, 'page': '$page', 'per_page': '20'});
    return (items: listOf(r['data'], Facility.fromJson), total: (r['meta'] as Map?)?['total'] as int? ?? 0);
  }

  Future<List<String>> states() async => List<String>.from(data(await _api.get('public/meta'))['states'] as List);
  Future<Facility> facility(String slug) async => Facility.fromJson(data(await _api.get('public/facilities/$slug')));
  Future<List<Slot>> slots(String slug) async => listOf((await _api.get('patient/facilities/$slug/slots'))['data'], Slot.fromJson);

  Future<Visit> book(String slug, {required String slotId, required String serviceId, String note = ''}) async => Visit.fromJson(
      data(await _api.post('patient/facilities/$slug/bookings', body: {'slot_id': slotId, 'service_id': serviceId, if (note.trim().isNotEmpty) 'note': note.trim(), 'consent': true})));

  Future<Visit> booking(String ref) async => Visit.fromJson(data(await _api.get('patient/bookings/$ref')));
  Future<Visit> cancel(String ref) async => Visit.fromJson(data(await _api.post('patient/bookings/$ref/cancel')));
  Future<Uri> paymentPage(String ref) async => Uri.parse(data(await _api.post('patient/bookings/$ref/pay'))['checkout_url'] as String);

  /// Asks the server to check with the payment provider. What the payment page itself says is never trusted.
  Future<Visit> checkPayment(String ref) async => Visit.fromJson(data(await _api.post('patient/bookings/$ref/check-payment')));

  Future<({String code, String expiresAt})> connectCode() async {
    final d = data(await _api.post('patient/connect-code'));
    return (code: d['code'] as String, expiresAt: d['expires_at'] as String);
  }

  Future<Records<Visit>> visits() async => Records(await _api.get('patient/appointments'), Visit.fromJson);
  Future<Records<Prescription>> prescriptions() async => Records(await _api.get('patient/prescriptions'), Prescription.fromJson);
  Future<Records<Bill>> bills() async => Records(await _api.get('patient/bills'), Bill.fromJson);
  Future<Records<LabResult>> labResults() async => Records(await _api.get('patient/lab-results'), LabResult.fromJson);
}

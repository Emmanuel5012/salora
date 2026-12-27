import 'package:salora_core/api_client.dart';

import 'models.dart';

typedef Found<T> = ({List<T> items, int total});

/// Every request the screens make, apart from signing in and account settings (see PatientSession).
class PatientApi {
  PatientApi(this._api);

  final ApiClient _api;

  Future<Found<T>> _find<T>(String path, T Function(Json) make, {String text = '', String? state, int page = 1, Map<String, String> more = const {}}) async {
    final r = await _api.get('public/$path', query: {if (text.trim().isNotEmpty) 'q': text.trim(), if (state != null) 'state': state, ...more, 'page': '$page', 'per_page': '20'});
    return (items: listOf(r['data'], make), total: (r['meta'] as Map?)?['total'] as int? ?? 0);
  }

  /// [only]: any of bookable, verified, emergency.
  Future<Found<Facility>> search({String text = '', String? state, String? type, Set<String> only = const {}, int page = 1}) =>
      _find('facilities', Facility.fromJson, text: text, state: state, page: page, more: {if (type != null) 'type': type, for (final o in only) o: '1'});
  Future<Found<Hit<Doctor>>> doctors({String text = '', String? state, int page = 1}) =>
      _find('doctors', (j) => Hit(Doctor.fromJson(Json.from(j['doctor'] as Map)), j), text: text, state: state, page: page);
  Future<Found<Hit<Medicine>>> medicines({required String text, String? state, int page = 1}) => _find('medicines', (j) => Hit(Medicine.fromJson(j), j), text: text, state: state, page: page);
  Future<Found<Hit<Service>>> services({String text = '', String? state, String? category, int page = 1}) =>
      _find('services', (j) => Hit(Service.fromJson(Json.from(j['service'] as Map)), j), text: text, state: state, page: page, more: {if (category != null) 'category': category});

  /// Words to choose from while typing. Only what is already public.
  Future<List<Suggestion>> suggest(String text, {String? state}) async => suggestions(data(await _api.get('public/suggest', query: {'q': text.trim(), if (state != null) 'state': state})));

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

import '../../core/api_client.dart';

/// "₦1,234.50" from kobo.
String naira(Object? minor) {
  final k = minor is num ? minor.round() : int.tryParse('$minor') ?? 0;
  final neg = k < 0;
  final abs = k.abs();
  final whole = (abs ~/ 100).toString().replaceAllMapped(RegExp(r'\B(?=(\d{3})+(?!\d))'), (_) => ',');
  return '${neg ? '-' : ''}₦$whole.${(abs % 100).toString().padLeft(2, '0')}';
}

String humanise(String key) {
  final k = key.replaceAll(RegExp(r'_minor$'), '').replaceAll('_', ' ').trim();
  return k.isEmpty ? key : k[0].toUpperCase() + k.substring(1);
}

typedef Rec = Map<String, dynamic>;

/// What the staff app needs for the records added to the hospital system: referrals, prescription slips, counter sales, insurance claims and
/// pre-authorizations, and recording a death. Everything is read from, and written to, the same API the other screens use: the server decides what a person may see.
class RecordsRepository {
  RecordsRepository(this.api);

  final ApiClient api;

  List<Rec> _rows(Map<String, dynamic> res) => [for (final r in (res['data'] as List? ?? const [])) Map<String, dynamic>.from(r as Map)];

  Future<List<Rec>> referrals({String direction = 'outgoing'}) async => _rows(await api.get('referrals', query: {'direction': direction}));

  Future<Rec> referralLetter(String id) async => Map<String, dynamic>.from((await api.get('referrals/$id/letter'))['data'] as Map);

  Future<List<Rec>> prescriptionsFor(String patientId) async => _rows(await api.get('patients/$patientId/prescriptions'));

  Future<Rec> prescriptionSlip(String id) async => Map<String, dynamic>.from((await api.get('prescriptions/$id/document'))['data'] as Map);

  Future<List<Rec>> sales() async => _rows(await api.get('pharmacy/sales'));

  Future<Rec> saleReceipt(String id) async => Map<String, dynamic>.from((await api.get('pharmacy/sales/$id/receipt'))['data'] as Map);

  Future<List<Rec>> claims({String? status}) async => _rows(await api.get('claims', query: {if (status != null) 'status': status}));

  Future<Rec> claimForm(String id) async => Map<String, dynamic>.from((await api.get('claims/$id/form'))['data'] as Map);

  Future<List<Rec>> preAuthorizations() async => _rows(await api.get('pre-authorizations'));

  Future<Rec?> death(String patientId) async {
    try {
      final d = (await api.get('patients/$patientId/death'))['data'];
      return d is Map ? Map<String, dynamic>.from(d) : null;
    } on ApiException catch (e) {
      if (e.status == 404) return null;
      rethrow;
    }
  }

  /// Records a death. The server closes open visits and appointments and refuses a time in the future or before birth.
  Future<Rec> recordDeath({required String patientId, required String facilityId, required DateTime diedAt, required String place, String? cause}) async =>
      Map<String, dynamic>.from((await api.post('patients/$patientId/death', body: {'facility_id': facilityId, 'died_at': diedAt.toUtc().toIso8601String(), 'place': place, if (cause != null && cause.trim().isNotEmpty) 'cause_of_death': cause.trim()}))['data'] as Map);
}

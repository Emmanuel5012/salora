import '../../core/api_client.dart';

class PatientSummary {
  PatientSummary({required this.id, required this.mrn, required this.name, required this.dateOfBirth, required this.sex, required this.status, this.registeredFacilityId});

  factory PatientSummary.fromJson(Map<String, dynamic> j) => PatientSummary(
        id: j['id'] as String,
        mrn: (j['mrn'] ?? '') as String,
        name: (j['name'] ?? '') as String,
        dateOfBirth: (j['date_of_birth'] ?? '') as String,
        sex: (j['sex'] ?? '') as String,
        status: (j['status'] ?? '') as String,
        registeredFacilityId: j['registered_facility_id'] as String?,
      );

  final String id;
  final String? registeredFacilityId;
  final String mrn;
  final String name;
  final String dateOfBirth;
  final String sex;
  final String status;

  /// Whole years as of [today], or null when the date cannot be read.
  int? ageOn(DateTime today) {
    final d = DateTime.tryParse(dateOfBirth);
    if (d == null) return null;
    var age = today.year - d.year;
    if (today.month < d.month || (today.month == d.month && today.day < d.day)) age--;
    return age < 0 ? null : age;
  }
}

class PatientDetail {
  PatientDetail({required this.summary, required this.bloodGroup, required this.phones, required this.identifiers});

  factory PatientDetail.fromJson(Map<String, dynamic> j) => PatientDetail(
        summary: PatientSummary.fromJson(j),
        bloodGroup: j['blood_group'] as String?,
        phones: [
          for (final c in (j['contacts'] as List? ?? const []).cast<Map<String, dynamic>>())
            if (c['phone'] != null) '${c['kind'] ?? 'contact'}: ${c['phone']}',
        ],
        identifiers: [
          for (final i in (j['identifiers'] as List? ?? const []).cast<Map<String, dynamic>>()) '${i['type']}: ${i['value']}',
        ],
      );

  final PatientSummary summary;
  final String? bloodGroup;
  final List<String> phones;
  final List<String> identifiers;
}

class Allergy {
  Allergy({required this.allergen, required this.severity});

  final String allergen;
  final String severity;
}

class PatientRepository {
  PatientRepository(this.api);

  final ApiClient api;

  Future<List<PatientSummary>> search(String query) async {
    final res = await api.get('patients', query: {'q': query.trim()});
    return (res['data'] as List).cast<Map<String, dynamic>>().map(PatientSummary.fromJson).toList();
  }

  Future<PatientDetail> detail(String id) async {
    final res = await api.get('patients/$id');
    return PatientDetail.fromJson(res['data'] as Map<String, dynamic>);
  }

  /// Needs the history permission; callers only ask when the person holds it.
  Future<List<Allergy>> allergies(String id) async {
    final res = await api.get('patients/$id/medical-history');
    return ((res['data'] as Map<String, dynamic>)['allergies'] as List? ?? const [])
        .cast<Map<String, dynamic>>()
        .where((a) => (a['status'] ?? 'active') == 'active')
        .map((a) => Allergy(allergen: (a['allergen'] ?? '') as String, severity: (a['severity'] ?? '') as String))
        .toList();
  }
}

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
  /// Registers a new patient. When the server finds someone similar it throws [PossibleDuplicates]; the caller shows them and may resubmit
  /// with [confirmNotDuplicate] only for a possible (not blocking) match, after a person has looked.
  Future<PatientSummary> register({
    required String facilityId,
    required String firstName,
    String? middleName,
    required String lastName,
    required String dateOfBirth,
    required String sex,
    String? phone,
    String? email,
    bool confirmNotDuplicate = false,
  }) async {
    String? clean(String? v) => v == null || v.trim().isEmpty ? null : v.trim();
    try {
      final res = await api.post('patients', body: {
        'first_name': firstName.trim(),
        if (clean(middleName) != null) 'middle_name': clean(middleName),
        'last_name': lastName.trim(),
        'date_of_birth': dateOfBirth.trim(),
        'sex': sex,
        if (clean(phone) != null) 'phone': clean(phone),
        if (clean(email) != null) 'email': clean(email),
        'registered_facility_id': facilityId,
        if (confirmNotDuplicate) 'confirm_not_duplicate': true,
      });
      final d = Map<String, dynamic>.from(res['data'] as Map);
      d['name'] ??= '${d['first_name'] ?? ''} ${d['last_name'] ?? ''}'.replaceAll(RegExp(r'\s+'), ' ').trim();
      return PatientSummary.fromJson(d);
    } on ApiException catch (e) {
      if (e.code == 'possible_duplicates' || e.code == 'patient_already_exists') {
        throw PossibleDuplicates(
          [for (final c in (e.details?['candidates'] as List? ?? const [])) DuplicateCandidate.fromJson(Map<String, dynamic>.from(c as Map))],
          blocking: e.code == 'patient_already_exists',
        );
      }
      rethrow;
    }
  }
}

/// A patient the server thinks may be the one being registered.
class DuplicateCandidate {
  DuplicateCandidate({required this.patientId, required this.mrn, required this.name, required this.dateOfBirth, required this.reasons});

  factory DuplicateCandidate.fromJson(Map<String, dynamic> j) => DuplicateCandidate(
        patientId: (j['patient_id'] ?? '') as String,
        mrn: (j['mrn'] ?? '') as String,
        name: (j['name'] ?? '') as String,
        dateOfBirth: (j['date_of_birth'] ?? '') as String,
        reasons: [for (final r in (j['reasons'] as List? ?? const [])) '$r'],
      );

  final String patientId;
  final String mrn;
  final String name;
  final String dateOfBirth;
  final List<String> reasons;
}

/// Registration found someone who looks like the same person. [blocking]: the identifier matches exactly, so the existing record must be used.
class PossibleDuplicates implements Exception {
  PossibleDuplicates(this.candidates, {required this.blocking});

  final List<DuplicateCandidate> candidates;
  final bool blocking;
}

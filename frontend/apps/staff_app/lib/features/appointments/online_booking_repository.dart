import '../../core/api_client.dart';
import '../../core/session.dart';

/// Who may say yes or no to an online booking. A doctor sees it, and reception answers.
bool answersBookings(Session s) => s.can('appointments.manage') || s.can('marketplace.manage');

/// Who may say which patient record a booking belongs to. That is what turns it into an appointment.
bool matchesBookings(Session s) => s.can('appointments.manage') && s.can('patients.view');

/// A time that somebody picked on the website or in the patient app, and that is not an appointment yet.
class OnlineBooking {
  OnlineBooking({required this.id, required this.reference, required this.status, required this.startsAt, this.name = '', this.service = '', this.note = '', this.phone = '', this.born = '', this.sex = '', this.askedAt, this.priceMinor, this.paid = false});

  factory OnlineBooking.fromJson(Map<String, dynamic> j) => OnlineBooking(
        id: _text(j['id']),
        reference: _text(j['reference']),
        status: _text(j['status']),
        startsAt: DateTime.parse(j['starts_at'] as String).toLocal(),
        name: _text(j['name']),
        service: _text(j['service']),
        note: _text(j['note']),
        phone: _text(j['phone']),
        born: _text(j['date_of_birth']),
        sex: _text(j['sex']),
        askedAt: DateTime.tryParse(_text(j['created_at']))?.toLocal(),
        priceMinor: (j['price_minor'] as num?)?.toInt(),
        paid: j['paid'] == true,
      );

  /// unpaid (the time is kept while the person pays) | new (nobody has answered) | confirmed (the patient record is still to be chosen)
  final String status;
  final String id, reference, name, service, note, phone, born, sex;
  final DateTime startsAt;
  final DateTime? askedAt;
  final int? priceMinor;
  final bool paid;

  bool get toAnswer => status == 'new';
  bool get toMatch => status == 'confirmed';
  String get who => name.isEmpty ? 'Online booking' : name;

  OnlineBooking confirmed() =>
      OnlineBooking(id: id, reference: reference, status: 'confirmed', startsAt: startsAt, name: name, service: service, note: note, phone: phone, born: born, sex: sex, askedAt: askedAt, priceMinor: priceMinor, paid: paid);
}

/// A patient record that may be the person who booked.
class PatientMatch {
  PatientMatch.fromJson(Map<String, dynamic> j)
      : id = _text(j['patient_id']),
        mrn = _text(j['mrn']),
        name = _text(j['name']),
        born = _text(j['date_of_birth']),
        reasons = [for (final r in (j['reasons'] as List? ?? const [])) '$r'.replaceAll('_', ' ')];

  final String id, mrn, name, born;
  final List<String> reasons;
}

class OnlineBookingRepository {
  OnlineBookingRepository(this.api);

  final ApiClient api;

  /// Every online booking that is not an appointment yet, the soonest first.
  Future<List<OnlineBooking>> open() async {
    try {
      return [for (final b in ((await api.get('appointments/online'))['data'] as List? ?? const [])) OnlineBooking.fromJson(Map<String, dynamic>.from(b as Map))];
    } on ApiException catch (e) {
      if (e.isNotFound) return const [];          // a server that does not have this yet
      rethrow;
    }
  }

  Future<void> confirm(String id) async => api.post('marketplace/booking-requests/$id/decision', body: {'decision': 'confirm'});

  /// Also calls off one that was confirmed. [why] is shown to the patient.
  Future<void> decline(String id, String why) async => api.post('marketplace/booking-requests/$id/decision', body: {'decision': 'decline', 'note': why.trim()});

  /// Each look is written to the hospital's audit log, so it is asked for one booking at a time.
  Future<List<PatientMatch>> matches(String id) async =>
      [for (final m in ((await api.get('marketplace/booking-requests/$id/patient-matches'))['data'] as List? ?? const [])) PatientMatch.fromJson(Map<String, dynamic>.from(m as Map))];

  Future<void> attach(String id, {String? patientId, String? mrn}) async => api.post('marketplace/booking-requests/$id/patient', body: {if (patientId != null) 'patient_id': patientId, if (mrn != null) 'mrn': mrn.trim()});

  /// Registers the person from what they typed when they made their account. [different]: staff looked at the similar records, and it is none of them.
  Future<void> register(String id, {bool different = false}) async => api.post('marketplace/booking-requests/$id/patient', body: {'register_new': true, if (different) 'confirm_not_duplicate': true});
}

String _text(Object? v) => v == null ? '' : '$v';

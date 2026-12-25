// What the API returns to a patient (documentation/API_DOCUMENTATION.md, "Patient accounts"). The website has the same shapes in patient-types.ts.

typedef Json = Map<String, dynamic>;

Json data(Json response) => Json.from(response['data'] as Map);

List<T> listOf<T>(Object? raw, T Function(Json) make) => [for (final x in (raw as List? ?? const [])) make(Json.from(x as Map))];

class Account {
  Account.fromJson(Json j)
      : firstName = j['first_name'] as String,
        lastName = j['last_name'] as String,
        email = j['email'] as String,
        phone = j['phone'] as String,
        dateOfBirth = j['date_of_birth'] as String;

  final String firstName, lastName, email, phone, dateOfBirth;
}

class Facility {
  Facility.fromJson(Json j)
      : slug = j['slug'] as String,
        name = j['display_name'] as String,
        type = (j['facility_type'] ?? '') as String,
        summary = j['summary'] as String?,
        description = j['description'] as String?,
        address = j['address_line'] as String?,
        city = (j['city'] ?? '') as String,
        state = (j['state'] ?? '') as String,
        phone = j['phone'] as String?,
        verified = j['verified'] == true,
        emergency = j['emergency_services'] == true,
        onlineBooking = j['online_booking'] == true,
        hours = [for (final e in (j['opening_hours'] is Map ? j['opening_hours'] as Map : const {}).entries) if (e.value != null) '${sentence('${e.key}')}: ${e.value}'],
        services = listOf(j['services'], Service.fromJson),
        doctors = listOf(j['providers'], Doctor.fromJson);

  final String slug, name, type, city, state;
  final String? summary, description, address, phone;
  final bool verified, emergency, onlineBooking;
  final List<String> hours;
  final List<Service> services;
  final List<Doctor> doctors;

  String get place => [city, state].where((x) => x.isNotEmpty).join(', ');
}

class Service {
  Service.fromJson(Json j)
      : id = j['id'] as String,
        name = j['name'] as String,
        priceFrom = j['price_from_minor'] as int?,
        onlinePrice = j['online_price_minor'] as int?;

  final String id, name;

  /// [onlinePrice] is the exact amount to pay when booking; without it people pay at the hospital.
  final int? priceFrom, onlinePrice;
}

class Doctor {
  Doctor.fromJson(Json j)
      : name = [j['title'], j['full_name']].whereType<String>().join(' '),
        specialty = j['specialty'] as String?;

  final String name;
  final String? specialty;
}

class Slot {
  Slot.fromJson(Json j)
      : id = j['id'] as String,
        startsAt = j['starts_at'] as String,
        doctor = j['doctor'] as String?;

  final String id, startsAt;
  final String? doctor;
}

/// A booking made online, or an appointment the hospital made.
class Visit {
  Visit.fromJson(Json j)
      : reference = j['reference'] as String?,
        status = j['status'] as String,
        startsAt = j['starts_at'] as String?,
        hospital = Json.from(j['hospital'] as Map)['name'] as String? ?? 'Hospital',
        hospitalPhone = Json.from(j['hospital'] as Map)['phone'] as String?,
        address = (Json.from(j['hospital'] as Map)['address'] ?? '') as String,
        service = j['service'] as String?,
        doctor = j['doctor'] as String?,
        message = j['message'] as String?,
        canCancel = j['can_cancel'] == true,
        paymentStatus = (j['payment'] as Map?)?['status'] as String?,
        amount = (j['payment'] as Map?)?['amount_minor'] as int?,
        payBefore = (j['payment'] as Map?)?['pay_before'] as String?;

  final String status, hospital, address;
  final String? reference, startsAt, hospitalPhone, service, doctor, message, paymentStatus, payBefore;
  final int? amount;
  final bool canCancel;

  bool get mustPay => status == 'unpaid' && paymentStatus == 'unpaid' && amount != null;
}

class Prescription {
  Prescription.fromJson(Json j)
      : number = j['number'] as String,
        status = j['status'] as String,
        hospital = j['hospital'] as String?,
        by = j['prescribed_by'] as String?,
        date = j['date'] as String,
        validUntil = j['valid_until'] as String?,
        items = listOf(j['items'], (i) => (
              medicine: i['medicine'] as String,
              how: [i['dose'], i['route'], i['frequency'], if (i['duration_days'] != null) 'for ${i['duration_days']} ${i['duration_days'] == 1 ? 'day' : 'days'}'].where((x) => x != null && '$x'.isNotEmpty).join(', '),
              instructions: i['instructions'] as String?,
            ));

  final String number, status, date;
  final String? hospital, by, validUntil;
  final List<({String medicine, String how, String? instructions})> items;
}

class Bill {
  Bill.fromJson(Json j)
      : number = j['number'] as String,
        hospital = j['hospital'] as String?,
        date = j['date'] as String,
        total = j['total_minor'] as int,
        credited = j['credited_minor'] as int,
        insurer = j['insurer_minor'] as int,
        paid = j['paid_minor'] as int,
        balance = j['balance_minor'] as int,
        items = listOf(j['items'], (i) => (description: i['description'] as String, total: i['total_minor'] as int));

  final String number, date;
  final String? hospital;
  final int total, credited, insurer, paid, balance;
  final List<({String description, int total})> items;
}

class LabResult {
  LabResult.fromJson(Json j)
      : number = j['number'] as String,
        test = j['test'] as String,
        hospital = j['hospital'] as String?,
        releasedAt = j['released_at'] as String,
        message = j['message'] as String?,
        culture = j['culture'] is Map ? [(j['culture'] as Map)['growth'], ...((j['culture'] as Map)['organisms'] as List? ?? const [])].whereType<String>().toList() : const [],
        rows = listOf(j['results'], (r) => (
              name: r['name'] as String,
              value: ['${r['value'] ?? ''}', if (r['unit'] != null) r['unit']].join(' '),
              usual: r['usual_range'] as String?,
              outside: r['outside_range'] == true,
            ));

  final String number, test, releasedAt;
  final String? hospital, message;
  final List<String> culture;
  final List<({String name, String value, String? usual, bool outside})> rows;
}

/// One of the four lists: what was found, and which hospitals are connected (none means the lists stay empty until one is).
class Records<T> {
  Records(Json response, T Function(Json) make)
      : items = listOf(response['data'], make),
        hospitals = [for (final h in ((response['meta'] as Map?)?['hospitals'] as List? ?? const [])) (h as Map)['name'] as String],
        limit = (response['meta'] as Map?)?['limit'] as int? ?? 100;

  final List<T> items;
  final List<String> hospitals;
  final int limit;
}

/// "general_hospital" -> "General hospital".
String sentence(String code) {
  final s = code.replaceAll('_', ' ').trim();
  return s.isEmpty ? s : s[0].toUpperCase() + s.substring(1);
}

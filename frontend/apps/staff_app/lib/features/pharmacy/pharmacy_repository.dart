import '../../core/api_client.dart';

class PrescriptionRow {
  PrescriptionRow({required this.id, required this.status, required this.itemCount, this.patientName, this.mrn, this.createdAt});

  factory PrescriptionRow.fromJson(Map<String, dynamic> j) {
    final p = j['patient'] is Map ? Map<String, dynamic>.from(j['patient'] as Map) : null;
    return PrescriptionRow(
      id: j['id'] as String,
      status: (j['status'] ?? '') as String,
      itemCount: (j['item_count'] as num?)?.toInt() ?? 0,
      patientName: p?['name'] as String?,
      mrn: p?['mrn'] as String?,
      createdAt: DateTime.tryParse('${j['created_at'] ?? ''}')?.toLocal(),
    );
  }

  final String id;
  final String status;          // issued (waiting for a pharmacist's check) | verified (ready to dispense)
  final int itemCount;
  final String? patientName;
  final String? mrn;
  final DateTime? createdAt;
}

class RxWarning {
  RxWarning({required this.type, required this.severity, required this.detail, required this.needsOverride, required this.needsAcknowledgement});

  factory RxWarning.fromJson(Map<String, dynamic> j) => RxWarning(
        type: (j['type'] ?? '') as String,
        severity: (j['severity'] ?? '') as String,
        detail: (j['detail'] ?? '') as String,
        needsOverride: j['needs_override'] == true,
        needsAcknowledgement: j['needs_acknowledgement'] == true,
      );

  final String type;            // allergy | interaction | unmapped_medication
  final String severity;
  final String detail;
  final bool needsOverride;
  final bool needsAcknowledgement;
}

class RxItem {
  RxItem({required this.id, required this.name, this.dose, this.route, this.frequency, this.durationDays, this.quantity, this.instructions, this.mapped = false, this.isControlled = false, this.medicationLabel, this.remaining, this.dispensed = 0, this.stopped = false});

  final String id;
  final String name;
  final String? dose;
  final String? route;
  final String? frequency;
  final int? durationDays;
  final double? quantity;        // null when the prescriber gave none: it cannot be dispensed until they do
  final String? instructions;
  final bool mapped;             // linked to a formulary medicine (needed before approval)
  final bool isControlled;       // needs a witness to dispense
  final String? medicationLabel;
  final double? remaining;
  final double dispensed;

  /// The doctor has ended it: no more of it is given out.
  final bool stopped;

  String get directions => [if ((dose ?? '').isNotEmpty) dose!, if ((route ?? '').isNotEmpty) route!, if ((frequency ?? '').isNotEmpty) frequency!, if (durationDays != null) 'for $durationDays days'].join(' · ');
}

class PrescriptionDetail {
  PrescriptionDetail({required this.id, required this.status, required this.facilityId, required this.items, required this.warnings, this.patientName, this.mrn, this.dateOfBirth, this.patientId});

  factory PrescriptionDetail.fromJson(Map<String, dynamic> j) {
    final p = j['patient'] is Map ? Map<String, dynamic>.from(j['patient'] as Map) : null;
    final state = {for (final s in (j['item_state'] as List? ?? const [])) (s as Map)['id'] as String: Map<String, dynamic>.from(s)};
    String label(Map<String, dynamic>? m) => m == null ? '' : [m['generic_name'], m['strength'], m['form']].where((x) => x != null && '$x'.isNotEmpty).join(' ');
    return PrescriptionDetail(
      id: j['id'] as String,
      status: (j['status'] ?? '') as String,
      facilityId: (j['dispensing_facility_id'] ?? '') as String,
      patientId: j['patient_id'] as String?,
      patientName: p?['name'] as String?,
      mrn: p?['mrn'] as String?,
      dateOfBirth: p?['date_of_birth'] as String?,
      warnings: [for (final w in (j['warnings'] as List? ?? const [])) RxWarning.fromJson(Map<String, dynamic>.from(w as Map))],
      items: [
        for (final i in (j['items'] as List? ?? const []))
          () {
            final m = Map<String, dynamic>.from(i as Map);
            final s = state[m['id']];
            return RxItem(
              id: m['id'] as String,
              name: (m['medication_name'] ?? '') as String,
              dose: m['dose'] as String?,
              route: m['route'] as String?,
              frequency: m['frequency'] as String?,
              durationDays: (m['duration_days'] as num?)?.toInt(),
              quantity: m['quantity'] == null ? null : double.tryParse('${m['quantity']}'),
              instructions: m['instructions'] as String?,
              mapped: s?['mapped'] == true || m['medication_id'] != null,
              isControlled: s?['is_controlled'] == true,
              medicationLabel: s?['medication'] is Map ? label(Map<String, dynamic>.from(s!['medication'] as Map)) : null,
              remaining: s?['remaining'] == null ? null : double.tryParse('${s!['remaining']}'),
              dispensed: double.tryParse('${s?['dispensed'] ?? 0}') ?? 0,
              stopped: s?['stopped'] == true,
            );
          }(),
      ],
    );
  }

  final String id;
  final String status;
  final String facilityId;
  final String? patientId;
  final String? patientName;
  final String? mrn;
  final String? dateOfBirth;
  final List<RxWarning> warnings;
  final List<RxItem> items;

  bool get needsOverride => warnings.any((w) => w.needsOverride);
  bool get needsAcknowledgement => warnings.any((w) => w.needsAcknowledgement);
}

class MedicationOption {
  MedicationOption({required this.id, required this.label, required this.isControlled});

  factory MedicationOption.fromJson(Map<String, dynamic> j) => MedicationOption(
        id: j['id'] as String,
        label: [j['generic_name'], if ((j['brand_name'] ?? '') != '') '(${j['brand_name']})', j['strength'], j['form']].where((x) => x != null && '$x'.isNotEmpty).join(' '),
        isControlled: j['is_controlled'] == true,
      );

  final String id;
  final String label;
  final bool isControlled;
}

class StockLocationOption {
  StockLocationOption(this.id, this.name, this.facilityId);

  final String id;
  final String name;
  final String facilityId;
}

class WitnessOption {
  WitnessOption(this.membershipId, this.name);

  final String membershipId;
  final String name;
}

/// One line of a dispense: how much of a prescribed item to give.
class DispenseLine {
  DispenseLine({required this.itemId, required this.quantity});

  final String itemId;
  final double quantity;
}

class PharmacyRepository {
  PharmacyRepository(this.api);

  final ApiClient api;

  Future<List<PrescriptionRow>> queue({String? status}) async {
    final res = await api.get('pharmacy/prescriptions', query: {if (status != null) 'status': status});
    return [for (final r in (res['data'] as List? ?? const [])) PrescriptionRow.fromJson(Map<String, dynamic>.from(r as Map))];
  }

  Future<PrescriptionDetail> detail(String id) async => PrescriptionDetail.fromJson(Map<String, dynamic>.from((await api.get('pharmacy/prescriptions/$id'))['data'] as Map));

  /// [mappings] links free-text items to formulary medicines (item id -> medication id). Approving with a serious warning needs
  /// [acknowledgeWarnings] and, for an allergy or a contraindicated interaction, a written [overrideReason].
  Future<void> verify(String id, {required bool approve, String? notes, String? overrideReason, bool acknowledgeWarnings = false, Map<String, String> mappings = const {}}) async {
    await api.post('pharmacy/prescriptions/$id/verify', body: {
      'outcome': approve ? 'approved' : 'rejected',
      if (notes != null && notes.trim().isNotEmpty) 'notes': notes.trim(),
      if (overrideReason != null && overrideReason.trim().isNotEmpty) 'override_reason': overrideReason.trim(),
      if (acknowledgeWarnings) 'acknowledge_warnings': true,
      if (mappings.isNotEmpty) 'mappings': [for (final e in mappings.entries) {'prescription_item_id': e.key, 'medication_id': e.value}],
    });
  }

  Future<List<MedicationOption>> medications(String query) async {
    final res = await api.get('medications', query: {'q': query.trim()});
    return [for (final m in (res['data'] as List? ?? const [])) MedicationOption.fromJson(Map<String, dynamic>.from(m as Map))];
  }

  Future<List<StockLocationOption>> locations() async {
    final res = await api.get('stock-locations');
    return [for (final l in (res['data'] as List? ?? const [])) if ((l as Map)['is_active'] != false) StockLocationOption(l['id'] as String, (l['name'] ?? '') as String, (l['facility_id'] ?? '') as String)];
  }

  Future<List<WitnessOption>> witnesses(String locationId) async {
    final res = await api.get('pharmacy/witnesses', query: {'location_id': locationId});
    return [for (final w in (res['data'] as List? ?? const [])) WitnessOption((w as Map)['membership_id'] as String, (w['name'] ?? '') as String)];
  }

  /// [witnessMembershipId] and [witnessPassword] apply to every controlled line: the witness types their own password for this supply.
  /// The password is sent once and never kept.
  Future<void> dispense(String id, {required String locationId, required List<DispenseLine> lines, Set<String> controlledItemIds = const {}, String? witnessMembershipId, String? witnessPassword, String? overrideReason}) async {
    await api.post('pharmacy/prescriptions/$id/dispense', body: {
      'location_id': locationId,
      if (overrideReason != null && overrideReason.trim().isNotEmpty) 'override_reason': overrideReason.trim(),
      'items': [
        for (final l in lines)
          {
            'prescription_item_id': l.itemId,
            'quantity': l.quantity,
            if (controlledItemIds.contains(l.itemId) && witnessMembershipId != null) 'witness_membership_id': witnessMembershipId,
            if (controlledItemIds.contains(l.itemId) && witnessPassword != null) 'witness_password': witnessPassword,
          },
      ],
    });
  }
}

/// Plain words for what the server can refuse while checking or dispensing. Unknown codes fall back to the server's own message.
String pharmacyProblem(ApiException e) {
  String conflicts() {
    final list = (e.details?['conflicts'] as List?) ?? const [];
    final names = [for (final c in list) if (c is Map) '${c['allergen'] ?? c['medication'] ?? ''}'].where((s) => s.isNotEmpty).toSet();
    return names.isEmpty ? '' : ' (${names.join(', ')})';
  }

  return switch (e.code) {
    'allergy_conflict' => 'A recorded allergy matches an item being dispensed${conflicts()}. Nothing was dispensed. Check with the prescriber.',
    'medicine_stopped' => 'The doctor has just stopped a medicine on this prescription. Nothing was dispensed. Go back and look at it again.',
    'not_verified' => 'A pharmacist must check this prescription before it is dispensed.',
    'wrong_location' => 'Dispense from a stock location at the pharmacy this prescription was sent to.',
    'insufficient_stock' => 'There is not enough stock for that quantity. Nothing was dispensed.',
    'over_dispense' => 'That is more than remains to be dispensed. Nothing was dispensed.',
    'quantity_not_specified' => 'The prescriber gave no quantity for an item. Ask them to add one.',
    'witness_required' => 'A controlled medicine needs a second person to witness the supply, confirming with their own password.',
    'invalid_witness' => 'The witness could not be confirmed. They must be a different, active pharmacy staff member typing their own password.',
    'witness_locked' => 'Too many failed witness confirmations. Wait a few minutes before trying again.',
    'unmapped_items' => 'Link every item to a medicine in the formulary before approving.',
    'substitution_not_allowed' => 'The prescriber chose a specific medicine. Ask them to change it.',
    'notes_required' => 'Say why the prescription is being rejected.',
    'override_required' => 'An allergy or a contraindicated interaction needs a written clinical reason to go ahead.',
    'acknowledgement_required' => 'Serious warnings must be read and acknowledged before approval.',
    'medication_inactive' => 'That medicine has been withdrawn from the formulary and cannot be dispensed.',
    'invalid_transition' => 'This prescription has already been dealt with. Refresh the list.',
    _ => e.isNetwork ? e.message : (e.firstFieldError ?? e.message),
  };
}

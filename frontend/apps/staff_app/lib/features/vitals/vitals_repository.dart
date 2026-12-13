import '../../core/api_client.dart';

class EncounterInfo {
  EncounterInfo({required this.id, required this.facilityId, required this.status});

  factory EncounterInfo.fromJson(Map<String, dynamic> j) => EncounterInfo(id: j['id'] as String, facilityId: (j['facility_id'] ?? '') as String, status: (j['status'] ?? '') as String);

  final String id;
  final String facilityId;
  final String status;
}

class VitalReading {
  VitalReading(this.recordedAt, this.values, this.bmi);

  factory VitalReading.fromJson(Map<String, dynamic> j) => VitalReading(
        DateTime.tryParse((j['recorded_at'] ?? '') as String)?.toLocal(),
        {for (final k in VitalField.all.map((f) => f.key)) if (j[k] != null) k: j[k]},
        (j['bmi'] as num?)?.toDouble(),
      );

  final DateTime? recordedAt;
  final Map<String, Object?> values;
  final double? bmi;

  String get summary {
    final v = values;
    final parts = <String>[
      if (v['temperature_c'] != null) '${v['temperature_c']} °C',
      if (v['pulse_bpm'] != null) 'Pulse ${v['pulse_bpm']}',
      if (v['systolic_mmhg'] != null) 'BP ${v['systolic_mmhg']}/${v['diastolic_mmhg']}',
      if (v['respiratory_rate'] != null) 'RR ${v['respiratory_rate']}',
      if (v['spo2_percent'] != null) 'SpO₂ ${v['spo2_percent']}%',
      if (v['weight_kg'] != null) '${v['weight_kg']} kg',
      if (v['height_cm'] != null) '${v['height_cm']} cm',
      if (bmi != null) 'BMI $bmi',
      if (v['glucose_mmol_l'] != null) 'Glucose ${v['glucose_mmol_l']}',
      if (v['pain_score'] != null) 'Pain ${v['pain_score']}/10',
    ];
    return parts.join(' · ');
  }
}

/// One measurement the form can take. The limits mirror the server's plausibility rules: they catch typing slips (a pulse of 720),
/// they are NOT clinical normal ranges and nothing here says a reading is normal or abnormal.
class VitalField {
  const VitalField(this.key, this.label, this.unit, this.min, this.max, {this.integer = false});

  final String key;
  final String label;
  final String unit;
  final num min;
  final num max;
  final bool integer;

  static const temperature = VitalField('temperature_c', 'Temperature', '°C', 25, 45);
  static const pulse = VitalField('pulse_bpm', 'Pulse', 'beats/min', 20, 300, integer: true);
  static const respiratory = VitalField('respiratory_rate', 'Respiratory rate', 'breaths/min', 3, 80, integer: true);
  static const systolic = VitalField('systolic_mmhg', 'Systolic BP', 'mmHg', 40, 300, integer: true);
  static const diastolic = VitalField('diastolic_mmhg', 'Diastolic BP', 'mmHg', 20, 200, integer: true);
  static const spo2 = VitalField('spo2_percent', 'Oxygen saturation', '%', 30, 100, integer: true);
  static const weight = VitalField('weight_kg', 'Weight', 'kg', 0.3, 500);
  static const height = VitalField('height_cm', 'Height', 'cm', 20, 260);
  static const glucose = VitalField('glucose_mmol_l', 'Glucose', 'mmol/L', 0.5, 60);
  static const pain = VitalField('pain_score', 'Pain score', '0-10', 0, 10, integer: true);

  static const all = [temperature, pulse, respiratory, systolic, diastolic, spo2, weight, height, glucose, pain];

  /// Parses typed text; empty means "not measured". Returns an error message through [error] when the text is unusable.
  num? parse(String text, void Function(String) error) {
    final t = text.trim().replaceAll(',', '.');
    if (t.isEmpty) return null;
    final n = integer ? int.tryParse(t) : num.tryParse(t);
    if (n == null) {
      error(integer ? 'Whole numbers only' : 'Enter a number');
      return null;
    }
    if (n < min || n > max) {
      error('Must be between $min and $max $unit');
      return null;
    }
    return n;
  }
}

class VitalsRepository {
  VitalsRepository(this.api);

  final ApiClient api;

  /// The patient's open visit at [facilityId], or null.
  Future<EncounterInfo?> openEncounter(String patientId, String facilityId) async {
    final res = await api.get('encounters', query: {'patient_id': patientId, 'status': 'open', 'facility_id': facilityId});
    final list = (res['data'] as List).cast<Map<String, dynamic>>();
    return list.isEmpty ? null : EncounterInfo.fromJson(list.first);
  }

  Future<EncounterInfo> startEncounter(String patientId, String facilityId) async {
    final res = await api.post('encounters', body: {'patient_id': patientId, 'facility_id': facilityId, 'type': 'outpatient'});
    return EncounterInfo.fromJson(res['data'] as Map<String, dynamic>);
  }

  Future<void> record(String encounterId, Map<String, Object?> values, String? notes) async {
    await api.post('encounters/$encounterId/vital-signs', body: {...values, if (notes != null && notes.trim().isNotEmpty) 'notes': notes.trim()});
  }

  Future<List<VitalReading>> history(String patientId) async {
    final res = await api.get('patients/$patientId/vital-signs');
    return (res['data'] as List).cast<Map<String, dynamic>>().take(10).map(VitalReading.fromJson).toList();
  }
}

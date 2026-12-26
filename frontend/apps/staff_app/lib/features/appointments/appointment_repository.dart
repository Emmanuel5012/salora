import '../../core/api_client.dart';

class AppointmentInfo {
  AppointmentInfo({required this.id, required this.patientId, required this.facilityId, required this.status, required this.startsAt, this.endsAt, this.patientName, this.mrn, this.reason, this.type});

  factory AppointmentInfo.fromJson(Map<String, dynamic> j) {
    final p = j['patient'] is Map ? Map<String, dynamic>.from(j['patient'] as Map) : null;
    return AppointmentInfo(
      id: j['id'] as String,
      patientId: (j['patient_id'] ?? '') as String,
      facilityId: (j['facility_id'] ?? '') as String,
      status: (j['status'] ?? '') as String,
      startsAt: DateTime.parse(j['starts_at'] as String),
      endsAt: DateTime.tryParse('${j['ends_at'] ?? ''}'),
      patientName: p?['name'] as String?,
      mrn: p?['mrn'] as String?,
      reason: j['reason'] as String?,
      type: j['type'] as String?,
    );
  }

  final String id;
  final String patientId;
  final String facilityId;
  final String status;          // requested | confirmed | checked_in | in_progress | completed | cancelled | no_show
  final DateTime startsAt;
  final DateTime? endsAt;
  final String? patientName;
  final String? mrn;
  final String? reason;
  final String? type;

  static String statusText(String s) => switch (s) {
        'requested' => 'Waiting for confirmation',
        'confirmed' => 'Booked',
        'checked_in' => 'Arrived',
        'in_progress' => 'With the clinician',
        'completed' => 'Done',
        'cancelled' => 'Cancelled',
        'no_show' => 'Did not come',
        _ => s,
      };

  /// What staff can do next, as (action, label). The server decides in the end; this only avoids showing dead ends.
  List<(String, String)> actions({required bool mayManage, required bool mayCheckIn}) => [
        if (status == 'requested' && mayManage) ('confirm', 'Confirm'),
        if (status == 'confirmed' && mayCheckIn) ('check_in', 'Check in'),
        if ((status == 'confirmed' || status == 'requested') && mayManage) ('cancel', 'Cancel'),
        if (status == 'confirmed' && mayManage) ('no_show', 'Did not come'),
      ];
}

class SlotInfo {
  SlotInfo({required this.id, required this.startsAt, required this.endsAt, required this.providerMembershipId});

  factory SlotInfo.fromJson(Map<String, dynamic> j) => SlotInfo(id: j['id'] as String, startsAt: DateTime.parse(j['starts_at'] as String), endsAt: DateTime.parse(j['ends_at'] as String), providerMembershipId: (j['provider_membership_id'] ?? '') as String);

  final String id;
  final DateTime startsAt;
  final DateTime endsAt;
  final String providerMembershipId;
}

class FacilityInfo {
  FacilityInfo(this.id, this.name);

  final String id;
  final String name;
}

/// The server compares times as text in this form, so a time sent as ISO-8601 with a "T" can be read as later than the same time stored with a space.
String serverTime(DateTime t) {
  final u = t.toUtc();
  String two(int n) => n.toString().padLeft(2, '0');
  return '${u.year}-${two(u.month)}-${two(u.day)} ${two(u.hour)}:${two(u.minute)}:${two(u.second)}';
}

class AppointmentRepository {
  AppointmentRepository(this.api, {DateTime Function()? now}) : _now = now ?? DateTime.now;

  final ApiClient api;
  final DateTime Function() _now;

  /// Appointments whose start is on [day] (the phone's local day).
  Future<List<AppointmentInfo>> forDay(DateTime day) async {
    final start = DateTime(day.year, day.month, day.day);
    final end = start.add(const Duration(days: 1)).subtract(const Duration(seconds: 1));
    final all = <AppointmentInfo>[];
    String? next;
    // The server answers 50 at a time. A busy day has more, and the ones after the fiftieth must not be missing.
    for (var page = 0; page < 20; page++) {
      final res = await api.get('appointments', query: {'from': serverTime(start), 'to': serverTime(end), if (next != null) 'cursor': next});
      all.addAll([for (final a in (res['data'] as List? ?? const [])) AppointmentInfo.fromJson(Map<String, dynamic>.from(a as Map))]);
      next = res['next_cursor'] as String?;
      if (next == null) break;
    }
    return all;
  }

  /// One patient's appointments, the latest first.
  Future<List<AppointmentInfo>> forPatient(String id) async =>
      [for (final a in ((await api.get('patients/$id/appointments'))['data'] as List? ?? const [])) AppointmentInfo.fromJson(Map<String, dynamic>.from(a as Map))];

  Future<void> confirm(String id) async => api.post('appointments/$id/confirm');

  Future<void> cancel(String id, String reason) async => api.post('appointments/$id/cancel', body: {'reason': reason});

  Future<void> noShow(String id) async => api.post('appointments/$id/no-show');

  Future<void> checkIn(String id, {required String queueId, String priority = 'normal'}) async => api.post('appointments/$id/check-in', body: {'queue_id': queueId, 'priority': priority});

  Future<List<FacilityInfo>> facilities() async {
    final res = await api.get('facilities');
    return [for (final f in (res['data'] as List? ?? const [])) FacilityInfo((f as Map)['id'] as String, (f['name'] ?? '') as String)];
  }

  /// Open slots at a facility on [day] (the phone's local day).
  Future<List<SlotInfo>> openSlots(String facilityId, DateTime day) async {
    final start = DateTime(day.year, day.month, day.day);
    final end = start.add(const Duration(days: 1)).subtract(const Duration(seconds: 1));
    final now = _now();
    final from = start.isBefore(now) ? now : start;       // a slot that has started is no longer offered
    final res = await api.get('slots', query: {'facility_id': facilityId, 'from': serverTime(from), 'to': serverTime(end)});
    return [for (final s in (res['data'] as List? ?? const [])) SlotInfo.fromJson(Map<String, dynamic>.from(s as Map))];
  }

  Future<void> book({required String patientId, required String slotId, String? reason}) async {
    await api.post('appointments', body: {'patient_id': patientId, 'slot_id': slotId, if (reason != null && reason.trim().isNotEmpty) 'reason': reason.trim()});
  }
}

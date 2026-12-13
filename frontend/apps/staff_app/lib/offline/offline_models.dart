/// A change made on this device that the server has not accepted yet.
class OutboxItem {
  OutboxItem({required this.id, required this.type, required this.payload, required this.createdAt, this.status = 'pending', this.reason, this.patientName, this.patientId, this.attempts = 0});

  factory OutboxItem.fromJson(Map<String, dynamic> j) => OutboxItem(
        id: j['id'] as String,
        type: j['type'] as String,
        payload: Map<String, dynamic>.from(j['payload'] as Map),
        createdAt: DateTime.parse(j['created_at'] as String),
        status: (j['status'] ?? 'pending') as String,
        reason: j['reason'] as String?,
        patientName: j['patient_name'] as String?,
        patientId: j['patient_id'] as String?,
        attempts: (j['attempts'] as num?)?.toInt() ?? 0,
      );

  final String id;                 // doubles as the server's idempotency key
  final String type;
  final Map<String, dynamic> payload;
  final DateTime createdAt;
  String status;                   // pending | conflict | rejected
  String? reason;
  final String? patientName;
  final String? patientId;
  int attempts;                    // times the server answered "retry": items that keep failing go to the back of the queue

  Map<String, dynamic> toJson() => {'id': id, 'type': type, 'payload': payload, 'created_at': createdAt.toUtc().toIso8601String(), 'status': status, 'reason': reason, 'patient_name': patientName, 'patient_id': patientId, 'attempts': attempts};
}

/// What the server answered for something this phone sent ("Registered ... MRN ...", "Checked in ... ticket 7"): the person needs the
/// number, and the item has left the outbox. Kept for a day, then dropped.
class OfflineResult {
  OfflineResult({required this.at, required this.text});

  factory OfflineResult.fromJson(Map<String, dynamic> j) => OfflineResult(at: DateTime.parse(j['at'] as String), text: (j['text'] ?? '') as String);

  final DateTime at;
  final String text;

  Map<String, dynamic> toJson() => {'at': at.toUtc().toIso8601String(), 'text': text};
}

/// Everything held on the device for offline work. Kept deliberately small: the server only sends the working set for today, and
/// [prune] drops whatever is no longer part of it.
class OfflineData {
  OfflineData();

  factory OfflineData.fromJson(Map<String, dynamic> j) {
    Map<String, Map<String, dynamic>> m(String k) => {for (final e in ((j[k] as Map?) ?? const {}).entries) e.key as String: Map<String, dynamic>.from(e.value as Map)};
    return OfflineData()
      ..cursor = (j['cursor'] as num?)?.toInt() ?? 0
      ..lastSyncAt = j['last_sync_at'] == null ? null : DateTime.parse(j['last_sync_at'] as String)
      ..clockHighWater = j['clock_high_water'] == null ? null : DateTime.parse(j['clock_high_water'] as String)
      ..patients = m('patients')
      ..encounters = m('encounters')
      ..appointments = m('appointments')
      ..queueEntries = m('queue_entries')
      ..queues = m('queues')
      ..vitals = m('vitals')
      ..results = [for (final r in (j['results'] as List? ?? const [])) OfflineResult.fromJson(Map<String, dynamic>.from(r as Map))]
      ..outbox = [for (final o in (j['outbox'] as List? ?? const [])) OutboxItem.fromJson(Map<String, dynamic>.from(o as Map))];
  }

  int cursor = 0;
  DateTime? lastSyncAt;

  /// The latest time this phone's clock has ever shown while holding this data. A clock set BACK is detected against it, so the
  /// 72 hour rule cannot be stretched by changing the date.
  DateTime? clockHighWater;

  Map<String, Map<String, dynamic>> patients = {};
  Map<String, Map<String, dynamic>> encounters = {};
  Map<String, Map<String, dynamic>> appointments = {};
  Map<String, Map<String, dynamic>> queueEntries = {};
  Map<String, Map<String, dynamic>> queues = {};
  Map<String, Map<String, dynamic>> vitals = {};
  List<OutboxItem> outbox = [];
  List<OfflineResult> results = [];

  bool get hasWorkingSet => lastSyncAt != null;

  /// The working set only (not the outbox) is replaced by a fresh snapshot.
  void clearWorkingSet() {
    cursor = 0;
    patients = {};
    encounters = {};
    appointments = {};
    queueEntries = {};
    queues = {};
    vitals = {};
  }

  /// Open visits for a patient (offline vitals need one), newest first.
  List<Map<String, dynamic>> openEncountersFor(String patientId) => [for (final e in encounters.values) if (e['patient_id'] == patientId && e['status'] == 'open') e]
    ..sort((a, b) => '${b['started_at']}'.compareTo('${a['started_at']}'));

  /// Keeps the working set to what is needed today: open visits, recent queue entries and appointments, the patients they point at (or that
  /// have a reading waiting in the outbox), and at most [vitalsPerPatient] recent readings each. Everything else leaves the phone.
  void prune(DateTime now, {int vitalsPerPatient = 5}) {
    final today = DateTime.utc(now.toUtc().year, now.toUtc().month, now.toUtc().day);
    encounters.removeWhere((_, e) => e['status'] != 'open');
    queueEntries.removeWhere((_, q) {
      final d = DateTime.tryParse('${q['queue_date']}');
      return d == null || d.isBefore(today.subtract(const Duration(days: 1)));
    });
    appointments.removeWhere((_, a) {
      final d = DateTime.tryParse('${a['starts_at']}');
      return d == null || d.isBefore(now.toUtc().subtract(const Duration(hours: 36)));
    });
    vitals.removeWhere((_, v) => v['entered_in_error'] == true);
    queues.removeWhere((_, q) => q['status'] != 'open');
    results.removeWhere((r) => r.at.isBefore(now.toUtc().subtract(const Duration(hours: 24))));

    final wanted = <String>{
      for (final e in encounters.values) '${e['patient_id']}',
      for (final q in queueEntries.values) '${q['patient_id']}',
      for (final a in appointments.values) '${a['patient_id']}',
      for (final o in outbox) if (o.patientId != null) o.patientId!,
    };
    patients.removeWhere((id, _) => !wanted.contains(id));
    vitals.removeWhere((_, v) => !patients.containsKey('${v['patient_id']}'));

    final byPatient = <String, List<MapEntry<String, Map<String, dynamic>>>>{};
    for (final e in vitals.entries) {
      byPatient.putIfAbsent('${e.value['patient_id']}', () => []).add(e);
    }
    for (final list in byPatient.values) {
      list.sort((a, b) => '${b.value['recorded_at']}'.compareTo('${a.value['recorded_at']}'));
      for (final extra in list.skip(vitalsPerPatient)) {
        vitals.remove(extra.key);
      }
    }
  }

  Map<String, dynamic> toJson() => {
        'cursor': cursor,
        'last_sync_at': lastSyncAt?.toUtc().toIso8601String(),
        'clock_high_water': clockHighWater?.toUtc().toIso8601String(),
        'patients': patients,
        'encounters': encounters,
        'appointments': appointments,
        'queue_entries': queueEntries,
        'queues': queues,
        'results': [for (final r in results) r.toJson()],
        'vitals': vitals,
        'outbox': [for (final o in outbox) o.toJson()],
      };
}

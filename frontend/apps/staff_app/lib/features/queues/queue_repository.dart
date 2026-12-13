import '../../core/api_client.dart';

class QueueInfo {
  QueueInfo({required this.id, required this.name, required this.facilityId, required this.status});

  factory QueueInfo.fromJson(Map<String, dynamic> j) => QueueInfo(id: j['id'] as String, name: (j['name'] ?? '') as String, facilityId: (j['facility_id'] ?? '') as String, status: (j['status'] ?? '') as String);

  final String id;
  final String name;
  final String facilityId;
  final String status;
}

class QueueEntryInfo {
  QueueEntryInfo({required this.id, required this.ticket, required this.priority, required this.status, required this.patientId, this.patientName, this.mrn, this.appointmentId});

  factory QueueEntryInfo.fromJson(Map<String, dynamic> j) {
    final p = j['patient'] is Map ? Map<String, dynamic>.from(j['patient'] as Map) : null;
    return QueueEntryInfo(
      id: j['id'] as String,
      ticket: (j['ticket_number'] as num?)?.toInt() ?? 0,
      priority: (j['priority'] ?? 'normal') as String,
      status: (j['status'] ?? '') as String,
      patientId: (j['patient_id'] ?? '') as String,
      patientName: p?['name'] as String?,
      mrn: p?['mrn'] as String?,
      appointmentId: j['appointment_id'] as String?,
    );
  }

  final String id;
  final int ticket;
  final String priority;
  final String status;
  final String patientId;
  final String? patientName;
  final String? mrn;
  final String? appointmentId;

  /// The next step staff can take, as (action, label), or null when there is none.
  List<(String, String)> get actions => switch (status) {
        'waiting' => const [('call', 'Call'), ('start', 'Start'), ('leave', 'Left')],
        'called' => const [('start', 'Start')],
        'in_service' => const [('complete', 'Complete')],
        _ => const [],
      };
}

class QueueBoard {
  QueueBoard(this.queue, this.entries);

  final QueueInfo queue;
  final List<QueueEntryInfo> entries;
}

class QueueRepository {
  QueueRepository(this.api);

  final ApiClient api;

  Future<List<QueueInfo>> queues() async {
    final res = await api.get('queues');
    return (res['data'] as List).cast<Map<String, dynamic>>().map(QueueInfo.fromJson).toList();
  }

  Future<QueueBoard> board(String queueId) async {
    final res = await api.get('queues/$queueId');
    return QueueBoard(
      QueueInfo.fromJson(res['data'] as Map<String, dynamic>),
      (res['entries'] as List).cast<Map<String, dynamic>>().map(QueueEntryInfo.fromJson).toList(),
    );
  }

  Future<void> walkIn(String queueId, {required String patientId, String? reason, String priority = 'normal'}) async {
    await api.post('queues/$queueId/walk-in', body: {'patient_id': patientId, if (reason != null && reason.trim().isNotEmpty) 'reason': reason.trim(), 'priority': priority});
  }

  /// [action] is one of call, start, complete, leave.
  Future<void> advance(String entryId, String action) async {
    await api.post('queue-entries/$entryId/$action');
  }
}

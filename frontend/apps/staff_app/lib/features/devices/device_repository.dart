import '../../core/api_client.dart';

/// A phone that asked to keep patient data offline.
class DeviceInfo {
  DeviceInfo({required this.id, required this.name, required this.platform, required this.status, required this.userId, this.requestedAt, this.approvedAt, this.revokedAt, this.lastSeenAt, this.revokeReason});

  factory DeviceInfo.fromJson(Map<String, dynamic> j) => DeviceInfo(
        id: j['id'] as String,
        name: (j['name'] ?? '') as String,
        platform: (j['platform'] ?? '') as String,
        status: (j['status'] ?? '') as String,
        userId: '${j['user_id'] ?? ''}',
        requestedAt: DateTime.tryParse('${j['created_at'] ?? ''}'),
        approvedAt: DateTime.tryParse('${j['approved_at'] ?? ''}'),
        revokedAt: DateTime.tryParse('${j['revoked_at'] ?? ''}'),
        lastSeenAt: DateTime.tryParse('${j['last_seen_at'] ?? ''}'),
        revokeReason: j['revoke_reason'] as String?,
      );

  final String id;
  final String name;
  final String platform;
  final String status;       // requested | approved | revoked
  final String userId;
  final DateTime? requestedAt;
  final DateTime? approvedAt;
  final DateTime? revokedAt;
  final DateTime? lastSeenAt;
  final String? revokeReason;
}

class DeviceRepository {
  DeviceRepository(this.api);

  final ApiClient api;

  Future<List<DeviceInfo>> devices(String status) async {
    final res = await api.get('sync/devices', query: {'status': status});
    return [for (final d in (res['data'] as List? ?? const [])) DeviceInfo.fromJson(Map<String, dynamic>.from(d as Map))];
  }

  Future<void> approve(String id) async {
    await api.post('sync/devices/$id/approve');
  }

  /// The server requires a reason of at least 5 characters; it is kept in the audit trail.
  Future<void> remove(String id, String reason) async {
    await api.post('sync/devices/$id/revoke', body: {'reason': reason});
  }
}

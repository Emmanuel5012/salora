import 'dart:async';

import 'package:flutter/foundation.dart';

import '../../core/session.dart';
import '../lab/lab_repository.dart';

class StaffNotice {
  StaffNotice({required this.id, required this.kind, required this.title, required this.body, required this.at, required this.read});

  factory StaffNotice.fromJson(Map<String, dynamic> j) => StaffNotice(
        id: '${j['id']}',
        kind: (j['kind'] ?? '') as String,
        title: (j['title'] ?? '') as String,
        body: (j['body'] ?? '') as String,
        at: DateTime.tryParse('${j['created_at'] ?? ''}')?.toLocal(),
        read: j['read_at'] != null,
      );

  final String id, kind, title, body;
  final DateTime? at;
  final bool read;
}

/// What the top of the workspace keeps an eye on: critical results nobody has acknowledged, and the person's own unread messages.
/// Asked again every minute. A failed question changes nothing: a number is only shown when the server gave it.
class WorkAlerts extends ChangeNotifier {
  WorkAlerts(this.session, {this.every = const Duration(minutes: 1)});

  final Session session;
  final Duration? every;

  int? critical;
  int unread = 0;
  Timer? _timer;
  bool _gone = false;

  void start() {
    refresh();
    if (every != null) _timer = Timer.periodic(every!, (_) => refresh());
  }

  @override
  void dispose() {
    _gone = true;
    _timer?.cancel();
    super.dispose();
  }

  Future<void> refresh() => Future.wait([
        if (session.can('critical-results.acknowledge')) _keep(() async => critical = (await LabRepository(session.api).criticalResults()).length),
        _keep(() async => unread = (((await session.api.get('notifications/unread-count'))['data'] as Map)['unread'] as num).toInt()),
      ]);

  Future<void> _keep(Future<void> Function() ask) async {
    try {
      await ask();
      if (!_gone) notifyListeners();
    } catch (_) {
      // Not allowed, switched off for this hospital, or no connection: the last known number stays.
    }
  }

  Future<List<StaffNotice>> notices() async => [for (final n in ((await session.api.get('notifications'))['data'] as List? ?? const [])) StaffNotice.fromJson(Map<String, dynamic>.from(n as Map))];

  Future<void> markRead(String id) async {
    await session.api.post('notifications/$id/read');
    await refresh();
  }

  Future<void> markAllRead() async {
    await session.api.post('notifications/read-all');
    await refresh();
  }
}

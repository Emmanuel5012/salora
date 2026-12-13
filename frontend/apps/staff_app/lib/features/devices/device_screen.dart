import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/session.dart';
import '../../core/ui.dart';
import '../vitals/vitals_screen.dart' show stamp;
import 'device_repository.dart';

/// For people who may manage phones (permission sync.devices.manage): approve a phone that asked for offline mode, or remove one that is lost.
/// The server decides; in particular it refuses to let a person approve their own phone.
class DeviceScreen extends StatefulWidget {
  const DeviceScreen({super.key, this.repository});

  final DeviceRepository? repository;

  @override
  State<DeviceScreen> createState() => _DeviceScreenState();
}

class _DeviceScreenState extends State<DeviceScreen> {
  static const _tabs = [('requested', 'Waiting'), ('approved', 'Approved'), ('revoked', 'Removed')];

  String _status = 'requested';
  List<DeviceInfo>? _devices;
  String? _error;
  String? _notice;
  String? _busyId;
  int _loadId = 0;

  DeviceRepository get _repo => widget.repository ?? DeviceRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  /// [keepMessages]: after an approve/remove the result message must stay on screen while the list refreshes.
  Future<void> _load({bool keepMessages = false}) async {
    final mine = ++_loadId;                       // an older answer must not replace a newer tab's list
    setState(() {
      if (!keepMessages) _error = null;
      _devices = null;
    });
    try {
      final list = await _repo.devices(_status);
      if (mounted && mine == _loadId) {
        setState(() {
          _devices = list;
          if (!keepMessages) _error = null;
        });
      }
    } catch (e) {
      if (mounted && mine == _loadId) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _approve(DeviceInfo d) async {
    setState(() {
      _busyId = d.id;
      _notice = null;
      _error = null;
    });
    try {
      await _repo.approve(d.id);
      if (mounted) _notice = '"${d.name}" is approved. The person taps "Check again" on their phone.';
    } catch (e) {
      if (mounted) _error = friendlyError(e);
    }
    if (mounted) {
      setState(() => _busyId = null);
      await _load(keepMessages: true);
    }
  }

  Future<void> _remove(DeviceInfo d) async {
    final reason = await showDialog<String>(context: context, builder: (_) => _ReasonDialog(deviceName: d.name, approved: d.status == 'approved'));
    if (reason == null || !mounted) return;
    setState(() {
      _busyId = d.id;
      _notice = null;
      _error = null;
    });
    try {
      await _repo.remove(d.id, reason);
      if (mounted) _notice = d.status == 'approved' ? '"${d.name}" is removed. It erases its data the next time it connects.' : 'The request from "${d.name}" is declined.';
    } catch (e) {
      if (mounted) _error = friendlyError(e);
    }
    if (mounted) {
      setState(() => _busyId = null);
      await _load(keepMessages: true);
    }
  }

  String _when(DateTime? t) => t == null ? '' : stamp(t.toLocal());

  String _detail(DeviceInfo d) => switch (d.status) {
        'requested' => 'Asked ${_when(d.requestedAt)}',
        'approved' => 'Approved ${_when(d.approvedAt)}${d.lastSeenAt == null ? ' · not used yet' : ' · last seen ${_when(d.lastSeenAt)}'}',
        _ => 'Removed ${_when(d.revokedAt)}${d.revokeReason == null ? '' : ' · ${d.revokeReason}'}',
      };

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Phones')),
      body: Column(
        children: [
          Padding(
            padding: const EdgeInsets.all(12),
            child: SegmentedButton<String>(
              segments: [for (final t in _tabs) ButtonSegment(value: t.$1, label: Text(t.$2))],
              selected: {_status},
              onSelectionChanged: (s) {
                setState(() {
                  _status = s.first;
                  _notice = null;
                });
                _load();
              },
            ),
          ),
          Expanded(
            child: RefreshIndicator(
              onRefresh: _load,
              child: ListView(
                children: [
                  if (_notice != null) Padding(padding: const EdgeInsets.fromLTRB(12, 0, 12, 8), child: Card(color: Theme.of(context).colorScheme.primaryContainer, child: Padding(padding: const EdgeInsets.all(12), child: Text(_notice!)))),
                  if (_error != null) Padding(padding: const EdgeInsets.fromLTRB(12, 0, 12, 8), child: ErrorBanner(_error!)),
                  if (_devices == null && _error == null) const Padding(padding: EdgeInsets.all(24), child: Center(child: CircularProgressIndicator())),
                  if (_devices != null && _devices!.isEmpty)
                    Padding(padding: const EdgeInsets.all(24), child: Center(child: Text(_status == 'requested' ? 'No phones are waiting for approval.' : 'Nothing here.'))),
                  for (final d in _devices ?? const <DeviceInfo>[])
                    ListTile(
                      leading: Icon(d.platform == 'ios' ? Icons.phone_iphone : Icons.phone_android),
                      title: Text(d.name),
                      subtitle: Text(_detail(d)),
                      isThreeLine: false,
                      trailing: _busyId == d.id
                          ? const SizedBox(width: 24, height: 24, child: CircularProgressIndicator(strokeWidth: 2))
                          : Row(mainAxisSize: MainAxisSize.min, children: [
                              if (d.status == 'requested') TextButton(onPressed: _busyId == null ? () => _approve(d) : null, child: const Text('Approve')),
                              if (d.status != 'revoked') TextButton(onPressed: _busyId == null ? () => _remove(d) : null, child: Text(d.status == 'approved' ? 'Remove' : 'Decline')),
                            ]),
                    ),
                ],
              ),
            ),
          ),
        ],
      ),
    );
  }
}

class _ReasonDialog extends StatefulWidget {
  const _ReasonDialog({required this.deviceName, required this.approved});

  final String deviceName;
  final bool approved;

  @override
  State<_ReasonDialog> createState() => _ReasonDialogState();
}

class _ReasonDialogState extends State<_ReasonDialog> {
  final _controller = TextEditingController();

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final reason = _controller.text.trim();
    return AlertDialog(
      title: Text(widget.approved ? 'Remove "${widget.deviceName}"?' : 'Decline "${widget.deviceName}"?'),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          if (widget.approved) const Text('The phone erases its patient data the next time it connects. Readings it has not sent yet are lost.'),
          const SizedBox(height: 12),
          TextField(
            controller: _controller,
            autofocus: true,
            maxLength: 300,
            decoration: const InputDecoration(labelText: 'Reason (kept in the record)', helperText: 'At least 5 characters'),
            onChanged: (_) => setState(() {}),
          ),
        ],
      ),
      actions: [
        TextButton(onPressed: () => Navigator.pop(context), child: const Text('Cancel')),
        FilledButton(onPressed: reason.length >= 5 ? () => Navigator.pop(context, reason) : null, child: Text(widget.approved ? 'Remove phone' : 'Decline')),
      ],
    );
  }
}

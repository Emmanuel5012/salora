import 'dart:async';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/session.dart';
import '../../core/ui.dart';
import '../patients/patient_repository.dart';
import '../patients/patient_search_screen.dart';
import '../patients/patient_detail_screen.dart';
import 'queue_repository.dart';

/// Today's board for one queue: who is waiting, called and in service, most urgent first (the server orders it).
/// Staff move people along; the screen reloads after every action and every 20 seconds, because other people change the same board.
class QueueBoardScreen extends StatefulWidget {
  const QueueBoardScreen({super.key, required this.queue, this.repository, this.autoRefresh = const Duration(seconds: 20)});

  final QueueInfo queue;
  final QueueRepository? repository;
  final Duration? autoRefresh;

  @override
  State<QueueBoardScreen> createState() => _QueueBoardScreenState();
}

class _QueueBoardScreenState extends State<QueueBoardScreen> {
  List<QueueEntryInfo>? _entries;
  String? _error;
  String? _busyEntry;
  Timer? _timer;

  QueueRepository get _repo => widget.repository ?? QueueRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      _load();
      if (widget.autoRefresh != null) _timer = Timer.periodic(widget.autoRefresh!, (_) => _load(quiet: true));
    });
  }

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }

  Future<void> _load({bool quiet = false}) async {
    if (!quiet) setState(() => _error = null);
    try {
      final b = await _repo.board(widget.queue.id);
      if (mounted) {
        setState(() {
          _entries = b.entries;
          _error = null;
        });
      }
    } catch (e) {
      if (mounted && !quiet) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _act(QueueEntryInfo e, String action, String label) async {
    if (action == 'leave') {
      final ok = await showDialog<bool>(
        context: context,
        builder: (_) => AlertDialog(
          title: const Text('Patient left?'),
          content: Text('Mark ticket ${e.ticket} as having left the queue.'),
          actions: [TextButton(onPressed: () => Navigator.pop(context, false), child: const Text('Cancel')), FilledButton(onPressed: () => Navigator.pop(context, true), child: const Text('Mark as left'))],
        ),
      );
      if (ok != true) return;
    }
    setState(() => _busyEntry = e.id);
    try {
      await _repo.advance(e.id, action);
    } catch (err) {
      if (mounted) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(friendlyError(err))));
    } finally {
      if (mounted) setState(() => _busyEntry = null);
    }
    await _load(quiet: true);       // someone else may have moved the same ticket: always show the truth
  }

  Future<void> _walkIn() async {
    final patient = await Navigator.of(context).push<PatientSummary>(MaterialPageRoute(builder: (_) => const PatientSearchScreen(pickMode: true)));
    if (patient == null || !mounted) return;
    final result = await showDialog<({String reason, String priority})>(context: context, builder: (_) => _WalkInDialog(patient: patient));
    if (result == null || !mounted) return;
    try {
      await _repo.walkIn(widget.queue.id, patientId: patient.id, reason: result.reason, priority: result.priority);
      if (mounted) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('${patient.name} added to the queue.')));
    } catch (err) {
      if (mounted) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(friendlyError(err))));
    }
    await _load(quiet: true);
  }

  Color? _priorityColor(BuildContext c, String p) => switch (p) {
        'emergency' => Theme.of(c).colorScheme.errorContainer,
        'urgent' => Theme.of(c).colorScheme.tertiaryContainer,
        _ => null,
      };

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    final canManage = session.can('queues.manage');
    return Scaffold(
      appBar: AppBar(title: Text(widget.queue.name), actions: [IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: _load)]),
      floatingActionButton: canManage && session.can('patients.view') ? FloatingActionButton.extended(onPressed: _walkIn, icon: const Icon(Icons.person_add_alt), label: const Text('Walk-in')) : null,
      body: RefreshIndicator(
        onRefresh: _load,
        child: ListView(
          padding: const EdgeInsets.only(bottom: 88),
          children: [
            if (_error != null) Padding(padding: const EdgeInsets.all(12), child: ErrorBanner(_error!)),
            if (_entries == null && _error == null) const Padding(padding: EdgeInsets.all(24), child: Center(child: CircularProgressIndicator())),
            if (_entries != null && _entries!.isEmpty) const Padding(padding: EdgeInsets.all(24), child: Center(child: Text('Nobody is waiting.'))),
            for (final e in _entries ?? const <QueueEntryInfo>[])
              Card(
                color: _priorityColor(context, e.priority),
                margin: const EdgeInsets.symmetric(horizontal: 12, vertical: 4),
                child: ListTile(
                  leading: CircleAvatar(child: Text('${e.ticket}')),
                  title: Text(e.patientName ?? 'Patient ${e.patientId.substring(0, e.patientId.length < 6 ? e.patientId.length : 6)}'),
                  subtitle: Text([if (e.mrn != null) e.mrn!, _statusLabel(e.status), if (e.priority != 'normal') e.priority.toUpperCase()].join(' · ')),
                  onTap: session.can('patients.view') && e.patientName != null
                      ? () => Navigator.of(context).push(MaterialPageRoute<void>(
                          builder: (_) => PatientDetailScreen(patient: PatientSummary(id: e.patientId, mrn: e.mrn ?? '', name: e.patientName!, dateOfBirth: '', sex: '', status: 'active', registeredFacilityId: widget.queue.facilityId), facilityId: widget.queue.facilityId)))
                      : null,
                  trailing: canManage && e.actions.isNotEmpty
                      ? (_busyEntry == e.id
                          ? const SizedBox(width: 24, height: 24, child: CircularProgressIndicator(strokeWidth: 2))
                          : Wrap(spacing: 4, children: [for (final (action, label) in e.actions) action == 'leave' ? TextButton(onPressed: () => _act(e, action, label), child: Text(label)) : FilledButton.tonal(onPressed: () => _act(e, action, label), child: Text(label))]))
                      : null,
                ),
              ),
          ],
        ),
      ),
    );
  }

  String _statusLabel(String s) => switch (s) { 'waiting' => 'Waiting', 'called' => 'Called', 'in_service' => 'In service', _ => s };
}

class _WalkInDialog extends StatefulWidget {
  const _WalkInDialog({required this.patient});

  final PatientSummary patient;

  @override
  State<_WalkInDialog> createState() => _WalkInDialogState();
}

class _WalkInDialogState extends State<_WalkInDialog> {
  final _reason = TextEditingController();
  String _priority = 'normal';

  @override
  void dispose() {
    _reason.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: Text('Add ${widget.patient.name}'),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          TextField(controller: _reason, maxLength: 500, decoration: const InputDecoration(labelText: 'Reason for visit (optional)')),
          const SizedBox(height: 8),
          SegmentedButton<String>(
            segments: const [ButtonSegment(value: 'normal', label: Text('Normal')), ButtonSegment(value: 'urgent', label: Text('Urgent')), ButtonSegment(value: 'emergency', label: Text('Emergency'))],
            selected: {_priority},
            onSelectionChanged: (s) => setState(() => _priority = s.first),
          ),
        ],
      ),
      actions: [
        TextButton(onPressed: () => Navigator.pop(context), child: const Text('Cancel')),
        FilledButton(onPressed: () => Navigator.pop(context, (reason: _reason.text, priority: _priority)), child: const Text('Add to queue')),
      ],
    );
  }
}

import 'dart:async';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/session.dart';
import '../../core/ui.dart';
import '../patients/patient_repository.dart';
import '../patients/patient_search_screen.dart';
import '../patients/patient_detail_screen.dart';
import 'queue_repository.dart';

/// The outline of an entry that cannot wait; its pill says why in words.
Color? priorityEdge(String priority) => switch (priority) { 'emergency' => SaloraColors.red, 'urgent' => SaloraColors.amber, _ => null };

/// How urgent someone in a queue is, and where they are in it.
List<Widget> queuePills(QueueEntryInfo e) => [
      if (e.priority != 'normal') Pill(e.priority.toUpperCase(), e.priority == 'emergency' ? SaloraColors.red : SaloraColors.amber, icon: Icons.priority_high),
      switch (e.status) {
        'waiting' => const Pill('Waiting', SaloraColors.amber, icon: Icons.schedule),
        'called' => const Pill('Called', SaloraColors.info, icon: Icons.campaign_outlined),
        'in_service' => const Pill('In service', SaloraColors.brandStrong, icon: Icons.medical_services_outlined),
        _ => Pill(e.status, SaloraColors.muted),
      },
    ];

/// The number the person was given.
class Ticket extends StatelessWidget {
  const Ticket(this.number, {super.key});

  final int number;

  @override
  Widget build(BuildContext context) => Semantics(
        label: 'Ticket $number',
        excludeSemantics: true,
        child: Container(
          constraints: const BoxConstraints(minWidth: 52, minHeight: 52),
          padding: const EdgeInsets.all(8),
          alignment: Alignment.center,
          decoration: BoxDecoration(color: SaloraColors.brandSoft, borderRadius: BorderRadius.circular(14)),
          child: Text('$number', style: Theme.of(context).textTheme.titleLarge?.copyWith(color: SaloraColors.brandStrong, fontWeight: FontWeight.w700)),
        ),
      );
}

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
        builder: (context) => AlertDialog(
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

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    final canManage = session.can('queues.manage');
    final entries = _entries;
    return WorkScreen(
      title: widget.queue.name,
      actions: [IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: _load)],
      icon: Icons.person_add_alt,
      label: 'Walk-in',
      onPressed: canManage && session.can('patients.view') ? _walkIn : null,
      body: ScreenList(
        wide: true,
        onRefresh: _load,
        underButton: true,
        children: [
          if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
          if (entries == null && _error == null) const Placeholders(),
          if (entries != null && entries.isEmpty) const Empty(icon: Icons.chair_outlined, title: 'Nobody is waiting.'),
          if (entries != null && entries.isNotEmpty)
            Padding(
              padding: const EdgeInsets.only(bottom: 12),
              child: Wrap(spacing: 8, runSpacing: 8, children: [
                for (final (status, words, tone) in const [('waiting', 'waiting', SaloraColors.amber), ('called', 'called', SaloraColors.info), ('in_service', 'in service', SaloraColors.brandStrong)])
                  Pill('${entries.where((e) => e.status == status).length} $words', tone),
              ]),
            ),
          Rows(leadingHead: 'Ticket', titleHead: 'Patient', stateHead: 'State', children: [
          for (final e in entries ?? const <QueueEntryInfo>[])
            RowCard(
              edge: priorityEdge(e.priority),
              leading: Ticket(e.ticket),
              title: e.patientName ?? 'Patient ${e.patientId.substring(0, e.patientId.length < 6 ? e.patientId.length : 6)}',
              text: e.mrn,
              pills: queuePills(e),
              onTap: session.can('patients.view') && e.patientName != null
                  ? () => Navigator.of(context).push(MaterialPageRoute<void>(
                      builder: (_) => PatientDetailScreen(patient: PatientSummary(id: e.patientId, mrn: e.mrn ?? '', name: e.patientName!, dateOfBirth: '', sex: '', status: 'active', registeredFacilityId: widget.queue.facilityId), facilityId: widget.queue.facilityId)))
                  : null,
              actions: !canManage
                  ? const []
                  : _busyEntry == e.id
                      ? const [buttonSpinner]
                      : [
                          // "Left" first, so the usual next step is where the thumb is.
                          for (final (action, label) in e.actions.reversed)
                            action == 'leave' ? TextButton(onPressed: () => _act(e, action, label), child: Text(label)) : FilledButton.tonal(onPressed: () => _act(e, action, label), child: Text(label)),
                        ],
            ),
          ]),
        ],
      ),
    );
  }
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
      scrollable: true,
      title: Text('Add ${widget.patient.name}'),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          TextField(controller: _reason, maxLength: 500, decoration: const InputDecoration(labelText: 'Reason for visit (optional)')),
          const SizedBox(height: 8),
          Choices(options: const [('normal', 'Normal'), ('urgent', 'Urgent'), ('emergency', 'Emergency')], value: _priority, onChanged: (v) => setState(() => _priority = v)),
        ],
      ),
      actions: [
        TextButton(onPressed: () => Navigator.pop(context), child: const Text('Cancel')),
        FilledButton(onPressed: () => Navigator.pop(context, (reason: _reason.text, priority: _priority)), child: const Text('Add to queue')),
      ],
    );
  }
}

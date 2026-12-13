import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/session.dart';
import '../../core/ui.dart';
import '../queues/queue_repository.dart';
import 'appointment_repository.dart';
import 'book_appointment_screen.dart';
import 'queue_choice_dialog.dart';

String _hm(DateTime t) => '${t.toLocal().hour.toString().padLeft(2, '0')}:${t.toLocal().minute.toString().padLeft(2, '0')}';

String dayLabel(DateTime d, DateTime today) {
  final a = DateTime(d.year, d.month, d.day);
  final t = DateTime(today.year, today.month, today.day);
  final diff = a.difference(t).inDays;
  final text = '${a.year}-${a.month.toString().padLeft(2, '0')}-${a.day.toString().padLeft(2, '0')}';
  return switch (diff) { 0 => 'Today · $text', 1 => 'Tomorrow · $text', -1 => 'Yesterday · $text', _ => text };
}

/// One day's appointments with what staff can do next: confirm a request, check an arrival in, cancel, or mark a no-show.
class AppointmentListScreen extends StatefulWidget {
  const AppointmentListScreen({super.key, this.repository, this.queueRepository, this.now});

  final AppointmentRepository? repository;
  final QueueRepository? queueRepository;
  final DateTime Function()? now;

  @override
  State<AppointmentListScreen> createState() => _AppointmentListScreenState();
}

class _AppointmentListScreenState extends State<AppointmentListScreen> {
  late DateTime _day = (widget.now ?? DateTime.now)();
  List<AppointmentInfo>? _items;
  String? _error;
  String? _notice;
  String? _busyId;
  int _loadId = 0;

  AppointmentRepository get _repo => widget.repository ?? AppointmentRepository(context.read<Session>().api);
  QueueRepository get _queues => widget.queueRepository ?? QueueRepository(context.read<Session>().api);
  DateTime get _today => (widget.now ?? DateTime.now)();

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  /// [keepMessages]: after an action its result stays on screen while the list refreshes.
  Future<void> _load({bool keepMessages = false}) async {
    final mine = ++_loadId;
    setState(() {
      if (!keepMessages) {
        _error = null;
        _notice = null;
      }
      _items = null;
    });
    try {
      final list = await _repo.forDay(_day);
      if (mounted && mine == _loadId) setState(() => _items = list);
    } catch (e) {
      if (mounted && mine == _loadId) setState(() => _error = friendlyError(e));
    }
  }

  void _go(int days) {
    setState(() => _day = _day.add(Duration(days: days)));
    _load();
  }

  Future<void> _act(AppointmentInfo a, String action) async {
    String? reason;
    (String, String)? queue;
    if (action == 'cancel') {
      reason = await showDialog<String>(context: context, builder: (_) => _ReasonDialog(name: a.patientName ?? 'this patient'));
      if (reason == null) return;
    } else if (action == 'check_in') {
      List<QueueInfo> all;
      try {
        all = await _queues.queues();
      } catch (e) {
        if (mounted) setState(() => _error = friendlyError(e));
        return;
      }
      final open = all.where((q) => q.status == 'open' && q.facilityId == a.facilityId).toList();
      if (!mounted) return;
      if (open.isEmpty) {
        setState(() => _error = 'There is no open queue at this appointment\'s facility. Open one first.');
        return;
      }
      queue = await showDialog<(String, String)>(context: context, builder: (_) => QueueChoiceDialog(name: a.patientName ?? 'this patient', queues: [for (final q in open) (id: q.id, name: q.name)]));
      if (queue == null) return;
    }
    setState(() {
      _busyId = a.id;
      _error = null;
      _notice = null;
    });
    try {
      switch (action) {
        case 'confirm':
          await _repo.confirm(a.id);
          _notice = 'Confirmed.';
        case 'cancel':
          await _repo.cancel(a.id, reason!);
          _notice = 'Cancelled.';
        case 'no_show':
          await _repo.noShow(a.id);
          _notice = 'Marked as did not come.';
        case 'check_in':
          await _repo.checkIn(a.id, queueId: queue!.$1, priority: queue.$2);
          _notice = '${a.patientName ?? 'Patient'} is checked in and in the queue.';
      }
    } catch (e) {
      _error = friendlyError(e);
    }
    if (!mounted) return;
    setState(() => _busyId = null);
    await _load(keepMessages: true);
  }

  Future<void> _book() async {
    final booked = await Navigator.of(context).push<bool>(MaterialPageRoute(builder: (_) => BookAppointmentScreen(repository: widget.repository, now: widget.now)));
    if (booked == true && mounted) {
      setState(() => _notice = 'Appointment booked.');
      await _load(keepMessages: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    final mayManage = session.can('appointments.manage');
    final mayCheckIn = session.can('queues.manage');
    return Scaffold(
      appBar: AppBar(title: const Text('Appointments')),
      floatingActionButton: mayManage ? FloatingActionButton.extended(onPressed: _book, icon: const Icon(Icons.add), label: const Text('Book')) : null,
      body: Column(
        children: [
          Row(
            children: [
              IconButton(tooltip: 'Previous day', icon: const Icon(Icons.chevron_left), onPressed: () => _go(-1)),
              Expanded(child: Center(child: Text(dayLabel(_day, _today), style: Theme.of(context).textTheme.titleMedium))),
              IconButton(tooltip: 'Next day', icon: const Icon(Icons.chevron_right), onPressed: () => _go(1)),
            ],
          ),
          Expanded(
            child: RefreshIndicator(
              onRefresh: _load,
              child: ListView(
                padding: const EdgeInsets.only(bottom: 88),
                children: [
                  if (_notice != null) Padding(padding: const EdgeInsets.fromLTRB(12, 0, 12, 8), child: Card(color: Theme.of(context).colorScheme.primaryContainer, child: Padding(padding: const EdgeInsets.all(12), child: Text(_notice!)))),
                  if (_error != null) Padding(padding: const EdgeInsets.fromLTRB(12, 0, 12, 8), child: ErrorBanner(_error!)),
                  if (_items == null && _error == null) const Padding(padding: EdgeInsets.all(24), child: Center(child: CircularProgressIndicator())),
                  if (_items != null && _items!.isEmpty) const Padding(padding: EdgeInsets.all(24), child: Center(child: Text('No appointments on this day.'))),
                  for (final a in _items ?? const <AppointmentInfo>[])
                    ListTile(
                      leading: Text(_hm(a.startsAt), style: Theme.of(context).textTheme.titleMedium),
                      title: Text(a.patientName ?? 'Patient'),
                      subtitle: Text([AppointmentInfo.statusText(a.status), if (a.mrn != null) a.mrn!, if ((a.reason ?? '').isNotEmpty) a.reason!].join(' · ')),
                      trailing: _busyId == a.id
                          ? const SizedBox(width: 24, height: 24, child: CircularProgressIndicator(strokeWidth: 2))
                          : _Actions(actions: a.actions(mayManage: mayManage, mayCheckIn: mayCheckIn), disabled: _busyId != null, onAction: (act) => _act(a, act)),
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

class _Actions extends StatelessWidget {
  const _Actions({required this.actions, required this.disabled, required this.onAction});

  final List<(String, String)> actions;
  final bool disabled;
  final void Function(String action) onAction;

  @override
  Widget build(BuildContext context) {
    if (actions.isEmpty) return const SizedBox.shrink();
    final primary = actions.first;
    final more = actions.skip(1).toList();
    return Row(mainAxisSize: MainAxisSize.min, children: [
      FilledButton.tonal(onPressed: disabled ? null : () => onAction(primary.$1), child: Text(primary.$2)),
      if (more.isNotEmpty)
        PopupMenuButton<String>(
          tooltip: 'More',
          enabled: !disabled,
          onSelected: onAction,
          itemBuilder: (_) => [for (final m in more) PopupMenuItem(value: m.$1, child: Text(m.$2))],
        ),
    ]);
  }
}

class _ReasonDialog extends StatefulWidget {
  const _ReasonDialog({required this.name});

  final String name;

  @override
  State<_ReasonDialog> createState() => _ReasonDialogState();
}

class _ReasonDialogState extends State<_ReasonDialog> {
  final _c = TextEditingController();

  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final reason = _c.text.trim();
    return AlertDialog(
      title: Text('Cancel the appointment for ${widget.name}?'),
      content: TextField(controller: _c, autofocus: true, maxLength: 500, decoration: const InputDecoration(labelText: 'Reason', helperText: 'At least 3 characters'), onChanged: (_) => setState(() {})),
      actions: [TextButton(onPressed: () => Navigator.pop(context), child: const Text('Keep it')), FilledButton(onPressed: reason.length >= 3 ? () => Navigator.pop(context, reason) : null, child: const Text('Cancel appointment'))],
    );
  }
}

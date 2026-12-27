import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/session.dart';
import '../../core/ui.dart';
import '../queues/queue_repository.dart';
import '../vitals/vitals_screen.dart' show stamp;
import 'appointment_repository.dart';
import 'book_appointment_screen.dart';
import 'online_booking_repository.dart';
import 'online_bookings_screen.dart';
import 'queue_choice_dialog.dart';

/// The time on a clock, as the desk says it.
String clock(DateTime t) => '${t.toLocal().hour.toString().padLeft(2, '0')}:${t.toLocal().minute.toString().padLeft(2, '0')}';

/// Where an appointment stands, in a coloured word.
Pill appointmentPill(String status) {
  final (tone, icon) = switch (status) {
    'requested' => (SaloraColors.amber, Icons.schedule),
    'confirmed' => (SaloraColors.info, Icons.event_available),
    'checked_in' || 'in_progress' => (SaloraColors.brandStrong, Icons.how_to_reg_outlined),
    'completed' => (SaloraColors.green, Icons.check),
    'cancelled' || 'no_show' => (SaloraColors.red, Icons.close),
    _ => (SaloraColors.muted, Icons.info_outline),
  };
  return Pill(AppointmentInfo.statusText(status), tone, icon: icon);
}

String dayLabel(DateTime d, DateTime today) {
  final a = DateTime(d.year, d.month, d.day);
  final t = DateTime(today.year, today.month, today.day);
  final diff = a.difference(t).inDays;
  final text = '${a.year}-${a.month.toString().padLeft(2, '0')}-${a.day.toString().padLeft(2, '0')}';
  return switch (diff) { 0 => 'Today · $text', 1 => 'Tomorrow · $text', -1 => 'Yesterday · $text', _ => text };
}

/// One day's appointments with what staff can do next: confirm a request, check an arrival in, cancel, or mark a no-show. Times that patients booked
/// online stand among them until they are appointments themselves, and the top of the page says how many wait on any day.
class AppointmentListScreen extends StatefulWidget {
  const AppointmentListScreen({super.key, this.repository, this.queueRepository, this.bookings, this.now});

  final AppointmentRepository? repository;
  final QueueRepository? queueRepository;
  final OnlineBookingRepository? bookings;
  final DateTime Function()? now;

  @override
  State<AppointmentListScreen> createState() => _AppointmentListScreenState();
}

class _AppointmentListScreenState extends State<AppointmentListScreen> {
  late DateTime _day = (widget.now ?? DateTime.now)();
  List<AppointmentInfo>? _items;
  List<OnlineBooking>? _online;
  bool _onlineFailed = false;
  String? _error;
  String? _notice;
  String? _busyId;
  int _loadId = 0;

  AppointmentRepository get _repo => widget.repository ?? AppointmentRepository(context.read<Session>().api);
  QueueRepository get _queues => widget.queueRepository ?? QueueRepository(context.read<Session>().api);
  OnlineBookingRepository get _bookings => widget.bookings ?? OnlineBookingRepository(context.read<Session>().api);
  DateTime get _today => (widget.now ?? DateTime.now)();

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _loadOnline(int mine) async {
    try {
      final all = await _bookings.open();
      if (mounted && mine == _loadId) {
        setState(() {
          _online = all;
          _onlineFailed = false;
        });
      }
    } catch (_) {
      if (mounted && mine == _loadId) setState(() => _onlineFailed = true);
    }
  }

  Future<void> _back(String? said) async {
    if (!mounted) return;
    if (said != null) setState(() => _notice = said);
    await _load(keepMessages: true);
  }

  /// [keepMessages]: after an action its result stays on screen while the list refreshes.
  Future<void> _load({bool keepMessages = false}) async {
    final mine = ++_loadId;
    _loadOnline(mine);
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

  Future<void> _pickDay() async {
    final d = await showDatePicker(context: context, initialDate: _day, firstDate: DateTime(2000), lastDate: _today.add(const Duration(days: 730)));
    if (d == null || !mounted) return;
    setState(() => _day = d);
    _load();
  }

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    final mayManage = session.can('appointments.manage');
    final mayCheckIn = session.can('queues.manage');
    final online = _online ?? const <OnlineBooking>[], waiting = bookingsWaiting(online, answers: answersBookings(session));
    final booked = [for (final b in online) if (DateUtils.isSameDay(b.startsAt, _day)) b];
    // One list in the order of the clock, whichever way a time was booked.
    final rows = <(DateTime, RowCard)>[
      for (final b in booked) (b.startsAt, bookingRow(context, b, repository: widget.bookings, onBack: _back)),
      for (final a in _items ?? const <AppointmentInfo>[])
        (
          a.startsAt,
          RowCard(
            leading: TimeTag(clock(a.startsAt)),
            title: a.patientName ?? 'Patient',
            text: [if (a.mrn != null) a.mrn!, if ((a.reason ?? '').isNotEmpty) a.reason!].join(' · '),
            pills: [appointmentPill(a.status)],
            actions: _busyId == a.id ? const [buttonSpinner] : _buttons(a.actions(mayManage: mayManage, mayCheckIn: mayCheckIn), a),
          ),
        ),
    ]..sort((a, b) => a.$1.compareTo(b.$1));
    return WorkScreen(
      title: 'Appointments',
      icon: Icons.add,
      label: 'Book',
      onPressed: mayManage ? _book : null,
      body: Column(
        children: [
          Container(
            margin: Desk.of(context) ? const EdgeInsets.fromLTRB(ScreenList.deskEdge, 0, ScreenList.deskEdge, 8) : null,
            alignment: Desk.of(context) ? Alignment.centerLeft : null,
            child: Material(
            color: Colors.white,
            shape: Desk.of(context) ? const StadiumBorder(side: BorderSide(color: SaloraColors.line)) : const Border(bottom: BorderSide(color: SaloraColors.line)),
            child: SizedBox(width: Desk.of(context) ? 380 : null, child: Row(
              children: [
                IconButton(tooltip: 'Previous day', icon: const Icon(Icons.chevron_left), onPressed: () => _go(-1)),
                Expanded(
                  child: TextButton.icon(
                    onPressed: _pickDay,
                    icon: const Icon(Icons.calendar_month_outlined, size: 20),
                    label: Text(dayLabel(_day, _today), textAlign: TextAlign.center, style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w700)),
                  ),
                ),
                IconButton(tooltip: 'Next day', icon: const Icon(Icons.chevron_right), onPressed: () => _go(1)),
              ],
            )),
            ),
          ),
          Expanded(
            child: ScreenList(
              onRefresh: _load,
              underButton: true,
              wide: true,
              children: [
                if (_notice != null) Notice(_notice!),
                if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
                if (_onlineFailed) ...[
                  const Notice('Online bookings could not be loaded, so some may be missing here.', icon: Icons.error_outline, tone: SaloraColors.amber),
                  Align(alignment: Alignment.centerLeft, child: TextButton(onPressed: () => _loadOnline(_loadId), child: const Text('Try again'))),
                ],
                if (waiting != null)
                  Padding(
                    padding: const EdgeInsets.only(bottom: 12),
                    child: RowCard(
                      edge: SaloraColors.amber,
                      leading: const ToneIcon(Icons.phone_iphone, SaloraColors.amber),
                      title: waiting,
                      text: 'The first is ${stamp(online.firstWhere((b) => b.toAnswer || b.toMatch).startsAt)}. Tap to see them all.',
                      onTap: () async {
                        await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => OnlineBookingsScreen(repository: widget.bookings)));
                        if (mounted) await _load(keepMessages: true);
                      },
                    ),
                  ),
                if (_items == null && _error == null) const Placeholders(),
                if (_items != null && rows.isEmpty) const Empty(icon: Icons.event_available_outlined, title: 'No appointments on this day.'),
                Rows(leadingHead: 'Time', titleHead: 'Patient', stateHead: 'State', children: [
                  for (final r in rows) r.$2,
                ]),
              ],
            ),
          ),
        ],
      ),
    );
  }

  /// The usual next step as a button; the rest in a menu.
  List<Widget> _buttons(List<(String, String)> actions, AppointmentInfo a) => [
        if (actions.length > 1)
          PopupMenuButton<String>(
            tooltip: 'More',
            enabled: _busyId == null,
            onSelected: (act) => _act(a, act),
            itemBuilder: (_) => [for (final m in actions.skip(1)) PopupMenuItem(value: m.$1, child: Text(m.$2))],
          ),
        if (actions.isNotEmpty) FilledButton.tonal(onPressed: _busyId != null ? null : () => _act(a, actions.first.$1), child: Text(actions.first.$2)),
      ];
}

/// When it starts: the first thing the desk looks for.
class TimeTag extends StatelessWidget {
  const TimeTag(this.text, {super.key});

  final String text;

  @override
  Widget build(BuildContext context) => Container(
        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 12),
        decoration: BoxDecoration(color: SaloraColors.brandSoft, borderRadius: BorderRadius.circular(12)),
        child: Text(text, style: Theme.of(context).textTheme.titleMedium?.copyWith(color: SaloraColors.brandStrong, fontWeight: FontWeight.w700)),
      );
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

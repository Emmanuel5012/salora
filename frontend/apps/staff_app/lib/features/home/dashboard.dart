import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../../l10n/tr.dart';
import '../appointments/appointment_list_screen.dart' show TimeTag, appointmentPill, clock;
import '../appointments/appointment_repository.dart';
import '../appointments/book_appointment_screen.dart';
import '../appointments/online_bookings_screen.dart';
import '../billing/billing_repository.dart';
import '../billing/invoice_list_screen.dart' show invoicePill;
import '../billing/invoice_screen.dart';
import '../billing/money.dart';
import '../inventory/inventory_screen.dart';
import '../emergency/emergency_repository.dart' show triageColours;
import '../emergency/emergency_screens.dart' show triagePill;
import '../theatre/theatre_screen.dart' show isLate;
import '../imaging/imaging_screens.dart' show imagingRows;
import '../lab/lab_repository.dart';
import '../lab/lab_request_screen.dart';
import '../lab/lab_screens.dart' show labPriorityPill, labStatusPill;
import '../patients/register_patient_screen.dart';
import '../pharmacy/pharmacy_repository.dart';
import '../pharmacy/prescription_screen.dart';
import '../queues/queue_board_screen.dart';
import '../queues/queue_repository.dart';
import '../reports/report_repository.dart' show visitKind;
import '../reports/reports_screen.dart';
import '../staff/person_screen.dart';
import '../staff/staff_parts.dart' show shiftIcon;
import '../staff/staff_repository.dart' show dayInText, hour, sameDay, shiftKindText;
import '../staff/staff_screen.dart';
import '../wards/ward_board_screen.dart';
import '../vitals/vitals_screen.dart' show stamp;
import 'dashboard_model.dart';
import 'workspace.dart';

/// What the person's day looks like, first thing they see on a computer. What is on it follows from what they may do: the front desk sees arrivals, a
/// pharmacist prescriptions, a cashier what is still to collect, an administrator the whole hospital. Every number comes from the server.
class Dashboard extends StatefulWidget {
  const Dashboard({super.key, required this.again, this.now});

  /// Rings when the person comes back here from another screen.
  final Listenable again;
  final DateTime Function()? now;

  @override
  State<Dashboard> createState() => _DashboardState();
}

class _DashboardState extends State<Dashboard> {
  late final _m = DashboardModel(context.read<Session>(), now: widget.now)..load();
  bool _refreshing = false;

  @override
  void initState() {
    super.initState();
    widget.again.addListener(_again);
  }

  @override
  void dispose() {
    widget.again.removeListener(_again);
    _m.dispose();
    super.dispose();
  }

  void _again() => _m.load(again: true);

  Future<void> _refresh() async {
    setState(() => _refreshing = true);
    await _m.load();
    if (mounted) setState(() => _refreshing = false);
  }

  /// [place] is the part of the menu the screen belongs to, so the menu marks it. Without one, Home stays marked.
  void _show(String? place, Widget screen) => Navigator.of(context).push(MaterialPageRoute<void>(settings: RouteSettings(name: place), builder: (_) => screen));
  void _go(String id) => Workspace.of(context)?.go(id);

  @override
  Widget build(BuildContext context) => Scaffold(
        body: ListenableBuilder(
          listenable: _m,
          builder: (context, _) {
            final session = context.watch<Session>();
            // Someone who runs the hospital starts with the overview; everyone else with the work in front of them.
            final runs = session.can('reports.view') && session.can('facilities.manage');
            final desk = session.can('appointments.manage') && !session.can('encounters.manage');
            final work = [
              if (_m.lab.shown && !runs) _lab(),
              if (_m.imaging.shown && !runs) _imaging(),
              if (_m.prescriptions.shown && !runs) _prescriptions(),
              if (desk && _m.appointments.shown) _appointments(),
              if (_m.queues.shown) _waiting(),
              if (!desk && _m.appointments.shown) _appointments(),
              if (_m.owed.shown && !runs) _toCollect(),
              if (_m.staffToday.shown && !runs) _staffToday(),
            ];
            final main = [
              if (runs && _m.overview.shown) _overview(),
              ...work,
              if (!runs && _m.overview.shown) _overview(),
            ];
            final side = [
              if (_m.critical.shown && (_m.critical.error != null || (_m.critical.value ?? const []).isNotEmpty)) _critical(),
              if (_m.emergency.shown) _emergency(),
              if (_m.theatre.shown) _theatre(),
              if (_m.beds.shown) _beds(),
              if (_m.taken.shown) _taken(),
              if (_m.lowStock.shown) _lowStock(),
              if (_m.mine.shown && (_m.mine.value?.next != null || _m.mine.value?.clock.since != null)) _mine(),
            ];
            return ScreenList(wide: true, children: [
              const SizedBox(height: 16),
              _band(session),
              const SizedBox(height: 16),
              if (!_m.hasAny) Empty(icon: Icons.hourglass_empty, title: tr(context).noScreens),
              Figures(_figures()),
              Sides(main: main.isEmpty ? side : main, side: main.isEmpty ? const [] : side),
            ]);
          },
        ),
      );

  // ------------------------------------------------------------------ the top

  Widget _band(Session session) {
    final style = Theme.of(context).textTheme;
    final light = FilledButton.styleFrom(backgroundColor: Colors.white, foregroundColor: SaloraColors.brandStrong);
    return Container(
      padding: const EdgeInsets.fromLTRB(24, 18, 18, 18),
      decoration: BoxDecoration(gradient: SaloraColors.band, borderRadius: BorderRadius.circular(SaloraRadius.panel)),
      child: Wrap(alignment: WrapAlignment.spaceBetween, crossAxisAlignment: WrapCrossAlignment.center, spacing: 16, runSpacing: 12, children: [
        Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
          Semantics(header: true, child: Text(tr(context).homeHello(session.userName ?? ''), style: style.headlineSmall?.copyWith(color: Colors.white, fontWeight: FontWeight.w700))),
          Text(MaterialLocalizations.of(context).formatFullDate((widget.now ?? DateTime.now)()), style: style.bodyLarge?.copyWith(color: Colors.white)),
        ]),
        Wrap(spacing: 10, runSpacing: 10, crossAxisAlignment: WrapCrossAlignment.center, children: [
          if (session.can('patients.register')) FilledButton.icon(style: light, onPressed: () => _show('patients', const RegisterPatientScreen()), icon: const Icon(Icons.person_add_alt_1), label: const Text('Register patient')),
          if (session.can('appointments.manage')) FilledButton.icon(style: light, onPressed: () => _show('appointments', BookAppointmentScreen(now: widget.now)), icon: const Icon(Icons.event_available_outlined), label: const Text('Book appointment')),
          SizedBox(
            width: 48,
            child: _refreshing
                ? const Center(child: SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 2.5, color: Colors.white, semanticsLabel: 'Refreshing')))
                : IconButton(tooltip: 'Refresh the numbers', color: Colors.white, icon: const Icon(Icons.refresh), onPressed: _refresh),
          ),
        ]),
      ]),
    );
  }

  // ------------------------------------------------------------------ the numbers

  List<Widget> _figures() {
    final session = context.read<Session>();
    return [
      if (_m.queues.shown)
        _figure(_m.queues, Icons.groups_outlined, SaloraColors.accent, 'Waiting now', (qs) {
          final all = [for (final q in qs) ...q.entries];
          final urgent = all.where((e) => e.status == 'waiting' && e.priority == 'emergency').length;
          return ('${all.where((e) => e.status == 'waiting').length}', urgent > 0 ? '$urgent ${urgent == 1 ? 'emergency' : 'emergencies'}' : '${all.where((e) => e.status == 'in_service').length} being seen', urgent > 0);
        }, () => _go('queues')),
      if (_m.appointments.shown)
        _figure(_m.appointments, Icons.event_available_outlined, SaloraColors.info, 'Appointments today', (list) {
          final real = list.where((a) => a.status != 'cancelled').toList();
          final ask = real.where((a) => a.status == 'requested').length;
          return ('${real.length}', ask > 0 ? '$ask to confirm' : '${real.where((a) => a.status == 'checked_in').length} arrived', false);
        }, () => _go('appointments')),
      if (_m.online.shown)
        _figure(_m.online, Icons.phone_iphone, SaloraColors.amber, 'Online bookings waiting', (list) {
          final answer = list.where((b) => b.toAnswer).length, match = list.where((b) => b.toMatch).length;
          return ('${answer + match}', answer + match == 0 ? 'None to confirm' : [if (answer > 0) '$answer to confirm', if (match > 0) '$match to match'].join(', '), false);
        }, () => _show('appointments', const OnlineBookingsScreen())),
      if (_m.lab.shown)
        _figure(_m.lab, Icons.science_outlined, SaloraColors.info, 'Lab requests open', (l) => ('${l.open}', l.overdue > 0 ? '${l.overdue} overdue' : 'None overdue', l.overdue > 0), () => _go('laboratory')),
      if (_m.imaging.shown)
        _figure(_m.imaging, Icons.sensor_occupied_outlined, SaloraColors.accent, 'Imaging requests open', (p) {
          final examine = p.counts['examine'] ?? 0, write = (p.counts['report'] ?? 0) + (p.counts['sign'] ?? 0);
          return ('${p.counts['open'] ?? p.rows.length}', '$examine to examine, $write to report', false);
        }, () => _go('radiology')),
      if (_m.prescriptions.shown)
        _figure(_m.prescriptions, Icons.local_pharmacy_outlined, SaloraColors.green, 'Prescriptions to check', (list) => ('${list.where((r) => r.status == 'issued').length}${list.length >= 100 ? '+' : ''}', '${list.where((r) => r.status == 'verified').length} ready to dispense', false), () => _go('pharmacy')),
      if (_m.owed.shown)
        _figure(_m.owed, Icons.receipt_long_outlined, SaloraColors.amber, 'Invoices to collect', (o) => ('${o.rows.length}${o.rows.length >= 100 ? '+' : ''}', '${o.rows.length >= 100 ? 'Newest 100: ' : ''}${formatNaira(o.minor)} due', false), () => _go('billing')),
      if (_m.taken.shown) _figure(_m.taken, Icons.payments_outlined, SaloraColors.green, 'Received today', (t) => (formatNaira(t.fold(0, (s, r) => s + r.$2)), t.isEmpty ? 'No payments yet' : 'All payment methods', false), () => _show('reports', const ReportsScreen(part: 'money'))),
      if (_m.beds.shown)
        _figure(_m.beds, Icons.bed_outlined, SaloraColors.brand, 'Beds occupied', (w) {
          final taken = w.fold(0, (s, x) => s + x.occupied), all = w.fold(0, (s, x) => s + x.total);
          return ('$taken of $all', '${w.fold(0, (s, x) => s + x.free)} free', false);
        }, () => _go('wards')),
      if (_m.toApprove.shown)
        _figure(_m.toApprove, Icons.approval_outlined, SaloraColors.brand, 'Supplies to approve', (w) => ('${w.requests + w.orders}', w.requests + w.orders == 0 ? 'Nothing waits for you' : [if (w.requests > 0) '${w.requests} ${w.requests == 1 ? 'request' : 'requests'}', if (w.orders > 0) '${w.orders} ${w.orders == 1 ? 'order' : 'orders'}'].join(', '), false), () => _show('inventory', const InventoryScreen(part: 'buying'))),
      if (_m.staffToday.shown)
        _figure(_m.staffToday, Icons.badge_outlined, SaloraColors.brand, 'Staff here now', (d) {
          final late = d.missing((widget.now ?? DateTime.now)()).length;
          return ('${d.here}', late > 0 ? '$late not here yet' : d.planned.isEmpty ? 'No shifts planned today' : '${d.planned.length} planned today', late > 0);
        }, () => _go('staff')),
      if (_m.leaveAsked.shown)
        _figure(_m.leaveAsked, Icons.beach_access_outlined, SaloraColors.amber, 'Leave to decide', (n) => ('$n', n == 0 ? 'Nobody is waiting' : n == 1 ? 'Request waiting' : 'Requests waiting', false), () => _show('staff', const StaffScreen(part: 'leave'))),
      if (_m.expiring.shown && !session.can('encounters.manage'))
        _figure(_m.expiring, Icons.event_busy_outlined, SaloraColors.amber, 'Batches expiring soon', (e) => ('${e.soon}', e.expired > 0 ? '${e.expired} already expired' : 'Within 90 days', e.expired > 0), () => _show('inventory', const InventoryScreen(part: 'attention'))),
    ];
  }

  Widget _figure<T>(Part<T> part, IconData icon, Color tone, String label, (String, String, bool) Function(T) say, VoidCallback? onTap) {
    final v = part.value;
    final (number, note, alarm) = v != null ? say(v) : part.error != null ? ('–', 'Could not be loaded', false) : (null, null, false);
    return _Figure(icon: icon, tone: tone, label: label, number: number, note: note, alarm: alarm, onTap: onTap);
  }

  // ------------------------------------------------------------------ the lists

  Widget _waiting() => _Section('Waiting now', onAll: () => _go('queues'), part: _m.queues, show: (qs) {
        int rank(QueueEntryInfo e) => switch (e.priority) { 'emergency' => 0, 'urgent' => 1, _ => 2 };
        final list = [for (final q in qs) for (final e in q.entries) if (e.status != 'in_service') (q.queue, e)]..sort((a, b) => rank(a.$2) != rank(b.$2) ? rank(a.$2) - rank(b.$2) : a.$2.ticket - b.$2.ticket);
        if (qs.isEmpty) return const Empty(icon: Icons.format_list_numbered, title: 'No queue is open.');
        if (list.isEmpty) return const Empty(icon: Icons.chair_outlined, title: 'Nobody is waiting.');
        return Rows(leadingHead: 'Ticket', titleHead: 'Patient', stateHead: 'State', children: [
          for (final (q, e) in list.take(6))
            RowCard(
              edge: priorityEdge(e.priority),
              leading: Ticket(e.ticket),
              title: e.patientName ?? 'Patient',
              text: [if (e.mrn != null) e.mrn!, q.name].join(' · '),
              pills: queuePills(e),
              onTap: () => _show('queues', QueueBoardScreen(queue: q)),
            ),
        ]);
      });

  Widget _appointments() => _Section('Still to come today', onAll: () => _go('appointments'), part: _m.appointments, show: (all) {
        final list = all.where((a) => const {'requested', 'confirmed'}.contains(a.status)).toList();
        if (list.isEmpty) return Empty(icon: Icons.event_available_outlined, title: all.isEmpty ? 'No appointments today.' : 'No more appointments today.');
        return Rows(leadingHead: 'Time', titleHead: 'Patient', stateHead: 'State', children: [
          for (final AppointmentInfo a in list.take(6))
            RowCard(leading: TimeTag(clock(a.startsAt)), title: a.patientName ?? 'Patient', text: [if (a.mrn != null) a.mrn!, if ((a.reason ?? '').isNotEmpty) a.reason!].join(' · '), pills: [appointmentPill(a.status)], onTap: () => _go('appointments')),
        ]);
      });

  Widget _prescriptions() => _Section('Prescriptions waiting', onAll: () => _go('pharmacy'), part: _m.prescriptions, show: (list) {
        if (list.isEmpty) return const Empty(icon: Icons.local_pharmacy_outlined, title: 'No prescriptions are waiting.');
        return Rows(titleHead: 'Patient', stateHead: 'Next step', trailingHead: 'Items', children: [
          for (final PrescriptionRow r in list.take(8))
            RowCard(
              leading: Initials(r.patientName ?? 'Patient', person: true),
              title: r.patientName ?? 'Patient',
              text: [if (r.mrn != null) r.mrn!, if (r.createdAt != null) stamp(r.createdAt!)].join(' · '),
              pills: [r.status == 'verified' ? const Pill('Ready to dispense', SaloraColors.green, icon: Icons.check) : const Pill('To check', SaloraColors.amber, icon: Icons.schedule)],
              trailing: Text('${r.itemCount}', style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
              onTap: () => _show('pharmacy', PrescriptionScreen(prescriptionId: r.id)),
            ),
        ]);
      });

  Widget _toCollect() => _Section('To collect', onAll: () => _go('billing'), part: _m.owed, show: (o) {
        if (o.rows.isEmpty) return const Empty(icon: Icons.receipt_long_outlined, title: 'Nothing is waiting to be collected.');
        return Rows(titleHead: 'Patient', stateHead: 'State', trailingHead: 'Due', children: [
          for (final InvoiceRow r in o.rows.take(8))
            RowCard(title: r.patientName ?? 'Patient', text: [if (r.mrn != null) r.mrn!, r.number ?? 'Draft'].join(' · '), pills: [invoicePill(r)], trailing: Text(formatNaira(r.balanceMinor), style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w700)), onTap: () => _show('billing', InvoiceScreen(invoiceId: r.id))),
        ]);
      });

  Widget _lab() => _Section('Laboratory requests', onAll: () => _go('laboratory'), part: _m.lab, show: (l) {
        if (l.rows.isEmpty) return const Empty(icon: Icons.science_outlined, title: 'No laboratory requests are open.');
        return Rows(titleHead: 'Patient', stateHead: 'State', children: [
          for (final LabRequestSummary r in l.rows.take(10))
            RowCard(
              edge: r.priority == 'stat' ? SaloraColors.red : r.priority == 'urgent' ? SaloraColors.amber : null,
              title: r.patientName ?? r.number ?? 'Request',
              text: [if (r.mrn != null) r.mrn!, if (r.patientName != null && r.number != null) r.number!, if (r.createdAt != null) stamp(r.createdAt!)].join(' · '),
              pills: [labStatusPill(r.status), if (r.priority != 'routine') labPriorityPill(r.priority)],
              onTap: () => _show('laboratory', LabRequestScreen(requestId: r.id)),
            ),
        ]);
      });

  Widget _imaging() => _Section('X-ray and scans', onAll: () => _go('radiology'), part: _m.imaging, show: (p) => p.rows.isEmpty
      ? const Empty(icon: Icons.sensor_occupied_outlined, title: 'No imaging requests are open.')
      : imagingRows(context, p.rows.take(10).toList(), now: (widget.now ?? DateTime.now)(), place: 'radiology', onBack: (_) async => _again()));

  Widget _staffToday() => _Section('Planned today', onAll: () => _go('staff'), part: _m.staffToday, show: (d) => d.planned.isEmpty
      ? const Empty(icon: Icons.event_busy_outlined, title: 'No shifts are planned for today.')
      : todayRows(d.planned.take(10).toList(), (widget.now ?? DateTime.now)(), onOpen: (id) => _show('staff', PersonScreen(personId: id))));

  // ------------------------------------------------------------------ beside the lists

  Widget _critical() {
    final list = _m.critical.value ?? const <CriticalResult>[];
    return Panel(color: SaloraColors.redSoft, children: [
      const PanelTitle('Critical results waiting'),
      // When they could not be asked for, that is said. Silence would read as "there are none".
      if (_m.critical.error != null) ErrorBanner(friendlyError(_m.critical.error!)),
      for (final r in list.take(4)) IconLine(Icons.warning_amber_rounded, '${r.patientName ?? 'Patient'}: ${r.summary}', tone: SaloraColors.red),
      if (list.length > 4) Padding(padding: const EdgeInsets.only(top: 8), child: Text('and ${list.length - 4} more')),
      const SizedBox(height: 12),
      FilledButton(style: FilledButton.styleFrom(backgroundColor: SaloraColors.red), onPressed: () => _go('critical'), child: const Text('See them')),
    ]);
  }

  Widget _emergency() => _Side('Emergency department', part: _m.emergency, onAll: () => _go('emergency'), show: (all) {
        int count(String status) => all.where((r) => r.status == status).length;
        final triage = count('waiting_triage'), resus = all.where((r) => r.resusSince != null).length;
        final colours = [for (final (c, _, _) in triageColours) (c, all.where((r) => r.colour == c).length)].where((c) => c.$2 > 0);
        return [
          if (resus > 0) Notice(resus == 1 ? 'A resuscitation is under way' : '$resus resuscitations are under way', icon: Icons.monitor_heart_outlined, tone: SaloraColors.red),
          if (triage > 0) Notice('$triage not triaged yet', icon: Icons.priority_high, tone: SaloraColors.red),
          Amount('Triaged and waiting', '${count('waiting')}'),
          Amount('Being treated', '${count('in_treatment')}'),
          if (colours.isNotEmpty) ...[
            const SizedBox(height: 8),
            Wrap(spacing: 6, runSpacing: 6, children: [for (final (c, n) in colours) triagePill(c, count: n)]),
          ],
        ];
      });

  Widget _theatre() => _Side('Operating theatre', part: _m.theatre, onAll: () => _go('theatre'), show: (d) {
        final now = DateTime.now(), all = [...d.operations, ...d.earlier];
        final running = all.where((o) => o.status == 'in_progress').toList(), waking = all.where((o) => o.step == 'in_recovery').length;
        final planned = d.operations.where((o) => o.planned).toList(), mine = planned.where((o) => o.mine).firstOrNull, consent = planned.where((o) => o.step == 'consent').length;
        return [
          if (consent > 0) Notice(consent == 1 ? 'A consent is missing today' : '$consent consents are missing today', icon: Icons.draw_outlined, tone: SaloraColors.amber),
          Amount('Under way', '${running.length}'),
          Amount('In recovery', '$waking'),
          Amount('Still to come today', '${planned.length}'),
          if (mine != null) IconLine(Icons.person_outline, 'You are planned at ${hour(mine.starts)}: ${mine.what}${isLate(mine, now) ? ' (later than planned)' : ''}', tone: SaloraColors.brandStrong),
        ];
      });

  Widget _beds() => _Side('Beds by ward', part: _m.beds, show: (wards) => [
        if (wards.isEmpty) const Text('No beds have been set up yet.'),
        for (final w in wards)
          MergeSemantics(
            child: Semantics(
              button: true,
              child: InkWell(
                onTap: () => _show('wards', WardBoardScreen(wardId: w.id)),
                borderRadius: BorderRadius.circular(SaloraRadius.field),
                child: Padding(
                  padding: const EdgeInsets.symmetric(vertical: 7),
                  child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    Row(children: [
                      Expanded(child: Text(w.name)),
                      const SizedBox(width: 12),
                      Text('${w.occupied} of ${w.total}', style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
                      const Icon(Icons.chevron_right, size: 20, color: SaloraColors.muted),
                    ]),
                    const SizedBox(height: 5),
                    Fraction(w.occupied / w.total),
                    const SizedBox(height: 4),
                    Text('${w.free} free${w.other > 0 ? ' · ${w.other} being cleaned or out of use' : ''}', style: Theme.of(context).textTheme.bodySmall?.copyWith(color: SaloraColors.muted)),
                  ]),
                ),
              ),
            ),
          ),
      ]);

  Widget _taken() => _Side('Received today', part: _m.taken, show: (t) => [
        if (t.isEmpty) const Text('No payments have been received today.'),
        if (t.isNotEmpty) Bars([for (final r in [...t]..sort((a, b) => b.$2 - a.$2)) (methodLabel(r.$1), r.$2)], show: (v) => formatNaira(v.round())),
      ]);

  Widget _mine() => _Side('My work', onAll: () => _go('mywork'), part: _m.mine, show: (v) {
        final now = (widget.now ?? DateTime.now)(), s = v.next, since = v.clock.since;
        return [
          since != null ? IconLine(Icons.check, 'At work since ${sameDay(since, now) ? '' : 'yesterday '}${hour(since)}', tone: SaloraColors.green) : const IconLine(Icons.login, 'Not clocked in', tone: SaloraColors.muted),
          if (s != null) IconLine(shiftIcon(s.kind), '${s.starts.isAfter(now) ? 'Next shift' : 'This shift'}: ${dayInText(s.starts, now)}, ${s.hours} (${shiftKindText(s.kind).toLowerCase()})'),
        ];
      });

  Widget _lowStock() => _Side('Running low', onAll: () => _show('inventory', const InventoryScreen(part: 'attention')), part: _m.lowStock, show: (items) => [
        if (items.isEmpty) const Text('Nothing is at or below its reorder level.'),
        for (final i in items.take(6)) Amount(i.name, '${i.onHand} left (reorder at ${i.level})'),
        if (items.length > 6) Padding(padding: const EdgeInsets.only(top: 8), child: Text('and ${items.length - 6} more')),
      ]);

  Widget _overview() => _Side('The last 30 days', part: _m.overview, onAll: () => _go('reports'), show: (r) {
        List<(String, num)> rows(String key, String name, String Function(String) say) =>
            [for (final x in (r[key] as List? ?? const [])) (say('${(x as Map)[name]}'), x['count'] as num? ?? 0)]..sort((a, b) => b.$2.compareTo(a.$2));
        final appointments = rows('appointments_by_status', 'status', AppointmentInfo.statusText);
        final visits = rows('encounters_by_type', 'type', visitKind);
        final stays = Map<String, dynamic>.from(r['admissions'] as Map? ?? const {}), er = Map<String, dynamic>.from(r['emergency'] as Map? ?? const {});
        final small = Theme.of(context).textTheme.titleSmall?.copyWith(color: SaloraColors.muted, fontWeight: FontWeight.w600);
        Widget chart(String title, List<(String, num)> data) => Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [Text(title, style: small), const SizedBox(height: 4), if (data.isEmpty) const Text('None in this time.') else Bars(data)]);
        return [
          Pair(chart('Appointments', appointments), chart('Visits', visits), gap: 32),
          const Divider(height: 28),
          Pair(
            gap: 32,
            Column(children: [Amount('Admitted', '${stays['admitted'] ?? 0}'), Amount('Discharged', '${stays['discharged'] ?? 0}')]),
            Column(children: [
              if (stays['average_length_of_stay_hours'] != null) Amount('Average stay', stayLength(stays['average_length_of_stay_hours'] as num)),
              Amount('Emergency visits', '${er['visits'] ?? 0}'),
              if (er['average_wait_to_treatment_minutes'] != null) Amount('Average wait to treatment', '${(er['average_wait_to_treatment_minutes'] as num).round()} min'),
            ]),
          ),
        ];
      });

}

/// One number, what it counts, and the part of it that matters most. A number never counts up or flashes: it is either there or not there yet.
class _Figure extends StatelessWidget {
  const _Figure({required this.icon, required this.tone, required this.label, required this.number, required this.note, required this.alarm, required this.onTap});

  final IconData icon;
  final Color tone;
  final String label;

  /// Null while the answer is still on its way.
  final String? number, note;
  final bool alarm;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final style = Theme.of(context).textTheme;
    Widget blank(double w, double h) => Container(width: w, height: h, margin: const EdgeInsets.symmetric(vertical: 5), decoration: BoxDecoration(color: SaloraColors.line, borderRadius: BorderRadius.circular(6)));
    return Card(
      margin: EdgeInsets.zero,
      clipBehavior: Clip.antiAlias,
      // Around the whole card, so a screen reader hears one button with its name and number.
      child: MergeSemantics(
        child: InkWell(
          onTap: onTap,
          child: Padding(
            padding: const EdgeInsets.all(16),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Row(children: [
                Icon(icon, size: 20, color: tone),
                const SizedBox(width: 8),
                Expanded(child: Text(label, style: style.bodyMedium?.copyWith(color: SaloraColors.muted, fontWeight: FontWeight.w600))),
                if (onTap != null) const Icon(Icons.chevron_right, size: 20, color: SaloraColors.muted),
              ]),
              const SizedBox(height: 8),
              if (number == null) blank(72, 24) else FittedBox(fit: BoxFit.scaleDown, child: Text(number!, style: style.headlineMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700, height: 1.2))),
              const SizedBox(height: 2),
              if (note == null)
                blank(110, 12)
              else
                Row(children: [
                  if (alarm) const Padding(padding: EdgeInsets.only(right: 5), child: Icon(Icons.warning_amber_rounded, size: 17, color: SaloraColors.red)),
                  Expanded(child: Text(note!, style: style.bodyMedium?.copyWith(color: alarm ? SaloraColors.red : SaloraColors.text, fontWeight: alarm ? FontWeight.w700 : null))),
                ]),
            ]),
          ),
        ),
      ),
    );
  }
}

/// A heading, a way to the full list, and the first lines of it.
class _Section<T> extends StatelessWidget {
  const _Section(this.title, {required this.part, required this.show, this.onAll});

  final String title;
  final Part<T> part;
  final Widget Function(T) show;
  final VoidCallback? onAll;

  @override
  Widget build(BuildContext context) {
    final v = part.value;
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      SectionTitle(title, onAll: onAll),
      if (v != null) show(v) else if (part.error != null) Padding(padding: const EdgeInsets.only(bottom: 16), child: ErrorBanner(friendlyError(part.error!))) else const LoadingLines(),
    ]);
  }
}

/// A titled card beside the lists.
class _Side<T> extends StatelessWidget {
  const _Side(this.title, {required this.part, required this.show, this.onAll});

  final String title;

  /// Where something can be done about it.
  final VoidCallback? onAll;
  final Part<T> part;
  final List<Widget> Function(T) show;

  @override
  Widget build(BuildContext context) {
    final v = part.value;
    return Padding(
      padding: const EdgeInsets.only(top: 8),
      child: Panel(children: [
        if (onAll == null)
          PanelTitle(title)
        else
          Row(children: [Expanded(child: PanelTitle(title)), TextButton(onPressed: onAll, child: Text('Open', semanticsLabel: 'Open: $title'))]),
        if (v != null) ...show(v) else if (part.error != null) ErrorBanner(friendlyError(part.error!)) else const LoadingLines(bare: true),
      ]),
    );
  }
}

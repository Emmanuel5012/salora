import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/api_client.dart';
import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../billing/money.dart';
import '../nursing/ward_part.dart' show openPage;
import '../vitals/vitals_screen.dart' show stamp;
import '../wards/ward_repository.dart' show ageText;
import 'appointment_list_screen.dart' show TimeTag, clock;
import 'online_booking_repository.dart';

Pill bookingPill(OnlineBooking b) => switch (b.status) {
      'unpaid' => const Pill('Booked online, waiting for payment', SaloraColors.muted, icon: Icons.hourglass_empty),
      'new' => const Pill('Booked online, not confirmed', SaloraColors.amber, icon: Icons.schedule),
      _ => const Pill('Confirmed, patient record not chosen', SaloraColors.info, icon: Icons.person_search_outlined),
    };

/// One online booking in a list. Tapping it opens the page where it is answered.
RowCard bookingRow(BuildContext context, OnlineBooking b, {bool date = false, OnlineBookingRepository? repository, required Future<void> Function(String? said) onBack}) => RowCard(
      leading: TimeTag(clock(b.startsAt)),
      title: b.who,
      text: [if (date) stamp(b.startsAt).substring(0, 10), if (b.service.isNotEmpty) b.service, if (b.note.isNotEmpty) b.note].join(' · '),
      pills: [bookingPill(b)],
      onTap: () async => onBack(await openPage(context, OnlineBookingScreen(booking: b, repository: repository))),
    );

/// "2 online bookings to confirm, 1 to match with a patient record", or null when nothing waits for the hospital. Who cannot answer them reads who does.
String? bookingsWaiting(List<OnlineBooking> all, {required bool answers}) {
  final answer = all.where((b) => b.toAnswer).length, match = all.where((b) => b.toMatch).length;
  if (answer + match == 0) return null;
  if (!answers) return answer + match == 1 ? '1 online booking waits for reception' : '${answer + match} online bookings wait for reception';
  final first = answer > 0 ? '$answer online ${answer == 1 ? 'booking' : 'bookings'} to confirm' : null;
  if (match == 0) return first;
  return first == null ? '$match online ${match == 1 ? 'booking' : 'bookings'} to match with a patient record' : '$first, $match to match with a patient record';
}

/// Times that patients picked on the website or in the patient app and that are not appointments yet, for all days together.
class OnlineBookingsScreen extends StatefulWidget {
  const OnlineBookingsScreen({super.key, this.repository});

  final OnlineBookingRepository? repository;

  @override
  State<OnlineBookingsScreen> createState() => _OnlineBookingsScreenState();
}

class _OnlineBookingsScreenState extends State<OnlineBookingsScreen> {
  List<OnlineBooking>? _all;
  String? _error, _said;

  OnlineBookingRepository get _repo => widget.repository ?? OnlineBookingRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    setState(() => _error = null);
    try {
      final all = await _repo.open();
      if (mounted) setState(() => _all = all);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  @override
  Widget build(BuildContext context) {
    final all = _all, answers = answersBookings(context.watch<Session>());
    List<Widget> part(String title, bool Function(OnlineBooking) which) {
      final some = (all ?? const <OnlineBooking>[]).where(which).toList();
      return some.isEmpty
          ? const []
          : [
              Heading('$title (${some.length})'),
              Rows(leadingHead: 'Time', titleHead: 'Who booked', stateHead: 'State', children: [
                for (final b in some)
                  bookingRow(context, b, date: true, repository: widget.repository, onBack: (said) {
                    if (mounted) setState(() => _said = said);
                    return _load();
                  }),
              ]),
            ];
    }

    return Scaffold(
      appBar: AppBar(title: const Text('Online bookings'), actions: [IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: _load), const SizedBox(width: 12)]),
      body: ScreenList(wide: true, onRefresh: _load, children: [
        if (_said != null) Notice(_said!),
        if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
        if (all == null && _error == null) const Placeholders(),
        if (all != null && all.isEmpty) const Empty(icon: Icons.phone_iphone, title: 'No online bookings are waiting.', text: 'Times that patients pick on the website or in the patient app appear here until they are appointments.'),
        if (all != null && all.isNotEmpty && !answers) const Notice.info('Reception confirms online bookings and chooses the patient record. They are appointments after that.'),
        ...part('To confirm', (b) => b.toAnswer),
        ...part('To match with a patient record', (b) => b.toMatch),
        ...part('Waiting for payment', (b) => !b.toAnswer && !b.toMatch),
      ]),
    );
  }
}

/// One online booking: confirm the time or decline it, then say which patient it is. That makes the appointment.
class OnlineBookingScreen extends StatefulWidget {
  const OnlineBookingScreen({super.key, required this.booking, this.repository, this.now = DateTime.now});

  final OnlineBooking booking;
  final OnlineBookingRepository? repository;
  final DateTime Function() now;

  @override
  State<OnlineBookingScreen> createState() => _OnlineBookingScreenState();
}

class _OnlineBookingScreenState extends State<OnlineBookingScreen> with Busy {
  late OnlineBooking _b = widget.booking;
  List<PatientMatch>? _matches;
  String? _matchError;
  bool _confirmed = false;
  final _mrn = TextEditingController();

  OnlineBookingRepository get _repo => widget.repository ?? OnlineBookingRepository(context.read<Session>().api);
  String get _when => stamp(_b.startsAt);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _look());
  }

  @override
  void dispose() {
    _mrn.dispose();
    super.dispose();
  }

  Future<void> _look() async {
    if (!_b.toMatch || !matchesBookings(context.read<Session>())) return;
    setState(() => _matchError = null);
    try {
      final found = await _repo.matches(_b.id);
      if (mounted) setState(() => _matches = found);
    } catch (e) {
      if (mounted) setState(() => _matchError = friendlyError(e));
    }
  }

  void _leave(String said) {
    if (mounted) Navigator.of(context).pop(said);
  }

  Future<void> _confirm() => run(() async {
        await _repo.confirm(_b.id);
        if (!mounted) return;
        if (!matchesBookings(context.read<Session>())) return _leave('$_when is confirmed for ${_b.who}. Reception still has to choose the patient record.');
        setState(() {
          _b = _b.confirmed();
          _confirmed = true;
        });
        await _look();
      });

  Future<void> _decline() async {
    final why = await showDialog<String>(
      context: context,
      builder: (_) => ReasonDialog(
        title: _b.toMatch ? 'Call off this booking?' : 'Decline this booking?',
        text: 'The patient is told, and the time opens for others.${_b.paid ? ' They have paid: the hospital must return the money.' : ''}',
        yes: _b.toMatch ? 'Call it off' : 'Decline',
        label: 'Reason the patient can read, no medical detail',
        max: 300,
        common: const ['The doctor is not available', 'Please choose another day', 'Please call the hospital'],
      ),
    );
    if (why == null) return;
    await run(() async {
      await _repo.decline(_b.id, why);
      _leave('The booking of ${_b.who} is ${_b.toMatch ? 'called off' : 'declined'}. The time is open again.');
    });
  }

  Future<void> _attach({PatientMatch? to}) => run(() async {
        await _repo.attach(_b.id, patientId: to?.id, mrn: to == null ? _mrn.text : null);
        _leave('$_when is now an appointment for ${to?.name ?? 'patient ${_mrn.text.trim()}'}.');
      });

  Future<void> _register() async {
    Future<bool> different() => ask(context, title: 'Is this really a new patient?', text: 'A similar patient is already registered. A second record for the same person hides allergies and earlier visits from the doctor.', yes: 'It is a different person');
    var sure = false;
    if ((_matches ?? const []).isNotEmpty) {
      if (!await different()) return;
      sure = true;
    }
    await run(() async {
      try {
        await _repo.register(_b.id, different: sure);
      } on ApiException catch (e) {
        if (e.code != 'possible_duplicates' || sure || !mounted || !await different()) rethrow;
        await _repo.register(_b.id, different: true);
      }
      _leave('${_b.who} is registered, and $_when is now an appointment.');
    });
  }

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    final answers = answersBookings(session), matches = matchesBookings(session) && _b.toMatch;
    final b = _b;
    return Scaffold(
      appBar: AppBar(title: Text(b.reference.isEmpty ? 'Online booking' : 'Booking ${b.reference}')),
      body: ScreenList(wide: true, children: [
        if (_confirmed) const Notice('The time is confirmed. Now say which patient this is: that makes the appointment.'),
        problemBanner(),
        PatientHeader(name: b.who, lines: [[ageText(b.born, widget.now()) ?? '', if (b.born.isNotEmpty) 'born ${b.born}', b.sex].where((w) => w.isNotEmpty).join(' · ')], pills: [bookingPill(b)]),
        Sides(main: [
          Panel(children: [
            const PanelTitle('What was booked'),
            IconLine(Icons.event_outlined, _when),
            if (b.service.isNotEmpty) IconLine(Icons.medical_services_outlined, b.service),
            if (b.note.isNotEmpty) IconLine(Icons.notes, b.note),
            if (b.phone.isNotEmpty) IconLine(Icons.phone_outlined, b.phone),
            if (b.priceMinor != null) IconLine(Icons.payments_outlined, '${formatNaira(b.priceMinor!)}, ${b.paid ? 'paid online' : 'not paid yet'}'),
            if (b.askedAt != null) IconLine(Icons.schedule, 'Booked online ${stamp(b.askedAt!)}'),
          ]),
          if (matches) ..._which(session),
        ], side: [
          if (!answers) const Notice.info('Reception confirms online bookings and chooses the patient record. They are appointments after that.'),
          if (answers && !matches && b.toMatch) const Notice.info('The time is confirmed. Reception still has to choose the patient record.'),
          if (b.status == 'unpaid') const Notice.info('The time is kept for a short while so that the person can pay. It can be answered after that.'),
          if (answers && b.toAnswer) ...nextSteps(context, [_button(FilledButton.icon(icon: busy ? buttonSpinner : const Icon(Icons.check), label: const Text('Confirm this time'), onPressed: busy ? null : _confirm)), _button(_no('Decline'))]),
          if (answers && b.toMatch) Panel(children: [const PanelTitle('If the visit cannot take place'), _no('Call off the booking')]),
        ]),
      ]),
    );
  }

  /// The choice of a patient record: somebody who looks similar, a number that reception knows, or a new record.
  List<Widget> _which(Session session) {
    final found = _matches;
    return [
      Panel(children: [
        const PanelTitle('Which patient is this?'),
        const Text('The person typed the name and date of birth themselves. Nobody has checked them. Look at their ID when they come.'),
        const SizedBox(height: 12),
        if (_matchError != null) ErrorBanner(_matchError!),
        if (found == null && _matchError == null) const LinearProgressIndicator(semanticsLabel: 'Looking for similar patients'),
        if (found != null && found.isEmpty) const Text('No similar patient is registered.', style: TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w600)),
        for (final m in found ?? const <PatientMatch>[])
          Padding(
            padding: const EdgeInsets.only(bottom: 8),
            child: Wrap(spacing: 12, runSpacing: 4, alignment: WrapAlignment.spaceBetween, crossAxisAlignment: WrapCrossAlignment.center, children: [
              Text.rich(TextSpan(children: [
                TextSpan(text: m.name, style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
                TextSpan(text: '\n${[m.mrn, if (m.born.isNotEmpty) 'born ${m.born}'].join(' · ')}${m.reasons.isEmpty ? '' : '\nSame: ${m.reasons.join(', ')}'}'),
              ])),
              FilledButton(onPressed: busy ? null : () => _attach(to: m), child: Text('This is the patient', semanticsLabel: '${m.name}, ${m.mrn}, is the patient')),
            ]),
          ),
        if (session.can('patients.register') && (found != null || _matchError != null))
          Padding(
            padding: const EdgeInsets.only(top: 12),
            // The main button only when nobody similar is there: a second record for the same person is the mistake to avoid.
            child: Align(alignment: Alignment.centerLeft, child: (found ?? const []).isEmpty ? FilledButton.icon(icon: const Icon(Icons.person_add_alt_1), label: const Text('Register as a new patient'), onPressed: busy ? null : _register) : OutlinedButton.icon(icon: const Icon(Icons.person_add_alt_1), label: const Text('Register as a new patient'), onPressed: busy ? null : _register)),
          ),
        const Divider(height: 28),
        const Text('Already registered under another name or number?'),
        const SizedBox(height: 12),
        Pair(
          TextField(controller: _mrn, maxLength: 30, onChanged: (_) => setState(() {}), decoration: const InputDecoration(labelText: 'Patient number (MRN)', counterText: '')),
          Align(alignment: Alignment.centerLeft, child: OutlinedButton(onPressed: busy || _mrn.text.trim().isEmpty ? null : () => _attach(), child: const Text('Use this number'))),
          below: 12,
          from: 420,
        ),
      ]),
    ];
  }

  Widget _no(String label) => TextButton(style: TextButton.styleFrom(foregroundColor: SaloraColors.red), onPressed: busy ? null : _decline, child: Text(label));

  Widget _button(Widget b) => Padding(padding: const EdgeInsets.only(bottom: 8), child: b);
}

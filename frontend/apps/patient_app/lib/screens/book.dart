import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:salora_core/api_client.dart';
import 'package:salora_core/money.dart';
import 'package:salora_core/theme.dart';

import '../models.dart';
import '../motion.dart';
import '../parts.dart';
import '../patient_api.dart';
import '../words.dart';
import 'booking.dart';

/// Booking in three short steps: when, what for, and a last look before anything is sent. The hospital confirms afterwards.
class BookScreen extends StatefulWidget {
  const BookScreen({super.key, required this.facility, this.service});

  final Facility facility;

  /// Already chosen on the hospital's page.
  final Service? service;

  @override
  State<BookScreen> createState() => _BookScreenState();
}

class _BookScreenState extends State<BookScreen> with Busy {
  static const _names = ['Time', 'Reason', 'Check'];

  final _note = TextEditingController();
  int _step = 0;
  Map<DateTime, List<Slot>>? _days;
  DateTime? _day;
  Slot? _slot;
  late Service? _service = widget.service;
  bool _consent = false;

  PatientApi get _api => context.read<PatientApi>();

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => run(_load));
  }

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    final days = byDay(await _api.slots(widget.facility.slug));
    if (!mounted) return;
    setState(() {
      _days = days;
      if (!days.containsKey(_day)) _day = days.keys.firstOrNull;
      _slot = null;
    });
  }

  void _go(int step) {
    FocusScope.of(context).unfocus();
    setState(() {
      _step = step;
      problem = null;
    });
  }

  void _next() {
    final missing = switch (_step) { 0 => _slot == null ? 'Pick a time.' : null, 1 => _service == null ? 'Choose what the visit is for.' : null, _ => _consent ? null : 'Please agree that your details are sent to the hospital.' };
    if (missing != null) return setState(() => problem = missing);
    _step < 2 ? _go(_step + 1) : _book();
  }

  Future<void> _book() => run(() async {
        final nav = Navigator.of(context);
        try {
          final v = await _api.book(widget.facility.slug, slotId: _slot!.id, serviceId: _service!.id, note: _note.text);
          await nav.pushReplacement(MaterialPageRoute<void>(builder: (_) => BookingScreen(reference: v.reference!, made: v)));
        } on ApiException catch (e) {
          if (e.code == 'slot_unavailable') {                    // someone else took it: show what is still free, and say so
            await _load();
            if (mounted) setState(() => _step = 0);
          }
          rethrow;
        }
      });

  @override
  Widget build(BuildContext context) {
    final days = _days;
    final ready = days != null && days.isNotEmpty;
    return PopScope(
      canPop: _step == 0,
      onPopInvoked: (left) {
        if (!left && !busy) _go(_step - 1);                      // back goes one step back, and nothing that was filled in is lost
      },
      child: Scaffold(
        appBar: AppBar(title: const Text('Book a time')),
        bottomNavigationBar: !ready
            ? null
            : BottomBar(
                child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                  problemBanner(),
                  FilledButton(onPressed: busy ? null : _next, child: Text(busy ? 'Please wait…' : _step < 2 ? 'Continue' : 'Book this time')),
                ]),
              ),
        body: Reading(
          child: !ready
              ? ListView(padding: const EdgeInsets.all(16), children: [
                  if (busy) waiting,
                  if (days == null && problem != null) ...[problemBanner(), Align(alignment: Alignment.centerLeft, child: TextButton(onPressed: () => run(_load), child: const Text('Try again')))],
                  if (days != null && !busy) const Empty(icon: Icons.event_busy_outlined, title: 'No free times at the moment', text: 'Please try again later, or call the hospital.'),
                ])
              : Column(children: [
                  Padding(
                    padding: const EdgeInsets.fromLTRB(16, 12, 16, 0),
                    child: Semantics(
                      label: 'Step ${_step + 1} of 3',
                      container: true,
                      child: StepsLine([for (final (n, l) in _names.indexed) (label: l, state: n < _step ? StepIs.done : n == _step ? StepIs.now : StepIs.todo)]),
                    ),
                  ),
                  Expanded(
                    child: Changes(
                      child: ListView(key: ValueKey(_step), padding: const EdgeInsets.fromLTRB(16, 0, 16, 24), children: switch (_step) { 0 => _when(days), 1 => _why(), _ => _check() }),
                    ),
                  ),
                ]),
        ),
      ),
    );
  }

  List<Widget> _when(Map<DateTime, List<Slot>> days) {
    final slots = days[_day]!;
    final doctors = {for (final s in slots) s.doctor};
    final parts = <String, List<Slot>>{};
    for (final s in slots) {
      parts.putIfAbsent(partOfDay(s.startsAt), () => []).add(s);
    }
    return [
      Text(widget.facility.name, style: Theme.of(context).textTheme.titleMedium?.copyWith(color: SaloraColors.muted)),
      const Heading('Pick a day'),
      SingleChildScrollView(
        scrollDirection: Axis.horizontal,
        child: Row(children: [
          for (final d in days.keys)
            _DayTile(
              day: d,
              free: days[d]!.length,
              chosen: d == _day,
              onTap: () => setState(() {
                _day = d;
                _slot = null;
                problem = null;
              }),
            ),
        ]),
      ),
      Heading('Pick a time on ${longDay(_day!)}'),
      if (doctors.length == 1 && doctors.first != null) IconLine(Icons.medical_services_outlined, 'With ${doctors.first}'),
      for (final MapEntry(key: part, value: free) in parts.entries) ...[
        Padding(padding: const EdgeInsets.only(top: 14, bottom: 8), child: Text(part, style: const TextStyle(fontWeight: FontWeight.w600))),
        Wrap(spacing: 8, runSpacing: 8, children: [
          for (final s in free)
            ChoiceChip(
              label: Text(s.doctor == null || doctors.length == 1 ? clock(s.startsAt) : '${clock(s.startsAt)} · ${s.doctor}'),
              selected: s.id == _slot?.id,
              onSelected: (_) => setState(() {
                _slot = s;
                problem = null;
              }),
            ),
        ]),
      ],
    ];
  }

  List<Widget> _why() => [
        const Heading('What is the visit for?'),
        for (final s in widget.facility.services)
          _Choice(
            title: s.name,
            text: _price(s),
            chosen: s.id == _service?.id,
            onTap: () => setState(() {
              _service = s;
              problem = null;
            }),
          ),
        if (widget.facility.services.isEmpty) const Text('This hospital has not listed anything that can be booked here. Please call them.'),
        const SizedBox(height: 12),
        TextField(
          controller: _note,
          maxLength: 300,
          maxLines: 2,
          decoration: const InputDecoration(labelText: 'Note for the hospital (optional)', helperText: 'Do not write medical details here.', helperMaxLines: 2),
        ),
      ];

  static String _price(Service s) => s.onlinePrice != null ? '${formatNaira(s.onlinePrice!)}, pay online' : s.priceFrom != null ? 'From ${formatNaira(s.priceFrom!)}, pay at the hospital' : 'Pay at the hospital';

  List<Widget> _check() {
    final (slot, service) = (_slot!, _service!);
    return [
      const Heading('Is everything right?'),
      Panel(children: [
        _Answer('When', whenText(slot.startsAt), 'Change the time', () => _go(0)),
        const Divider(height: 24),
        _Answer('What for', '${service.name}\n${_price(service)}${_note.text.trim().isEmpty ? '' : '\nYour note: ${_note.text.trim()}'}', 'Change what the visit is for', () => _go(1)),
        const Divider(height: 24),
        _Answer('Where', [widget.facility.name, if (widget.facility.address != null) widget.facility.address!, widget.facility.place].join('\n')),
        if (slot.doctor != null) ...[const Divider(height: 24), _Answer('With', slot.doctor!)],
      ]),
      Notice.info(service.onlinePrice != null ? 'You pay on the next screen. The hospital then confirms.' : 'The hospital confirms your booking. It is not final until they do.'),
      CheckboxListTile(
        contentPadding: EdgeInsets.zero,
        controlAffinity: ListTileControlAffinity.leading,
        value: _consent,
        onChanged: (v) => setState(() {
          _consent = v ?? false;
          problem = null;
        }),
        title: Text('I agree that my name, phone number, date of birth and sex are sent to ${widget.facility.name} for this booking.'),
      ),
    ];
  }
}

/// One day that has free times.
class _DayTile extends StatelessWidget {
  const _DayTile({required this.day, required this.free, required this.chosen, required this.onTap});

  final DateTime day;
  final int free;
  final bool chosen;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final (ink, soft) = chosen ? (Colors.white, Colors.white) : (SaloraColors.ink, SaloraColors.muted);
    return Padding(
      padding: const EdgeInsets.only(right: 8),
      child: Semantics(
        button: true,
        selected: chosen,
        label: '${longDay(day)}, $free free',
        excludeSemantics: true,
        child: Material(
          color: chosen ? SaloraColors.brand : Colors.white,
          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16), side: BorderSide(color: chosen ? SaloraColors.brand : SaloraColors.fieldLine)),
          clipBehavior: Clip.antiAlias,
          child: InkWell(
            onTap: onTap,
            child: ConstrainedBox(
              constraints: const BoxConstraints(minWidth: 72),
              child: Padding(
                padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 10),
                child: Column(children: [
                  Text(shortWeekday(day), style: TextStyle(fontSize: 13, fontWeight: FontWeight.w600, color: soft)),
                  Text('${day.day}', style: TextStyle(fontSize: 22, height: 1.25, fontWeight: FontWeight.w800, color: ink)),
                  Text(shortMonth(day), style: TextStyle(fontSize: 13, color: soft)),
                  const SizedBox(height: 4),
                  Text('$free free', style: TextStyle(fontSize: 12, fontWeight: FontWeight.w600, color: chosen ? Colors.white : SaloraColors.green)),
                ]),
              ),
            ),
          ),
        ),
      ),
    );
  }
}

/// A large choice, one of a few. The mark says which is chosen, not only the colour.
class _Choice extends StatelessWidget {
  const _Choice({required this.title, required this.text, required this.chosen, required this.onTap});

  final String title, text;
  final bool chosen;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) => Semantics(
        inMutuallyExclusiveGroup: true,
        checked: chosen,
        child: Card(
          margin: const EdgeInsets.only(bottom: 8),
          clipBehavior: Clip.antiAlias,
          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16), side: BorderSide(color: chosen ? SaloraColors.brand : SaloraColors.line, width: chosen ? 2 : 1)),
          child: ListTile(
            leading: Icon(chosen ? Icons.radio_button_checked : Icons.radio_button_off, color: chosen ? SaloraColors.brand : SaloraColors.muted),
            title: Text(title, style: const TextStyle(fontWeight: FontWeight.w600, color: SaloraColors.ink)),
            subtitle: Text(text),
            onTap: onTap,
          ),
        ),
      );
}

/// One thing the person chose, and the way back to change it.
class _Answer extends StatelessWidget {
  const _Answer(this.label, this.value, [this.changeSaid, this.onChange]);

  final String label, value;
  final String? changeSaid;
  final VoidCallback? onChange;

  @override
  Widget build(BuildContext context) => Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Expanded(child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [Text(label, style: Theme.of(context).textTheme.labelMedium), const SizedBox(height: 2), Text(value, style: Theme.of(context).textTheme.bodyLarge?.copyWith(color: SaloraColors.ink))])),
        if (onChange != null) TextButton(onPressed: onChange, child: Text('Change', semanticsLabel: changeSaid)),
      ]);
}

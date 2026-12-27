import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/api_client.dart';
import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../nursing/nursing_repository.dart' show routeText;
import '../nursing/ward_part.dart' show Said, openPage;
import '../patients/allergy_box.dart';
import '../patients/patient_repository.dart';
import '../records/document_screen.dart';
import '../vitals/vitals_screen.dart' show stamp;
import 'prescribe_screen.dart';
import 'prescribing_repository.dart';

const _stopReasons = ['No longer needed', 'Side effect', 'Does not help', 'Another medicine instead'];

Pill orderPill(Order o) => switch (o.status) {
      _ when o.expired => const Pill('Expired, not given out', SaloraColors.red, icon: Icons.event_busy_outlined),
      'issued' => const Pill('With the pharmacy, not checked yet', SaloraColors.amber, icon: Icons.schedule),
      'verified' => const Pill('Checked by the pharmacy', SaloraColors.info, icon: Icons.fact_check_outlined),
      'completed' => const Pill('Given out', SaloraColors.green, icon: Icons.check),
      'rejected' => const Pill('Refused by the pharmacy', SaloraColors.red, icon: Icons.close),
      'cancelled' => const Pill('Cancelled', SaloraColors.red, icon: Icons.close),
      _ => Pill(o.status, SaloraColors.muted),
    };

/// Prescriptions in a list. Each opens with what can be done with it.
Widget orderRows(BuildContext context, List<Order> orders, {required PatientSummary patient, PrescribingRepository? repository, Future<void> Function(String? said)? onBack}) => Rows(titleHead: 'Prescription', stateHead: 'State', children: [
      for (final o in orders)
        RowCard(
          title: o.medicines.isEmpty ? o.title : o.medicines,
          text: [o.title, if (o.at != null) stamp(o.at!), if (o.by.isNotEmpty) o.by].join(' · '),
          pills: [orderPill(o), if (o.items.any((i) => i.stopped) && !const ['cancelled', 'rejected'].contains(o.status)) Pill(o.items.every((i) => i.stopped) ? 'Stopped' : 'Partly stopped', SaloraColors.red, icon: Icons.block)],
          onTap: () async => onBack?.call(await openPage(context, OrderScreen(orderId: o.id, patient: patient, repository: repository))),
        ),
    ]);

/// Asks why, stops the medicine, and gives back what to say about it. Null when the person changed their mind.
Future<String?> stopMedicine(BuildContext context, PrescribingRepository repository, {required String itemId, required String name}) async {
  final why = await showDialog<String>(
    context: context,
    builder: (_) => ReasonDialog(title: 'Stop $name?', text: 'The ward no longer gives it and the pharmacy gives out no more. What was given so far stays on record.', yes: 'Stop the medicine', label: 'Why it is stopped', min: 5, common: _stopReasons),
  );
  if (why == null) return null;
  await repository.stop(itemId, why);
  return '$name is stopped.';
}

/// One prescription for the people who treat the patient: what was ordered, how far it is, and what can still be done with it.
class OrderScreen extends StatefulWidget {
  const OrderScreen({super.key, required this.orderId, required this.patient, this.repository, this.now = DateTime.now});

  final String orderId;
  final PatientSummary patient;
  final PrescribingRepository? repository;
  final DateTime Function() now;

  @override
  State<OrderScreen> createState() => _OrderScreenState();
}

class _OrderScreenState extends State<OrderScreen> with Busy {
  Order? _o;
  String? _error, _said;

  PrescribingRepository get _repo => widget.repository ?? PrescribingRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    setState(() => _error = null);
    try {
      final o = await _repo.order(widget.orderId);
      if (mounted) setState(() => _o = o);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  /// Does something that ends with a sentence about it, or with null when nothing was done.
  Future<void> _do(Future<String?> Function() action) => run(() async {
        final said = await action();
        if (!mounted || said == null) return;
        setState(() => _said = said);
        await _load();
      });

  Future<String?> _cancel(Order o) async {
    final why = await showDialog<String>(context: context, builder: (_) => ReasonDialog(title: 'Cancel ${o.title}?', text: 'The pharmacy will not give out anything on it. It stays on record as cancelled.', yes: 'Cancel the prescription', min: 5));
    if (why == null) return null;
    await _repo.cancel(o.id, why);
    return '${o.title} is cancelled.';
  }

  Future<String?> _repeat(Order o) async {
    if (!await ask(context, title: 'Repeat ${o.title}?', text: 'A new prescription with the same medicines goes to the pharmacy: ${[for (final i in o.items) if (!i.stopped) i.name].join(', ')}.', yes: 'Repeat it')) return null;
    final answers = <Check, String>{};
    while (true) {
      try {
        final made = await _repo.repeat(o.id, answers: answers);
        return ['${made.title} is sent to the pharmacy.', if (made.warnings.isNotEmpty) 'Watch for: ${made.warnings.join('; ')}.'].join(' ');
      } on ApiException catch (e) {
        final check = Check.of(e);
        if (check == null || answers.containsKey(check) || !mounted) rethrow;
        final why = await showDialog<String>(context: context, builder: (_) => ReasonDialog(title: check.title, text: check.found(e).join('\n'), yes: 'Repeat all the same', label: 'Clinical reason (at least $reasonLength characters)', min: reasonLength, max: 1000));
        if (why == null) return null;
        answers[check] = why;
      }
    }
  }

  Future<void> _write(PrescribeScreen form) async {
    final said = await openPage(context, form);
    // The page shows the old prescription; what matters now is the new one, on the page before this.
    if (said != null && mounted) Navigator.of(context).pop(said);
  }

  @override
  Widget build(BuildContext context) {
    final o = _o, now = widget.now();
    final stops = o?.allowed.contains('stop') ?? false;
    return Scaffold(
      appBar: AppBar(title: Text(o?.title ?? 'Prescription'), actions: [IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: _load), const SizedBox(width: 12)]),
      body: ScreenList(wide: true, onRefresh: _load, children: [
        if (_said != null) Notice(_said!),
        if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
        problemBanner(),
        if (o == null && _error == null) const Placeholders(),
        if (o != null) ...[
          Sides(main: [
            PatientHeader(name: widget.patient.name, lines: [whoIs(widget.patient, now)], pills: [orderPill(o)]),
          ], side: [AllergyBox(widget.patient.id, givingMedicine: true)]),
          if (o.status == 'rejected') Notice('The pharmacy refused it${o.rejectedBecause.isEmpty ? '.' : ': ${o.rejectedBecause}'}', icon: Icons.close, tone: SaloraColors.red),
          if (o.status == 'cancelled') Notice('Cancelled${o.cancelReason.isEmpty ? '.' : ': ${o.cancelReason}'}', icon: Icons.close, tone: SaloraColors.red),
          Sides(main: [
            for (final i in o.items) _item(context, i, o, stops && i.current),
          ], side: [
            Panel(children: [
              const PanelTitle('The prescription'),
              if (o.at != null) IconLine(Icons.edit_note, ['Written ${stamp(o.at!)}', if (o.by.isNotEmpty) 'by ${o.by}'].join(' ')),
              if (o.replaces.isNotEmpty) IconLine(Icons.history, 'Takes the place of ${o.replaces}'),
              if (o.validUntil != null && const ['issued', 'verified'].contains(o.status)) IconLine(Icons.event_outlined, 'The pharmacy can give it out until ${stamp(o.validUntil!).substring(0, 10)}'),
              if (o.repeatsLeft > 0) IconLine(Icons.repeat, '${o.repeatsLeft} ${o.repeatsLeft == 1 ? 'repeat' : 'repeats'} left${o.repeatEvery == null ? '' : ', every ${o.repeatEvery} days'}'),
              for (final x in o.overrides) IconLine(Icons.warning_amber_rounded, '${switch (x.check) { Check.allergy => 'Prescribed although an allergy is recorded', Check.alreadyTaking => 'Prescribed although it was already taken', Check.interaction => 'Prescribed although an interaction was found' }}: ${x.reason}', tone: SaloraColors.red),
            ]),
            ...nextSteps(context, [
              if (o.allowed.contains('revise')) _button(FilledButton.icon(icon: const Icon(Icons.edit_outlined), label: const Text('Change it'), onPressed: busy ? null : () => _write(PrescribeScreen(patient: widget.patient, change: o, repository: _repo, now: widget.now)))),
              if (o.allowed.contains('again')) _button(FilledButton.icon(icon: const Icon(Icons.edit_outlined), label: const Text('Write it again'), onPressed: busy ? null : () => _write(PrescribeScreen(patient: widget.patient, place: ForVisit(o.visitId), again: o, repository: _repo, now: widget.now)))),
              if (o.allowed.contains('repeat')) _button(FilledButton.icon(icon: const Icon(Icons.repeat), label: const Text('Repeat it'), onPressed: busy ? null : () => _do(() => _repeat(o)))),
              _button(OutlinedButton.icon(icon: const Icon(Icons.description_outlined), label: const Text('Show the slip'), onPressed: () => openPage(context, DocumentScreen(title: 'Prescription', load: (r) => r.prescriptionSlip(o.id))))),
              if (o.allowed.contains('cancel')) _button(TextButton(style: TextButton.styleFrom(foregroundColor: SaloraColors.red), onPressed: busy ? null : () => _do(() => _cancel(o)), child: const Text('Cancel the prescription'))),
            ]),
          ]),
        ],
      ]),
    );
  }

  Widget _button(Widget b) => Padding(padding: const EdgeInsets.only(bottom: 8), child: b);

  Widget _item(BuildContext context, OrderItem i, Order o, bool stops) {
    final style = Theme.of(context).textTheme;
    final unit = i.unit.isEmpty || i.unit == 'other' ? '' : ' (${i.unit})';
    return Panel(children: [
      Wrap(spacing: 8, runSpacing: 4, crossAxisAlignment: WrapCrossAlignment.center, children: [
        Text(i.name, style: style.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
        if (i.controlled) const Pill('Controlled', SaloraColors.accent, icon: Icons.lock_outline),
        if (i.stopped) const Pill('Stopped', SaloraColors.red, icon: Icons.block),
        if (!i.stopped && !i.current && o.status == 'completed') const Pill('Course is over', SaloraColors.muted, icon: Icons.event_available_outlined),
      ]),
      IconLine(Icons.schedule, [i.dose, if (i.route.isNotEmpty) routeText(i.route), i.frequency, if (i.days != null) 'for ${i.days} ${i.days == 1 ? 'day' : 'days'}'].where((w) => w.isNotEmpty).join(' · ')),
      if (i.instructions.isNotEmpty) IconLine(Icons.notes, i.instructions),
      if (i.quantity == null)
        if (!i.stopped && const ['issued', 'verified'].contains(o.status)) const IconLine(Icons.error_outline, 'No quantity, so the pharmacy cannot give it out', tone: SaloraColors.amber) else const SizedBox()
      else
        IconLine(Icons.medication_outlined, 'Quantity ${amount(i.quantity!)}$unit, ${i.dispensed <= 0 ? 'nothing given out yet' : i.dispensed >= i.quantity! ? 'all given out' : '${amount(i.dispensed)} given out'}'),
      if (i.stopped) Said('Stopped ${stamp(i.stoppedAt!)}${i.stoppedBy.isEmpty ? '' : ' by ${i.stoppedBy}'}', i.stopReason),
      if (stops)
        Align(
          alignment: Alignment.centerRight,
          child: TextButton.icon(
            style: TextButton.styleFrom(foregroundColor: SaloraColors.red),
            icon: const Icon(Icons.block),
            label: Text('Stop', semanticsLabel: 'Stop ${i.name}'),
            onPressed: busy ? null : () => _do(() => stopMedicine(context, _repo, itemId: i.id, name: i.name)),
          ),
        ),
    ]);
  }
}

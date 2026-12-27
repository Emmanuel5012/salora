import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../nursing/nursing_repository.dart' show dayAndTime;
import '../nursing/ward_part.dart';
import '../patients/allergy_box.dart';
import '../patients/patient_detail_screen.dart';
import '../patients/patient_repository.dart';
import '../staff/staff_repository.dart' show hour, sameDay, shortDay;
import '../wards/ward_repository.dart' show ageText;
import 'anaesthesia_screen.dart';
import 'checklist_screen.dart';
import 'implant_screens.dart';
import 'plan_screen.dart';
import 'recovery_screen.dart';
import 'supply_dialog.dart';
import 'theatre_repository.dart';
import 'theatre_screen.dart' show isLate, operationPill;

/// Who is operated on, what is done and on which side, and what they are allergic to: the same on every page of an operation.
class OperationHeader extends StatelessWidget {
  const OperationHeader(this.operation, {super.key, required this.now});

  final Operation operation;
  final DateTime now;

  @override
  Widget build(BuildContext context) {
    final o = operation;
    return Sides(main: [
      PatientHeader(
        name: o.patientName,
        lines: [[o.mrn, ageText(o.born, now) ?? '', if (o.born.isNotEmpty) 'born ${o.born}', o.sex].where((w) => w.isNotEmpty).join(' · '), o.what],
        pills: [operationPill(o), if (isLate(o, now)) const Pill('Later than planned', SaloraColors.amber, icon: Icons.schedule)],
      ),
    ], side: [
      AllergyBox(o.patientId),
    ]);
  }
}

/// One operation, from the plan until the patient has left recovery. The buttons are only for what this person may do next.
class OperationScreen extends StatefulWidget {
  const OperationScreen({super.key, required this.operationId, this.said, this.repository, this.now = DateTime.now});

  final String operationId;

  /// What was done on the page before this one.
  final String? said;
  final TheatreRepository? repository;
  final DateTime Function() now;

  @override
  State<OperationScreen> createState() => _OperationScreenState();
}

class _OperationScreenState extends State<OperationScreen> with Busy {
  Operation? _o;
  String? _error;
  late String? _said = widget.said;
  int _turn = 0;

  TheatreRepository get _repo => widget.repository ?? TheatreRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    try {
      final o = await _repo.operation(widget.operationId);
      if (mounted) {
        setState(() {
          _o = o;
          _error = null;
          _turn++;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  /// Does it, says it, and reads the operation again. Also after a refusal: somebody else may have been quicker, and the buttons should say so.
  Future<void> _do(Future<String> Function() step) async {
    String? said;
    setState(() => _said = null);
    await run(() async => said = await step());
    if (!mounted) return;
    setState(() => _said = said);
    await _load();
  }

  Future<void> _open(Widget page) async => _after(await openPage(context, page));
  Future<void> _dialog(Widget dialog) async {
    final said = await showDialog<String>(context: context, builder: (_) => dialog);
    if (said != null) await _after(said);
  }

  Future<void> _after(String? said) async {
    if (!mounted) return;
    setState(() {
      _said = said;
      problem = null;
    });
    await _load();
  }

  Future<void> _consent(Operation o) async {
    final sure = await ask(context, title: 'Has the patient agreed in writing?', text: '${o.patientName}: ${o.what}. Look at the signed form, and that it names this operation and this side.', yes: 'Yes, it is signed');
    if (sure && mounted) {
      await _do(() async {
        await _repo.consent(o.id);
        return 'The consent is confirmed.';
      });
    }
  }

  Future<void> _start(Operation o) async {
    final now = widget.now(), today = sameDay(o.starts, now);
    final sure = await ask(
      context,
      title: 'Begin the operation now?',
      text: '${today ? '' : 'It is planned for ${shortDay(o.starts, now)}, not for today. '}${o.patientName}: ${o.what}, in ${o.room}. The time is written down.',
      yes: 'Begin now',
    );
    if (sure && mounted) {
      await _do(() async {
        await _repo.start(o.id);
        return 'The operation began at ${hour(widget.now())}.';
      });
    }
  }

  Future<void> _end(Operation o) async {
    final sure = await ask(context, title: 'Is the operation over?', text: 'The time is written down, and ${o.room} is free for the next patient.', yes: 'It is over');
    if (sure && mounted) {
      await _do(() async {
        await _repo.complete(o.id);
        return 'The operation is over. Recovery comes next.';
      });
    }
  }

  Future<void> _recover(Operation o) async {
    if (o.inRecovery == null) {
      await _do(() async {
        await _repo.toRecovery(o.id);
        return 'In recovery since ${hour(widget.now())}.';
      });
      if (problem != null || !mounted || _o == null) return;
    }
    await _open(RecoveryScreen(operation: _o!, repository: _repo, now: widget.now));
  }

  Future<void> _cancel(Operation o) async {
    final why = await showDialog<String>(
      context: context,
      builder: (_) => ReasonDialog(
        title: 'Cancel the operation?',
        text: '${o.patientName}: ${o.what}, ${shortDay(o.starts, widget.now())}. The team is told. This cannot be undone, but it can be planned again.',
        yes: 'Cancel the operation',
        common: const ['Has a fever', 'Has eaten', 'Did not come', 'No bed free', 'An emergency goes first', 'Does not want it'],
      ),
    );
    if (why != null && mounted) {
      await _do(() async {
        await _repo.cancel(o.id, why);
        return 'The operation is cancelled. The team has been told.';
      });
    }
  }

  Future<void> _again(Operation o) async {
    final pages = Navigator.of(context);
    final made = await pages.push(MaterialPageRoute<PlannedOperation>(builder: (_) => PlanOperationScreen(like: o, repository: widget.repository, now: widget.now)));
    if (made != null && mounted) await pages.pushReplacement(MaterialPageRoute<void>(builder: (_) => OperationScreen(operationId: made.id, said: made.said, repository: widget.repository, now: widget.now)));
  }

  Future<void> _takenOut(Implant i) async {
    final why = await showDialog<String>(context: context, builder: (_) => ReasonDialog(title: 'Was ${i.name} taken out?', text: 'It stays on the record, with the day it was taken out.', yes: 'Write it down', label: 'Why, and in which operation', min: 5));
    if (why != null && mounted) {
      await _do(() async {
        await _repo.takeOutImplant(i.id, why);
        return '${i.name} is written down as taken out.';
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final o = _o, now = widget.now();
    return Scaffold(
      appBar: AppBar(title: const Text('Operation'), actions: [IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: _load), const SizedBox(width: 12)]),
      body: ScreenList(wide: true, onRefresh: _load, children: [
        if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
        if (o == null && _error == null) const Placeholders(),
        if (o != null) ...[
          OperationHeader(o, now: now),
          // Right above the buttons, so that the answer to a press is seen where it was pressed.
          if (_said != null) Notice(_said!),
          problemBanner(),
          Sides(sideFirst: true, side: nextSteps(context, _buttons(o)), main: [
            _plan(o, now),
            _checks(o, now),
            if (o.technique.isNotEmpty || o.inRecovery != null) _records(o, now),
            if (o.implants > 0) _implants(o, now),
            if (o.supplies > 0 && context.read<Session>().has('inventory')) _supplies(o),
          ]),
        ],
      ]),
    );
  }

  Widget _plan(Operation o, DateTime now) => Panel(children: [
        const PanelTitle('The operation'),
        Text(o.what, style: Theme.of(context).textTheme.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
        if (o.status == 'cancelled') Said('Cancelled because', o.cancelReason),
        IconLine(Icons.schedule, '${o.planned || o.status == 'cancelled' ? 'Planned' : 'Was planned'} for ${sameDay(o.starts, now) ? 'today' : shortDay(o.starts, now)}, ${hour(o.starts)} to ${hour(o.ends)}'),
        if (o.begun != null) IconLine(Icons.timelapse, o.over == null ? 'Began ${dayAndTime(o.begun!, now)}' : 'Took from ${hour(o.begun!)} to ${hour(o.over!)}, ${o.over!.difference(o.begun!).inMinutes} min', tone: SaloraColors.accent),
        IconLine(Icons.meeting_room_outlined, o.room),
        IconLine(Icons.medical_services_outlined, 'Surgeon: ${o.surgeon}'),
        o.anaesthetist.isEmpty ? const IconLine(Icons.warning_amber_rounded, 'Nobody is planned for the anaesthetic yet', tone: SaloraColors.amber) : IconLine(Icons.air, 'Anaesthetist: ${o.anaesthetist}'),
        if (o.bed.isNotEmpty) IconLine(Icons.bed_outlined, '${o.planned ? 'The patient is in' : 'Bed:'} ${o.bed}'),
        if (o.plannedBy.isNotEmpty) IconLine(Icons.edit_calendar_outlined, 'Planned by ${o.plannedBy}', tone: SaloraColors.muted),
        Said('Notes for the team', o.notes),
      ]);

  /// Consent and the three checks, whether they were done or not: a gap has to be seen.
  Widget _checks(Operation o, DateTime now) {
    Widget line(String what, String? who, DateTime? at) => who == null
        ? IconLine(Icons.radio_button_unchecked, '$what: not yet', tone: SaloraColors.muted)
        : IconLine(Icons.check_circle, '$what: ${[who, if (at != null) dayAndTime(at, now)].where((w) => w.isNotEmpty).join(', ')}', tone: SaloraColors.green);
    return Panel(children: [
      const PanelTitle('Safety checks'),
      line('Signed consent', o.consentAt == null ? null : o.consentBy, o.consentAt),
      for (final (phase, name, moment) in checkPhases)
        if (o.checks.where((c) => c.phase == phase).firstOrNull case final c?) line('$name, $moment', c.by, c.at) else line('$name, $moment', null, null),
    ]);
  }

  Widget _records(Operation o, DateTime now) => Rows(titleHead: 'Written down', stateHead: 'State', children: [
        if (o.technique.isNotEmpty)
          RowCard(
            leading: const ToneIcon(Icons.air, SaloraColors.accent),
            title: 'Anaesthesia record',
            text: anaestheticText(o.technique),
            pills: [o.anaesthesiaClosed == null ? const Pill('Open', SaloraColors.amber, icon: Icons.edit_outlined) : const Pill('Closed', SaloraColors.green, icon: Icons.lock_outline)],
            onTap: o.may('anaesthesia') ? () => _open(AnaesthesiaScreen(operation: o, repository: _repo, now: widget.now)) : null,
          ),
        if (o.inRecovery != null)
          RowCard(
            leading: const ToneIcon(Icons.airline_seat_flat_outlined, SaloraColors.info),
            title: 'Recovery',
            text: 'From ${hour(o.inRecovery!)}${o.leftRecovery == null ? '' : ' to ${hour(o.leftRecovery!)}'}',
            pills: [o.leftRecovery == null ? const Pill('Still there', SaloraColors.info, icon: Icons.hourglass_empty) : Pill(recoveryPlaceText(o.leftTo), SaloraColors.green, icon: Icons.check)],
            onTap: context.read<Session>().can('encounters.manage') ? () => _open(RecoveryScreen(operation: o, repository: _repo, now: widget.now)) : null,
          ),
      ]);

  Widget _implants(Operation o, DateTime now) => WardPart<List<Implant>>(
        turn: _turn,
        load: () => _repo.implants(o.id),
        builder: (context, all, _) => [
          Rows(titleHead: 'Stays in the body', stateHead: 'State', children: [
            for (final i in all)
              RowCard(
                leading: const ToneIcon(Icons.memory, SaloraColors.accent),
                title: i.name,
                text: [[i.site, i.numbers].where((w) => w.isNotEmpty).join(' · '), [i.maker, i.model, if (i.by.isNotEmpty) 'written down by ${i.by}'].where((w) => w.isNotEmpty).join(' · '), i.removedBecause].where((w) => w.isNotEmpty).join('\n'),
                pills: [i.removedAt == null ? const Pill('In the body', SaloraColors.accent, icon: Icons.memory) : Pill('Taken out ${shortDay(i.removedAt!, now)}', SaloraColors.muted, icon: Icons.remove)],
                actions: [if (i.removedAt == null && o.may('implants')) TextButton(onPressed: busy ? null : () => _takenOut(i), child: Text('Taken out', semanticsLabel: 'Taken out: ${i.name}'))],
              ),
          ]),
        ],
      );

  Widget _supplies(Operation o) => WardPart<List<Used>>(
        turn: _turn,
        load: () => _repo.supplies(o.id),
        builder: (context, all, _) => [
          Panel(children: [
            const PanelTitle('Used from the shelves'),
            for (final u in all) Amount('${u.name}${u.batch.isEmpty ? '' : ', batch ${u.batch}'}', '${amountText(u.quantity)} ${u.unit}'.trim()),
          ]),
        ],
      );

  List<Widget> _buttons(Operation o) {
    final session = context.read<Session>();
    // The one thing that comes next is filled; the rest stands behind it.
    final next = switch (o.step) { 'sign_in' || 'time_out' || 'sign_out' => 'check', 'finished' || 'in_recovery' => 'recovery', 'cancelled' => 'again', final s => s };
    Widget button(String step, IconData icon, String words, VoidCallback onPressed) => Padding(
          padding: const EdgeInsets.only(bottom: 8),
          child: step == next
              ? FilledButton.icon(icon: Icon(icon), label: Text(words), onPressed: busy ? null : onPressed)
              : OutlinedButton.icon(icon: Icon(icon), label: Text(words), onPressed: busy ? null : onPressed),
        );
    return [
      if (o.may('consent')) button('consent', Icons.draw_outlined, 'The consent is signed', () => _consent(o)),
      if (o.may('checklist') && o.nextPhase != null) button('check', Icons.checklist, '${phaseText(o.nextPhase!)}, ${phaseWhen(o.nextPhase!)}', () => _open(ChecklistScreen(operation: o, repository: _repo, now: widget.now))),
      if (o.may('start')) button('start', Icons.play_arrow_outlined, 'Begin the operation', () => _start(o)),
      if (o.may('complete')) button('complete', Icons.flag_outlined, 'The operation is over', () => _end(o)),
      if (o.may('recovery') || (o.step == 'in_recovery' && session.can('encounters.manage'))) button('recovery', Icons.airline_seat_flat_outlined, o.inRecovery == null ? 'The patient is in recovery' : 'Go on in recovery', () => _recover(o)),
      if (o.may('anaesthesia') && o.anaesthesiaClosed == null) button('anaesthesia', Icons.air, o.technique.isEmpty ? 'Begin the anaesthesia record' : 'Anaesthesia record', () => _open(AnaesthesiaScreen(operation: o, repository: _repo, now: widget.now))),
      if (o.may('supplies')) button('supplies', Icons.inventory_2_outlined, 'Take from the shelves', () => _dialog(SupplyDialog(operation: o, repository: _repo))),
      if (o.may('implants')) button('implants', Icons.memory, 'Something stays in the body', () => _dialog(ImplantDialog(operation: o, repository: _repo, now: widget.now()))),
      if (o.status == 'cancelled') button('again', Icons.event_repeat_outlined, 'Plan it again', () => _again(o)),
      if (o.may('move')) button('move', Icons.edit_calendar_outlined, 'Another time, room or team', () => _open(PlanOperationScreen(moving: o, repository: widget.repository, now: widget.now))),
      if (o.may('cancel')) button('cancel', Icons.event_busy_outlined, 'Cancel the operation', () => _cancel(o)),
      if (session.can('patients.view'))
        button('record', Icons.person_outline, "Open the patient's record", () => _open(PatientDetailScreen(patient: PatientSummary(id: o.patientId, mrn: o.mrn, name: o.patientName, dateOfBirth: o.born, sex: o.sex, status: '')))),
    ];
  }
}

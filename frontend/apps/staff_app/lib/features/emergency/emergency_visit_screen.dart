import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../encounters/encounter_repository.dart';
import '../encounters/encounter_screen.dart';
import '../nursing/nursing_repository.dart' show dayAndTime;
import '../nursing/ward_part.dart';
import '../patients/allergy_box.dart';
import '../patients/patient_repository.dart';
import '../patients/patient_search_screen.dart';
import '../patients/record_blocks.dart' show VitalsTable;
import '../vitals/vitals_screen.dart';
import '../wards/stay_screen.dart';
import '../wards/ward_repository.dart' show Doctor, ageText;
import 'emergency_repository.dart';
import 'emergency_screens.dart';
import 'leave_screen.dart';
import 'resuscitation_screen.dart';
import 'triage_screen.dart';

/// Whose visit this is, the same on every page of it, so that a mix-up is seen before it happens.
class EmergencyHeader extends StatelessWidget {
  const EmergencyHeader(this.visit, {super.key, required this.now});

  final EmergencyVisit visit;
  final DateTime now;

  @override
  Widget build(BuildContext context) => Sides(main: [
        PatientHeader(
          name: visit.name,
          known: visit.known,
          lines: [
            if (visit.known) [visit.mrn, ageText(visit.born, now) ?? '', if (visit.born.isNotEmpty) 'born ${visit.born}', visit.sex].where((w) => w.isNotEmpty).join(' · '),
            [visit.number, if (visit.arrivedAt != null) 'came ${dayAndTime(visit.arrivedAt!, now)}'].join(' · '),
          ],
          pills: [if (visit.colour.isNotEmpty) triagePill(visit.colour), emergencyPill(visit)],
        ),
      ], side: [
        if (visit.known) AllergyBox(visit.patientId) else const Notice('Nobody knows yet who this is, so allergies cannot be looked up.', icon: Icons.warning_amber_rounded, tone: SaloraColors.amber),
      ]);
}

/// One visit to the emergency department, from the arrival until the patient leaves. The buttons are only for what this person may do next.
class EmergencyVisitScreen extends StatefulWidget {
  const EmergencyVisitScreen({super.key, required this.visitId, this.said, this.repository, this.now = DateTime.now});

  final String visitId;

  /// What was done on the page before this one.
  final String? said;
  final EmergencyRepository? repository;
  final DateTime Function() now;

  @override
  State<EmergencyVisitScreen> createState() => _EmergencyVisitScreenState();
}

class _EmergencyVisitScreenState extends State<EmergencyVisitScreen> with Busy {
  EmergencyVisit? _v;
  String? _error;
  late String? _said = widget.said;
  int _turn = 0;

  EmergencyRepository get _repo => widget.repository ?? EmergencyRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    try {
      final v = await _repo.visit(widget.visitId);
      if (mounted) {
        setState(() {
          _v = v;
          _error = null;
          _turn++;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  /// Does it, says it, and reads the visit again. Also after a refusal: somebody else may have been quicker, and the buttons should say so.
  Future<void> _do(Future<String?> Function() step) async {
    String? said;
    setState(() => _said = null);
    await run(() async => said = await step());
    if (!mounted) return;
    setState(() => _said = said);
    if (said != null || problem != null) await _load();
  }

  Future<void> _open(Widget page) async {
    final said = await openPage(context, page);
    if (!mounted) return;
    setState(() {
      _said = said;
      problem = null;
    });
    await _load();
  }

  Future<void> _see(EmergencyVisit v) => _do(() async {
        await _repo.treat(v.id);
        return 'You see this patient now.';
      });

  Future<void> _whoSees(EmergencyVisit v) async {
    List<Doctor>? doctors;
    await _do(() async {
      doctors = await _repo.doctors(v.facilityId);
      return null;
    });
    if (doctors == null || !mounted) return;
    final chosen = await showDialog<Doctor>(
      context: context,
      builder: (context) => SimpleDialog(title: const Text('Who sees this patient?'), children: [
        if (doctors!.isEmpty) const Padding(padding: EdgeInsets.symmetric(horizontal: 24, vertical: 8), child: Text('No doctor works at this place yet.')),
        for (final d in doctors!) SimpleDialogOption(onPressed: () => Navigator.pop(context, d), child: Padding(padding: const EdgeInsets.symmetric(vertical: 8), child: Text(d.isYou ? '${d.name} (you)' : d.name))),
      ]),
    );
    if (chosen == null || !mounted) return;
    await _do(() async {
      await _repo.treat(v.id, doctorId: chosen.id);
      return chosen.isYou ? 'You see this patient now.' : '${chosen.name} sees this patient now.';
    });
  }

  Future<void> _identify(EmergencyVisit v) async {
    final p = await Navigator.of(context).push(MaterialPageRoute<PatientSummary>(builder: (_) => const PatientSearchScreen(pickMode: true)));
    if (p == null || !mounted) return;
    final sure = await ask(
      context,
      title: 'Is this ${p.name}?',
      text: '${[p.mrn, if (p.dateOfBirth.isNotEmpty) 'born ${p.dateOfBirth}', p.sex].where((w) => w.isNotEmpty).join(', ')}. The visit is put on this record, and that cannot be changed here afterwards. Compare a document or ask somebody who knows the patient.',
      yes: 'Yes, this is the patient',
    );
    if (!sure || !mounted) return;
    await _do(() async {
      await _repo.identify(v.id, p.id);
      return 'This is ${p.name}. Look at the allergies first.';
    });
  }

  PatientSummary _patient(EmergencyVisit v) => PatientSummary(id: v.patientId, mrn: v.mrn, name: v.name, dateOfBirth: v.born, sex: v.sex, status: 'active');

  /// Notes, readings and orders need the visit they are written on. It is opened when the first of them is needed.
  Future<void> _write(EmergencyVisit v, Widget Function(String encounterId) page) async {
    String? record = v.encounterId;
    if (v.isOpen) {
      await _do(() async {
        record = await _repo.record(v.id);
        return null;
      });
    }
    if (record == null || problem != null || !mounted) return;
    await _open(page(record!));
  }

  Future<void> _resuscitate(EmergencyVisit v) async {
    if (v.resusSince == null) {
      final sure = await ask(context, title: 'Start a resuscitation?', text: 'The time begins now. Everything that is done can then be written down with its time.', yes: 'Start now');
      if (!sure || !mounted) return;
      await _do(() async {
        await _repo.startResuscitation(v.id);
        return null;
      });
      if (problem != null || !mounted) return;
    }
    await _open(ResuscitationScreen(visit: v, repository: _repo, now: widget.now));
  }

  @override
  Widget build(BuildContext context) {
    final v = _v, now = widget.now();
    return Scaffold(
      appBar: AppBar(title: Text(v == null ? 'Emergency visit' : v.number), actions: [IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: _load), const SizedBox(width: 12)]),
      body: ScreenList(wide: true, onRefresh: _load, children: [
        if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
        if (v == null && _error == null) const Placeholders(),
        if (v != null) ...[
          EmergencyHeader(v, now: now),
          if (v.resusSince != null && v.isOpen) Notice('Resuscitation under way since ${_clock(v.resusSince!)}.', icon: Icons.monitor_heart_outlined, tone: SaloraColors.red),
          if (_said != null) Notice(_said!),                    // right above the buttons, where it was pressed
          problemBanner(),
          Sides(sideFirst: true, side: nextSteps(context, _buttons(v)), main: [
            if (!v.isOpen) _ended(v, now),
            Panel(children: [
              const PanelTitle('Why they came'),
              Text(v.complaint.isEmpty ? 'Not shown to you.' : v.complaint, style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w600)),
              const SizedBox(height: 8),
              IconLine(Icons.login, '${arrivalText(v.mode)}${v.arrivedAt == null ? '' : ', ${dayAndTime(v.arrivedAt!, now)}'}${v.registeredBy.isEmpty ? '' : ', written down by ${v.registeredBy}'}'),
              if (v.known && v.described.isNotEmpty) IconLine(Icons.help_outline, 'First written down as "${v.described}"'),
              if (v.seenAt != null) IconLine(Icons.medical_services_outlined, '${v.clinician.isEmpty ? 'Treated' : v.clinician} since ${dayAndTime(v.seenAt!, now)}'),
            ]),
            if (v.triage.isNotEmpty) TriageHistory(v.triage, now: now),
            if (v.encounterId != null && context.read<Session>().can('clinical-notes.view')) _written(v),
            if (v.resuscitations > 0 && context.read<Session>().can('encounters.manage'))
              Rows(titleHead: 'Resuscitation', children: [
                RowCard(
                  leading: const ToneIcon(Icons.monitor_heart_outlined, SaloraColors.red),
                  title: v.resuscitations == 1 ? 'Resuscitation' : '${v.resuscitations} resuscitations',
                  text: 'What was done, minute by minute',
                  onTap: () => _open(ResuscitationScreen(visit: v, repository: _repo, now: widget.now)),
                ),
              ]),
          ]),
        ],
      ]),
    );
  }

  Widget _ended(EmergencyVisit v, DateTime now) => Panel(children: [
        const PanelTitle('How it ended'),
        Text(outcomeText(v.status), style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w600)),
        if (v.closedAt != null) IconLine(Icons.logout, dayAndTime(v.closedAt!, now)),
        if (v.diedAt != null) IconLine(Icons.schedule, 'Time of death: ${stamp(v.diedAt!)}'),
        Said('Cause of death', v.cause),
        Said('Note', v.note),
        if (v.stayId != null && context.read<Session>().can('admissions.manage'))
          Padding(padding: const EdgeInsets.only(top: 12), child: OutlinedButton.icon(icon: const Icon(Icons.bed_outlined), label: const Text('Open the hospital stay'), onPressed: () => _open(StayScreen(stayId: v.stayId!)))),
      ]);

  /// The newest readings and how much is written, without leaving the page.
  Widget _written(EmergencyVisit v) => WardPart<EncounterDetail>(
        turn: _turn,
        load: () => EncounterRepository(context.read<Session>().api).detail(v.encounterId!),
        builder: (context, d, _) => [
          if (d.vitals.isNotEmpty) ...[
            const Heading('Vital signs'),
            if (Desk.of(context)) VitalsTable(d.vitals.reversed.take(4).toList()) else for (final r in d.vitals.reversed.take(2)) RowCard(title: r.summary.isEmpty ? '(no values)' : r.summary, text: r.recordedAt == null ? '' : stamp(r.recordedAt!)),
          ],
          Rows(titleHead: 'Written on this visit', children: [
            RowCard(
              leading: const ToneIcon(Icons.description_outlined, SaloraColors.brandStrong),
              title: 'Notes and orders',
              text: [
                d.notes.isEmpty ? 'no notes yet' : '${d.notes.length} ${d.notes.length == 1 ? 'note' : 'notes'}',
                if (d.notes.any((n) => !n.signed)) '${d.notes.where((n) => !n.signed).length} not signed',
                if (d.prescriptions.isNotEmpty) '${d.prescriptions.length} ${d.prescriptions.length == 1 ? 'prescription' : 'prescriptions'}',
              ].join(' · '),
              onTap: () => _open(EncounterScreen(patient: _patient(v), encounterId: v.encounterId!)),
            ),
          ]),
        ],
      );

  List<Widget> _buttons(EmergencyVisit v) {
    final session = context.read<Session>(), doctor = session.can('clinical-notes.sign');
    // The one thing that comes next is filled; the rest stands behind it.
    final next = v.resusSince != null ? 'resuscitate' : v.status == 'waiting_triage' ? 'triage' : v.status == 'waiting' ? 'treat' : v.may('record') ? 'write' : 'identify';
    Widget button(String step, IconData icon, String words, VoidCallback onPressed) => Padding(
          padding: const EdgeInsets.only(bottom: 8),
          child: step == next
              ? FilledButton.icon(icon: Icon(icon), label: Text(words), onPressed: busy ? null : onPressed)
              : OutlinedButton.icon(icon: Icon(icon), label: Text(words), onPressed: busy ? null : onPressed),
        );
    final triage = button('triage', Icons.rule, v.triage.isEmpty ? 'Triage' : 'Triage again', () => _open(TriageScreen(visit: v, repository: _repo, now: widget.now)));
    return [
      if (v.may('resuscitate') && v.resusSince != null) button('resuscitate', Icons.monitor_heart_outlined, 'Go on with the resuscitation', () => _resuscitate(v)),
      if (v.may('triage') && next == 'triage') triage,
      if (v.may('treat') && doctor && !v.mine) button('treat', Icons.medical_services_outlined, v.status == 'waiting' ? 'I am seeing this patient' : 'I take over this patient', () => _see(v)),
      if (v.may('treat') && !doctor) button('treat', Icons.medical_services_outlined, v.status == 'waiting' ? 'A doctor sees the patient' : 'Another doctor takes over', () => _whoSees(v)),
      if (v.may('identify')) button('identify', Icons.person_search_outlined, 'Say who this is', () => _identify(v)),
      if (v.may('record')) button('write', Icons.note_add_outlined, 'Notes and orders', () => _write(v, (id) => EncounterScreen(patient: _patient(v), encounterId: id))),
      if (v.may('record') && session.can('vitals.record')) button('vitals', Icons.monitor_heart_outlined, 'Record vital signs', () => _write(v, (_) => VitalsScreen(patient: _patient(v), facilityId: v.facilityId))),
      if (v.may('triage') && next != 'triage') triage,
      if (v.may('resuscitate') && v.resusSince == null) button('start', Icons.monitor_heart_outlined, 'Start a resuscitation', () => _resuscitate(v)),
      if (emergencyOutcomes.any((o) => v.may(o.$2))) button('leave', Icons.logout, 'The patient leaves', () => _open(LeaveScreen(visit: v, repository: _repo, now: widget.now))),
    ];
  }
}

String _clock(DateTime t) => '${t.hour.toString().padLeft(2, '0')}:${t.minute.toString().padLeft(2, '0')}';

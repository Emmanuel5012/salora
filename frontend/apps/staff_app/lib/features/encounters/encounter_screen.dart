import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/session.dart';
import '../../core/ui.dart';
import '../patients/patient_repository.dart';
import '../vitals/vitals_screen.dart' show VitalsScreen, stamp;
import '../nursing/ward_part.dart' show WardPart, openPage;
import '../wards/stay_forms.dart';
import 'encounter_list_screen.dart' show encounterTypeLabel;
import '../patients/allergy_box.dart';
import '../patients/record_blocks.dart' show VitalsTable;
import '../imaging/ask_imaging_screen.dart';
import '../imaging/imaging_repository.dart';
import '../imaging/imaging_screens.dart' show imagingRows;
import '../prescribing/order_screen.dart';
import '../prescribing/prescribe_screen.dart';
import '../prescribing/prescribing_repository.dart';
import 'encounter_repository.dart';
import 'note_screen.dart';

/// One visit: why the patient came, readings, diagnoses, and notes, with what the person may do next. The server decides what is allowed;
/// buttons only follow the permissions so people are not shown dead ends.
class EncounterScreen extends StatefulWidget {
  const EncounterScreen({super.key, required this.patient, required this.encounterId, this.repository});

  final PatientSummary patient;
  final String encounterId;
  final EncounterRepository? repository;

  @override
  State<EncounterScreen> createState() => _EncounterScreenState();
}

class _EncounterScreenState extends State<EncounterScreen> {
  EncounterDetail? _d;
  String? _error;
  String? _notice;
  int _loadId = 0;

  EncounterRepository get _repo => widget.repository ?? EncounterRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load({bool keepMessages = false}) async {
    final mine = ++_loadId;
    setState(() {
      if (!keepMessages) {
        _error = null;
        _notice = null;
      }
    });
    try {
      final d = await _repo.detail(widget.encounterId);
      if (mounted && mine == _loadId) setState(() => _d = d);
    } catch (e) {
      if (mounted && mine == _loadId) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _complete() async {
    final choice = await showDialog<(String, String)>(context: context, builder: (_) => const _CompleteDialog());
    if (choice == null || !mounted) return;
    try {
      await _repo.complete(widget.encounterId, choice.$1, followUp: choice.$2);
      _notice = 'The visit is completed.';
      _error = null;
      // The next thing someone who is admitted needs is a bed.
      if (choice.$1 == 'admitted' && mounted && context.read<Session>().can('admissions.manage')) {
        await admit(context, widget.patient, encounterId: widget.encounterId);
      }
    } catch (e) {
      _error = friendlyError(e);
    }
    if (mounted) await _load(keepMessages: true);
  }

  Future<void> _cancel() async {
    final reason = await showDialog<String>(context: context, builder: (_) => const _CancelDialog());
    if (reason == null || !mounted) return;
    try {
      await _repo.cancel(widget.encounterId, reason);
      _notice = 'The visit is cancelled.';
      _error = null;
    } catch (e) {
      _error = friendlyError(e);
    }
    if (mounted) await _load(keepMessages: true);
  }

  Future<void> _prescribe() async => _after(await openPage(context, PrescribeScreen(patient: widget.patient, place: ForVisit(widget.encounterId))));

  /// Back from a page that says what was done there.
  Future<void> _after(String? said) async {
    if (!mounted) return;
    setState(() => _notice = said);
    await _load(keepMessages: true);
  }

  Future<void> _addNote() async {
    final session = context.read<Session>();
    final types = [for (final t in noteTypes) if (t.$1 == 'nursing' ? session.can('nursing.manage') : session.can('clinical-notes.write')) t];
    final made = await showDialog<(String, String)>(context: context, builder: (_) => _NewNoteDialog(types: types));
    if (made == null || !mounted) return;
    try {
      final n = await _repo.addNote(widget.encounterId, type: made.$1, content: made.$2);
      if (!mounted) return;
      _error = null;
      await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => NoteScreen(noteId: n.id, repository: widget.repository)));
    } catch (e) {
      _error = friendlyError(e);
    }
    if (mounted) await _load(keepMessages: true);
  }

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    final d = _d;
    final p = widget.patient;
    final open = d?.summary.isOpen ?? false;
    final mayNote = session.can('clinical-notes.write') || session.can('nursing.manage');
    return Scaffold(
      appBar: AppBar(title: Text(d == null ? 'Visit' : encounterTypeLabel(d.summary.type))),
      body: ScreenList(
        wide: true,
        onRefresh: _load,
        children: [
          Sides(main: [PatientHeader(
            name: p.name,
            lines: [[p.mrn, if (p.dateOfBirth.isNotEmpty) 'born ${p.dateOfBirth}'].join(' · ')],
            pills: [
              if (d != null)
                Pill(
                  open ? 'Open since ${d.summary.startedAt == null ? '' : stamp(d.summary.startedAt!)}' : d.summary.status == 'cancelled' ? 'Cancelled' : 'Completed ${d.summary.endedAt == null ? '' : stamp(d.summary.endedAt!)}${d.summary.disposition == null ? '' : ' · ${dispositionLabel(d.summary.disposition)}'}',
                  open ? SaloraColors.brandStrong : d.summary.status == 'cancelled' ? SaloraColors.red : SaloraColors.green,
                  icon: open ? Icons.schedule : d.summary.status == 'cancelled' ? Icons.close : Icons.check,
                ),
            ],
          )], side: [AllergyBox(p.id)]),
          if (_notice != null) Notice(_notice!),
          if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
          if (d == null && _error == null) const Placeholders(),
          if (d != null) Sides(sideFirst: true, side: [
            if ((d.chiefComplaint ?? '').isNotEmpty || (d.followUp ?? '').isNotEmpty)
              Panel(children: [
                if ((d.chiefComplaint ?? '').isNotEmpty) ...[const PanelTitle('Reason for the visit'), Text(d.chiefComplaint!)],
                if ((d.chiefComplaint ?? '').isNotEmpty && (d.followUp ?? '').isNotEmpty) const SizedBox(height: 16),
                if ((d.followUp ?? '').isNotEmpty) ...[const PanelTitle('Follow-up'), Text(d.followUp!)],
              ]),
            if (open) ...nextSteps(context, [
              if (mayNote) Padding(padding: const EdgeInsets.only(bottom: 8), child: FilledButton.icon(onPressed: _addNote, icon: const Icon(Icons.note_add_outlined), label: const Text('Add a note'))),
              if (prescribes(session)) Padding(padding: const EdgeInsets.only(bottom: 8), child: OutlinedButton.icon(onPressed: _prescribe, icon: const Icon(Icons.medication_outlined), label: const Text('Prescribe a medicine'))),
              if (asksForImaging(session))
                Padding(
                  padding: const EdgeInsets.only(bottom: 8),
                  child: OutlinedButton.icon(
                    onPressed: () async => _after(await openPage(context, AskImagingScreen(patient: widget.patient, place: ImagingForVisit(widget.encounterId)))),
                    icon: const Icon(Icons.sensor_occupied_outlined),
                    label: const Text('Ask for an X-ray or scan'),
                  ),
                ),
              Wrap(spacing: 8, runSpacing: 8, children: [
                if (session.can('vitals.record'))
                  OutlinedButton.icon(
                    onPressed: () async {
                      await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => VitalsScreen(patient: widget.patient, facilityId: d.summary.facilityId)));
                      if (mounted) await _load(keepMessages: true);
                    },
                    icon: const Icon(Icons.monitor_heart_outlined),
                    label: const Text('Record vital signs'),
                  ),
                if (session.can('encounters.manage') && !d.inEmergency) OutlinedButton.icon(onPressed: _complete, icon: const Icon(Icons.check_circle_outline), label: const Text('Complete visit')),
                if (session.can('encounters.manage') && !d.inEmergency) TextButton(style: TextButton.styleFrom(foregroundColor: SaloraColors.red), onPressed: _cancel, child: const Text('Cancel visit')),
              ]),
              if (d.inEmergency) const Padding(padding: EdgeInsets.only(top: 12), child: Text('The patient is in the emergency department. This visit ends when they leave it.')),
            ]),
          ], main: [
            Heading('Notes (${d.notes.length})'),
            if (d.notes.isEmpty) const Text('No notes yet.'),
            Rows(titleHead: 'Note', children: [
            for (final n in d.notes)
              RowCard(
                leading: ToneIcon(n.signed ? Icons.verified_outlined : Icons.edit_note, n.signed ? SaloraColors.green : SaloraColors.amber),
                title: noteTypeLabel(n.type),
                text: n.signed ? 'Signed · version ${n.latestVersionNo}' : 'Draft · version ${n.latestVersionNo}',
                onTap: () async {
                  await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => NoteScreen(noteId: n.id, repository: widget.repository)));
                  if (mounted) await _load(keepMessages: true);
                },
              ),
            ]),
            if (d.vitals.isNotEmpty) ...[
              const Heading('Vital signs'),
              if (Desk.of(context)) VitalsTable(d.vitals.reversed.toList()) else for (final v in d.vitals.reversed) RowCard(title: v.summary.isEmpty ? '(no values)' : v.summary, text: v.recordedAt == null ? '' : stamp(v.recordedAt!)),
            ],
            if (d.diagnoses.isNotEmpty) ...[
              const Heading('Diagnoses'),
              Panel(children: [for (final x in d.diagnoses) Padding(padding: const EdgeInsets.symmetric(vertical: 2), child: Text('• $x'))]),
            ],
            if (d.prescriptions.isNotEmpty) ...[
              Heading('Prescriptions (${d.prescriptions.length})'),
              if (session.can('prescriptions.view')) orderRows(context, d.prescriptions.reversed.toList(), patient: widget.patient, onBack: _after) else Panel(children: [for (final o in d.prescriptions) Text(o.title)]),
            ],
            if (readsImaging(session))
              WardPart<ImagingPage>(
                turn: _loadId,
                load: () => ImagingRepository(session.api).requests(encounterId: widget.encounterId),
                builder: (context, page, reload) => [
                  if (page.rows.isNotEmpty) ...[
                    Heading('X-ray and scans (${page.rows.length}${page.next == null ? '' : '+'})'),
                    imagingRows(context, page.rows, patient: false, now: DateTime.now(), onBack: (_) => reload()),
                  ],
                ],
              ),
            if (d.referralCount > 0) Notice.info('Written on this visit: ${_count(d.referralCount, 'referral')}.'),
          ]),
        ],
      ),
    );
  }
}

String _count(int n, String what) => n == 1 ? '1 $what' : '$n ${what}s';

class _CompleteDialog extends StatefulWidget {
  const _CompleteDialog();

  @override
  State<_CompleteDialog> createState() => _CompleteDialogState();
}

class _CompleteDialogState extends State<_CompleteDialog> {
  String _disposition = 'discharged';
  final _followUp = TextEditingController();

  @override
  void dispose() {
    _followUp.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      scrollable: true,
      title: const Text('Complete this visit'),
      content: Column(mainAxisSize: MainAxisSize.min, children: [
        DropdownButtonFormField<String>(
          isExpanded: true,
          value: _disposition,
          decoration: const InputDecoration(labelText: 'Outcome'),
          items: [for (final d in dispositions) DropdownMenuItem(value: d.$1, child: Text(d.$2))],
          onChanged: (v) => setState(() => _disposition = v ?? _disposition),
        ),
        const SizedBox(height: 8),
        TextField(controller: _followUp, maxLines: 3, maxLength: 2000, decoration: const InputDecoration(labelText: 'Follow-up instructions (optional)')),
      ]),
      actions: [TextButton(onPressed: () => Navigator.pop(context), child: const Text('Not yet')), FilledButton(onPressed: () => Navigator.pop(context, (_disposition, _followUp.text)), child: const Text('Complete'))],
    );
  }
}

class _CancelDialog extends StatefulWidget {
  const _CancelDialog();

  @override
  State<_CancelDialog> createState() => _CancelDialogState();
}

class _CancelDialogState extends State<_CancelDialog> {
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
      title: const Text('Cancel this visit?'),
      content: TextField(controller: _c, autofocus: true, maxLength: 500, decoration: const InputDecoration(labelText: 'Reason', helperText: 'At least 3 characters'), onChanged: (_) => setState(() {})),
      actions: [TextButton(onPressed: () => Navigator.pop(context), child: const Text('Keep it')), FilledButton(onPressed: reason.length >= 3 ? () => Navigator.pop(context, reason) : null, child: const Text('Cancel visit'))],
    );
  }
}

class _NewNoteDialog extends StatefulWidget {
  const _NewNoteDialog({required this.types});

  final List<(String, String)> types;

  @override
  State<_NewNoteDialog> createState() => _NewNoteDialogState();
}

class _NewNoteDialogState extends State<_NewNoteDialog> {
  late String _type = widget.types.first.$1;
  final _content = TextEditingController();

  @override
  void dispose() {
    _content.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: const Text('Add a note'),
      content: SingleChildScrollView(
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          DropdownButtonFormField<String>(
            isExpanded: true,
            value: _type,
            decoration: const InputDecoration(labelText: 'Kind of note'),
            items: [for (final t in widget.types) DropdownMenuItem(value: t.$1, child: Text(t.$2))],
            onChanged: (v) => setState(() => _type = v ?? _type),
          ),
          const SizedBox(height: 8),
          TextField(controller: _content, autofocus: true, minLines: 5, maxLines: 12, maxLength: 50000, decoration: const InputDecoration(labelText: 'Note'), onChanged: (_) => setState(() {})),
        ]),
      ),
      actions: [TextButton(onPressed: () => Navigator.pop(context), child: const Text('Cancel')), FilledButton(onPressed: _content.text.trim().isEmpty ? null : () => Navigator.pop(context, (_type, _content.text.trim())), child: const Text('Save draft'))],
    );
  }
}

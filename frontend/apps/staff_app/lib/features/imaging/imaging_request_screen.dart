import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/files.dart';
import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../lab/lab_screens.dart' show labPriorityPill;
import '../nursing/nursing_repository.dart' show dayAndTime;
import '../nursing/ward_part.dart' show Said, openPage;
import '../patients/allergy_box.dart';
import '../wards/ward_repository.dart' show ageText;
import 'imaging_pictures.dart';
import 'imaging_report_screen.dart';
import 'imaging_repository.dart';
import 'imaging_screens.dart' show imagingPill;

/// The words of a report: what it means first, because that is what the doctor came for.
class ReportText extends StatelessWidget {
  const ReportText({super.key, required this.impression, required this.findings});

  final String impression, findings;

  @override
  Widget build(BuildContext context) => Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Text('What it means', style: Theme.of(context).textTheme.labelMedium?.copyWith(color: SaloraColors.muted, fontWeight: FontWeight.w600)),
        Text(impression, style: Theme.of(context).textTheme.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w600)),
        Said('What was seen', findings),
      ]);
}

/// One examination from the request to the signed report. Everybody sees where it stands; the buttons are only for what this person may do next.
class ImagingRequestScreen extends StatefulWidget {
  const ImagingRequestScreen({super.key, required this.requestId, this.repository, this.now = DateTime.now});

  final String requestId;
  final ImagingRepository? repository;
  final DateTime Function() now;

  @override
  State<ImagingRequestScreen> createState() => _ImagingRequestScreenState();
}

class _ImagingRequestScreenState extends State<ImagingRequestScreen> with Busy {
  Imaging? _r;
  String? _error, _said;

  ImagingRepository get _repo => widget.repository ?? ImagingRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    try {
      final r = await _repo.request(widget.requestId);
      if (mounted) {
        setState(() {
          _r = r;
          _error = null;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  /// Does it, says it, and reads the request again. Also after a refusal: somebody else may have been quicker, and the buttons should say so.
  Future<void> _do(Future<String?> Function() step) async {
    String? said;
    setState(() => _said = null);
    await run(() async => said = await step());
    if (!mounted) return;
    setState(() => _said = said);
    if (said != null || problem != null) await _load();
  }

  Future<void> _book(Imaging r) async {
    final now = widget.now(), at = r.scheduledAt != null && r.scheduledAt!.isAfter(now) ? r.scheduledAt! : DateTime(now.year, now.month, now.day + 1, 9);
    final d = await showDatePicker(context: context, initialDate: at, firstDate: DateTime(now.year, now.month, now.day), lastDate: DateTime(now.year + 1, now.month, now.day));
    if (d == null || !mounted) return;
    final t = await showTimePicker(context: context, initialTime: TimeOfDay.fromDateTime(at));
    if (t == null || !mounted) return;
    final picked = DateTime(d.year, d.month, d.day, t.hour, t.minute);
    if (!picked.isAfter(widget.now())) return setState(() => problem = 'That time is over already. Choose a later one.');
    await _do(() async {
      await _repo.book(r.id, picked);
      return 'Booked for ${dayAndTime(picked, widget.now())}.';
    });
  }

  Future<void> _start(Imaging r) async {
    final notes = await showDialog<String>(context: context, builder: (_) => _StartDialog(r, now: widget.now()));
    if (notes == null || !mounted) return;
    await _do(() async {
      await _repo.start(r.id, notes: notes);
      return 'The examination has begun.';
    });
  }

  Future<void> _finish(Imaging r) async {
    final sure = await ask(
      context,
      title: 'Is the examination finished?',
      text: r.files.isEmpty ? 'No picture is attached yet. That can still be done until the report is written.' : '${r.files.length} ${r.files.length == 1 ? 'file is' : 'files are'} attached. The report can be written next.',
      yes: 'It is finished',
    );
    if (!sure || !mounted) return;
    await _do(() async {
      await _repo.finish(r.studyId!);
      return 'The examination is finished. It waits for the report now.';
    });
  }

  Future<void> _cancel(Imaging r) async {
    final why = await showDialog<String>(
      context: context,
      builder: (_) => const ReasonDialog(title: 'Cancel this request?', text: 'The examination will not be done. The reason stays on record.', yes: 'Cancel the request', common: ['Not needed any more', 'Asked for twice', 'The patient does not want it']),
    );
    if (why == null || !mounted) return;
    await _do(() async {
      await _repo.cancel(r.id, why);
      return 'The request is cancelled.';
    });
  }

  Future<void> _write(Imaging r) async {
    final said = await openPage(context, ImagingReportScreen(request: r, repository: _repo, now: widget.now));
    if (!mounted) return;
    setState(() {
      _said = said;
      problem = null;
    });
    await _load();
  }

  @override
  Widget build(BuildContext context) {
    final r = _r, now = widget.now();
    return Scaffold(
      appBar: AppBar(title: Text(r?.service ?? 'Examination'), actions: [IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: _load), const SizedBox(width: 12)]),
      body: ScreenList(wide: true, onRefresh: _load, children: [
        if (_said != null) Notice(_said!),
        problemBanner(),
        if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
        if (r == null && _error == null) const Placeholders(),
        if (r != null) ...[
          Sides(main: [
            PatientHeader(
              name: r.patientName ?? 'Patient',
              lines: [[r.mrn, ageText(r.born, now) ?? '', if (r.born.isNotEmpty) 'born ${r.born}', r.sex].where((w) => w.isNotEmpty).join(' · ')],
              pills: [if (r.priority != 'routine') labPriorityPill(r.priority), imagingPill(r)],
            ),
          ], side: [if (r.patientId.isNotEmpty) AllergyBox(r.patientId)]),
          Sides(sideFirst: true, side: nextSteps(context, _buttons(r)), main: [
            if (r.report != null) ..._report(r.report!, now),
            if (r.report == null && r.needs == 'sign') Notice.info('${r.reporter.isEmpty ? 'The report' : 'A report'} is being written. You can read it here once it is signed.'),
            Panel(children: [
              const PanelTitle('What was asked for'),
              Text([r.service, if (r.kind.isNotEmpty) imagingKind(r.kind), if (r.part.isNotEmpty) r.part].join(' · '), style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w600)),
              Said('Why', r.why),
              const SizedBox(height: 4),
              if (r.askedBy.isNotEmpty || r.createdAt != null) IconLine(Icons.medical_services_outlined, [if (r.askedBy.isNotEmpty) 'Asked for by ${r.askedBy}', if (r.createdAt != null) dayAndTime(r.createdAt!, now)].join(', ')),
              if (r.pregnancyMatters)
                r.pregnancyChecked
                    ? const IconLine(Icons.pregnant_woman, 'Pregnancy was considered when this was asked for. Ask again before the examination begins.', tone: SaloraColors.amber)
                    : const IconLine(Icons.warning_amber_rounded, 'It is not recorded whether pregnancy was considered. Ask before the examination begins.', tone: SaloraColors.red),
              if (r.needs == 'examine' && r.scheduledAt != null) IconLine(Icons.event_outlined, 'Booked for ${dayAndTime(r.scheduledAt!, now)}'),
              if (r.needs == 'examine') Said('How the patient prepares', r.preparation),
              if (r.status == 'cancelled') Said('Why it was cancelled', r.cancelReason),
            ]),
            if (r.startedAt != null)
              Panel(children: [
                const PanelTitle('The examination'),
                IconLine(Icons.play_circle_outline, 'Begun ${dayAndTime(r.startedAt!, now)}${r.examiner.isEmpty ? '' : ' by ${r.examiner}'}'),
                if (r.finishedAt != null) IconLine(Icons.check_circle_outline, 'Finished ${dayAndTime(r.finishedAt!, now)}', tone: SaloraColors.green),
                Said('Notes', r.technique),
              ]),
            if (r.files.isNotEmpty) ...[
              Heading('Pictures and documents (${r.files.length})'),
              PictureRows(r, repository: _repo, onChanged: (said) {
                setState(() => _said = said);
                _load();
              }),
            ],
            if ((r.report?.versions.length ?? 0) > 1) _versions(r.report!, now),
          ]),
        ],
      ]),
    );
  }

  List<Widget> _buttons(Imaging r) {
    // The one thing that comes next is filled; the rest stands behind it.
    final next = ['start', 'finish', 'report', 'change'].where(r.may).firstOrNull;
    Widget button(String step, IconData icon, String words, VoidCallback onPressed) => Padding(
          padding: const EdgeInsets.only(bottom: 8),
          child: step == next
              ? FilledButton.icon(icon: Icon(icon), label: Text(words), onPressed: busy ? null : onPressed)
              : OutlinedButton.icon(icon: Icon(icon), label: Text(words), onPressed: busy ? null : onPressed),
        );
    return [
      if (r.may('start')) button('start', Icons.play_circle_outline, 'Begin the examination', () => _start(r)),
      if (r.may('book')) button('book', Icons.event_outlined, r.scheduledAt == null ? 'Book a time' : 'Book another time', () => _book(r)),
      if (r.may('attach') && canUseFiles) button('attach', Icons.attach_file, 'Attach a picture or document', () => _do(() => attachPicture(_repo, r.studyId!))),
      if (r.may('attach') && !canUseFiles) const Padding(padding: EdgeInsets.only(bottom: 12), child: Text('Pictures are attached on a computer, where they are stored.')),
      if (r.may('finish')) button('finish', Icons.check_circle_outline, 'The examination is finished', () => _finish(r)),
      if (r.may('report')) button('report', Icons.edit_note, 'Write the report', () => _write(r)),
      if (r.may('change')) button('change', Icons.edit_note, 'Go on with the report', () => _write(r)),
      if (r.may('amend')) button('amend', Icons.edit_outlined, 'Correct the report', () => _write(r)),
      if (r.may('cancel')) Padding(padding: const EdgeInsets.only(bottom: 8), child: TextButton(style: TextButton.styleFrom(foregroundColor: SaloraColors.red), onPressed: busy ? null : () => _cancel(r), child: const Text('Cancel the request'))),
    ];
  }

  List<Widget> _report(ImagingReportText t, DateTime now) => [
        if (t.changed) Notice('This report was corrected${t.signedAt == null ? '' : ' ${dayAndTime(t.signedAt!, now)}'}. ${t.why}', icon: Icons.history, tone: SaloraColors.amber),
        Panel(children: [
          Row(children: [
            const Expanded(child: PanelTitle('Report')),
            t.signed ? const Pill('Signed', SaloraColors.green, icon: Icons.verified_outlined) : const Pill('Draft, not signed', SaloraColors.amber, icon: Icons.draw_outlined),
          ]),
          ReportText(impression: t.impression, findings: t.findings),
          const SizedBox(height: 8),
          t.signed
              ? IconLine(Icons.verified_outlined, 'Signed by ${t.signedBy.isEmpty ? t.reporter : t.signedBy}${t.signedAt == null ? '' : ', ${dayAndTime(t.signedAt!, now)}'}', tone: SaloraColors.green)
              : IconLine(Icons.draw_outlined, '${t.reporter.isEmpty ? 'Somebody' : t.reporter} is writing it. Whoever asked cannot read it yet.', tone: SaloraColors.amber),
        ]),
      ];

  Widget _versions(ImagingReportText t, DateTime now) => Card(
        margin: const EdgeInsets.only(bottom: 16),
        clipBehavior: Clip.antiAlias,
        child: ExpansionTile(
          title: Text('Earlier versions (${t.versions.length - 1})', style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w600)),
          expandedCrossAxisAlignment: CrossAxisAlignment.start,
          childrenPadding: const EdgeInsets.fromLTRB(20, 0, 20, 20),
          children: [
            for (final v in t.versions.reversed.where((v) => v.number != t.number)) ...[
              const Divider(height: 24),
              Text(['Version ${v.number}', v.signed ? 'signed' : 'draft', if (v.by.isNotEmpty) v.by, if (v.at != null) dayAndTime(v.at!, now)].join(' · '), style: const TextStyle(color: SaloraColors.muted, fontWeight: FontWeight.w600)),
              Said('Why it was corrected', v.why),
              const SizedBox(height: 8),
              ReportText(impression: v.impression, findings: v.findings),
            ],
          ],
        ),
      );
}

/// The last look before the patient lies down: is this the person, and may it be done. Gives back the notes.
class _StartDialog extends StatefulWidget {
  const _StartDialog(this.request, {required this.now});

  final Imaging request;
  final DateTime now;

  @override
  State<_StartDialog> createState() => _StartDialogState();
}

class _StartDialogState extends State<_StartDialog> {
  final _notes = TextEditingController();

  @override
  void dispose() {
    _notes.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final r = widget.request;
    return FormDialog(
      title: 'Is this the right patient?',
      yes: 'Yes, begin',
      busy: false,
      onYes: () => Navigator.pop(context, _notes.text),
      children: [
        const Text('Ask for the name and the date of birth, and compare.'),
        const SizedBox(height: 12),
        Text(r.patientName ?? 'Patient', style: Theme.of(context).textTheme.titleLarge?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
        if (r.born.isNotEmpty) Text('Born ${r.born}${ageText(r.born, widget.now) == null ? '' : ' (${ageText(r.born, widget.now)})'}', style: const TextStyle(color: SaloraColors.ink)),
        if (r.mrn.isNotEmpty) Text(r.mrn),
        const SizedBox(height: 8),
        IconLine(Icons.sensor_occupied_outlined, r.service),
        if (r.pregnancyMatters) const IconLine(Icons.pregnant_woman, 'Ask again whether the patient could be pregnant.', tone: SaloraColors.amber),
        const SizedBox(height: 16),
        TextField(controller: _notes, minLines: 1, maxLines: 4, maxLength: 1000, decoration: const InputDecoration(labelText: 'Notes on how it is done (optional)', counterText: '')),
      ],
    );
  }
}

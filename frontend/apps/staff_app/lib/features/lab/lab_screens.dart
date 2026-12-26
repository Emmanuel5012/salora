import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/session.dart';
import '../../core/ui.dart';
import '../patients/patient_repository.dart';
import '../vitals/vitals_screen.dart' show stamp;
import 'lab_repository.dart';
import 'lab_request_screen.dart' show labRequestPage;

Pill labStatusPill(String status) => Pill(labStatusText(status), switch (status) { 'completed' => SaloraColors.green, 'cancelled' => SaloraColors.red, _ => SaloraColors.amber });

Pill labPriorityPill(String priority) => Pill(priorityText(priority), priority == 'stat' ? SaloraColors.red : priority == 'urgent' ? SaloraColors.amber : SaloraColors.muted, icon: priority == 'stat' ? Icons.priority_high : null);

/// A patient's laboratory requests, newest first. The laboratory's own list, for every patient, is LabWorklistScreen.
class LabRequestListScreen extends StatefulWidget {
  const LabRequestListScreen({super.key, required this.patient, this.repository});

  final PatientSummary patient;
  final LabRepository? repository;

  @override
  State<LabRequestListScreen> createState() => _LabRequestListScreenState();
}

class _LabRequestListScreenState extends State<LabRequestListScreen> {
  List<LabRequestSummary>? _items;
  String? _error;
  int _loadId = 0;

  LabRepository get _repo => widget.repository ?? LabRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    final mine = ++_loadId;
    setState(() {
      _error = null;
      _items = null;
    });
    try {
      final list = await _repo.forPatient(widget.patient.id);
      if (mounted && mine == _loadId) setState(() => _items = list);
    } catch (e) {
      if (mounted && mine == _loadId) setState(() => _error = friendlyError(e));
    }
  }

  @override
  Widget build(BuildContext context) {
    final p = widget.patient;
    return Scaffold(
      appBar: AppBar(title: const Text('Lab results')),
      body: ScreenList(
        wide: true,
        onRefresh: _load,
        children: [
          PatientHeader(name: p.name, lines: [[p.mrn, if (p.dateOfBirth.isNotEmpty) 'born ${p.dateOfBirth}'].join(' · ')]),
          if (_error != null) ErrorBanner(_error!),
          if (_items == null && _error == null) const Placeholders(),
          if (_items != null && _items!.isEmpty) const Empty(icon: Icons.science_outlined, title: 'No laboratory requests for this patient.'),
          Rows(titleHead: 'Request', stateHead: 'State', children: [
          for (final r in _items ?? const <LabRequestSummary>[])
            RowCard(
              leading: ToneIcon(r.status == 'completed' ? Icons.science_outlined : r.status == 'cancelled' ? Icons.block : Icons.hourglass_empty, r.status == 'completed' ? SaloraColors.green : r.status == 'cancelled' ? SaloraColors.muted : SaloraColors.amber),
              title: r.createdAt == null ? 'Request' : 'Requested ${stamp(r.createdAt!)}',
              pills: [labStatusPill(r.status), labPriorityPill(r.priority)],
              onTap: r.status == 'cancelled' ? null : () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => labRequestPage(context.read<Session>(), r, repository: widget.repository))),
            ),
          ]),
        ],
      ),
    );
  }
}

/// The verified results of one request. A test appears only once a scientist has verified it; until then the screen says results are not ready.
class LabReportScreen extends StatefulWidget {
  const LabReportScreen({super.key, required this.requestId, required this.status, this.repository});

  final String requestId;
  final String status;
  final LabRepository? repository;

  @override
  State<LabReportScreen> createState() => _LabReportScreenState();
}

class _LabReportScreenState extends State<LabReportScreen> {
  LabReport? _report;
  String? _error;

  LabRepository get _repo => widget.repository ?? LabRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    setState(() => _error = null);
    try {
      final r = await _repo.report(widget.requestId);
      if (mounted) setState(() => _report = r);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _release(LabTestResult t) async {
    final message = await showDialog<String>(context: context, builder: (_) => _ReleaseDialog(test: t.test));
    if (message == null || !mounted) return;
    try {
      await _repo.release(t.itemId!, message);
      if (mounted) await _load();
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  @override
  Widget build(BuildContext context) {
    final mayRelease = context.watch<Session>().can('lab-results.release');
    final r = _report;
    return Scaffold(
      appBar: AppBar(title: const Text('Lab report')),
      body: ScreenList(
        wide: true,
        onRefresh: _load,
        children: [
          if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
          if (r == null && _error == null) const Placeholders(),
          if (r != null) ...[
            if (r.patient['name'] != null)
              PatientHeader(name: r.patient['name']!, lines: [
                [r.patient['mrn'], if (r.patient['date_of_birth'] != null) 'born ${r.patient['date_of_birth']}', r.patient['sex']].whereType<String>().join(' · '),
                r.number,
              ]),
            r.complete ? const Notice('All results are verified.', icon: Icons.verified_outlined) : Notice('Some results are not ready yet${r.pending.isEmpty ? '' : ': ${r.pending.join(', ')}'}. Only verified results are shown.', icon: Icons.hourglass_empty, tone: SaloraColors.amber),
            if (r.tests.isEmpty) const Empty(icon: Icons.science_outlined, title: 'No verified results yet.'),
            for (final t in r.tests)
              Panel(children: [
                PanelTitle(t.test),
                if (t.results.isNotEmpty) LabResults(t.results),
                if (t.culture != null) LabCultureView(t.culture!),
                if (t.results.isEmpty && t.culture == null) const Text('This test has no values to show here. Ask the laboratory for the report.'),
                if (t.releasedAt != null)
                  IconLine(Icons.phonelink_outlined, 'Released to the patient ${stamp(t.releasedAt!)}')
                else if (mayRelease && t.itemId != null)
                  Align(alignment: Alignment.centerRight, child: Padding(padding: const EdgeInsets.only(top: 6), child: FilledButton.tonalIcon(icon: const Icon(Icons.send_outlined), label: const Text('Release to patient'), onPressed: () => _release(t)))),
              ]),
          ],
        ],
      ),
    );
  }
}

/// Names a specimen with a capital: "Blood", "CSF".
String specimenText(String s) => s.isEmpty ? 'Sample' : s == 'csf' ? 'CSF' : '${s[0].toUpperCase()}${s.substring(1)}';

/// The values of one test: lines with four columns on a computer, short cards on a phone. A value outside its range is marked by an icon, a word and
/// weight as well as by colour.
class LabResults extends StatelessWidget {
  const LabResults(this.rows, {super.key});

  final List<LabResultRow> rows;

  @override
  Widget build(BuildContext context) => LayoutBuilder(builder: (context, box) {
        final style = Theme.of(context).textTheme;
        final muted = style.bodyMedium?.copyWith(color: SaloraColors.muted);
        final head = style.labelMedium?.copyWith(color: SaloraColors.muted, fontWeight: FontWeight.w600);
        final table = Desk.of(context) && box.maxWidth >= 640 && !largeText(context);
        TextStyle value(LabResultRow r) => TextStyle(fontWeight: r.abnormal ? FontWeight.w700 : FontWeight.w600, color: r.abnormal ? SaloraColors.red : SaloraColors.ink, fontFeatures: const [FontFeature.tabularFigures()]);
        Widget mark(LabResultRow r) => Pill(r.flagText, SaloraColors.red, icon: r.critical ? Icons.priority_high : Icons.warning_amber_rounded);
        Widget line(List<Widget> cells) => Row(children: [for (final (i, c) in cells.indexed) ...[if (i > 0) const SizedBox(width: 16), Expanded(flex: const [4, 3, 3, 3][i], child: Align(alignment: Alignment.centerLeft, child: c))]]);
        const none = 'No reference range';

        return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          if (table)
            Container(
              padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
              decoration: BoxDecoration(color: SaloraColors.page, borderRadius: BorderRadius.circular(8)),
              child: line([Text('Measured', style: head), Text('Result', style: head), Text('Compared with the range', style: head), Text('Reference range', style: head)]),
            ),
          for (final r in rows)
            Container(
              margin: table ? null : const EdgeInsets.only(bottom: 6),
              padding: EdgeInsets.symmetric(horizontal: table ? 12 : 10, vertical: table ? 10 : 8),
              decoration: BoxDecoration(
                color: r.abnormal ? SaloraColors.redSoft : (table ? null : SaloraColors.page),
                borderRadius: table ? null : BorderRadius.circular(10),
                border: table ? const Border(bottom: BorderSide(color: SaloraColors.line)) : null,
              ),
              child: MergeSemantics(
                child: table
                    ? line([
                        Text(r.parameter, style: style.bodyLarge?.copyWith(fontSize: 15, color: SaloraColors.ink)),
                        Text(r.withUnit, style: value(r)),
                        r.abnormal ? mark(r) : Text(r.unchecked ? 'Not compared' : (r.flag ?? '').isEmpty ? '' : 'Within range', style: muted),
                        Text((r.reference ?? '').isNotEmpty ? r.reference! : r.unchecked ? none : '', style: muted),
                      ])
                    : Row(children: [
                        Expanded(
                          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                            Text(r.parameter),
                            if ((r.reference ?? '').isNotEmpty || r.unchecked) Text((r.reference ?? '').isNotEmpty ? 'Reference ${r.reference}' : none, style: style.bodySmall?.copyWith(color: SaloraColors.muted)),
                          ]),
                        ),
                        const SizedBox(width: 8),
                        Expanded(
                          child: Column(crossAxisAlignment: CrossAxisAlignment.end, children: [
                            Text(r.withUnit, textAlign: TextAlign.end, style: value(r)),
                            if (r.abnormal) Padding(padding: const EdgeInsets.only(top: 4), child: mark(r)),
                          ]),
                        ),
                      ]),
              ),
            ),
          for (final r in rows) if (r.comment.isNotEmpty) IconLine(Icons.notes, '${r.parameter}: ${r.comment}'),
        ]);
      });
}

/// What grew, and which medicines work against it. Said in words and grouped, because "S", "I" and "R" are easily misread.
class LabCultureView extends StatelessWidget {
  const LabCultureView(this.c, {super.key});

  final LabCulture c;

  @override
  Widget build(BuildContext context) {
    final strong = Theme.of(context).textTheme.bodyLarge?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700);
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      Text(switch (c.growth) { 'no_growth' => 'No growth', 'growth' => 'Growth', 'contaminated' => 'Contaminated sample', _ => c.growth }, style: strong),
      if (c.gramStain.isNotEmpty) Padding(padding: const EdgeInsets.only(top: 4), child: Text('Gram stain: ${c.gramStain}')),
      for (final i in c.isolates)
        Padding(
          padding: const EdgeInsets.only(top: 12),
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            Text([i.organism, if (i.count.isNotEmpty) i.count].join(' · '), style: strong),
            const SizedBox(height: 4),
            for (final (letter, word, icon, tone) in const [
              ('S', 'Susceptible', Icons.check_circle_outline, SaloraColors.green),
              ('I', 'Intermediate', Icons.remove_circle_outline, SaloraColors.amber),
              ('R', 'Resistant', Icons.block, SaloraColors.red),
            ])
              if (i.medicines.any((m) => m.answer == letter)) IconLine(icon, '$word: ${[for (final m in i.medicines) if (m.answer == letter) m.name].join(', ')}', tone: tone),
          ]),
        ),
      if (c.comment.isNotEmpty) Padding(padding: const EdgeInsets.only(top: 12), child: Text(c.comment)),
      const SizedBox(height: 6),
    ]);
  }
}

/// Asks before a patient sees a result. Closes with the message (possibly empty), or null when cancelled.
class _ReleaseDialog extends StatefulWidget {
  const _ReleaseDialog({required this.test});

  final String test;

  @override
  State<_ReleaseDialog> createState() => _ReleaseDialogState();
}

class _ReleaseDialogState extends State<_ReleaseDialog> {
  final _message = TextEditingController();

  @override
  void dispose() {
    _message.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
        title: Text('Release ${widget.test}?'),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const Text('The patient will see this result in their Salora app, if they are connected. If it is bad news, speak to them first.'),
              const SizedBox(height: 12),
              TextField(controller: _message, maxLength: 500, maxLines: 3, decoration: const InputDecoration(labelText: 'Message to the patient (optional)')),
            ],
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.of(context).pop(), child: const Text('Not yet')),
          FilledButton(onPressed: () => Navigator.of(context).pop(_message.text.trim()), child: const Text('Release')),
        ],
      );
}

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../vitals/vitals_screen.dart' show stamp;
import 'lab_culture_screen.dart';
import 'lab_qc_screen.dart';
import 'lab_repository.dart';
import 'lab_screens.dart';

/// Whether this person does a part of the laboratory's work: takes samples, receives them, or enters or verifies results.
bool worksInLab(Session s) => s.has('laboratory') && s.can('lab-results.view') && const ['lab-samples.collect', 'lab-samples.manage', 'lab-results.enter', 'lab-results.verify'].any(s.can);

/// Where a patient's request opens: at the bench while there is work left on it that this person may do, otherwise as the report.
Widget labRequestPage(Session s, LabRequestSummary r, {LabRepository? repository}) =>
    r.status != 'completed' && worksInLab(s) ? LabRequestScreen(requestId: r.id, repository: repository) : LabReportScreen(requestId: r.id, status: r.status, repository: repository);

/// One laboratory request at the bench: its samples, and for each test the values to enter, to verify or already verified. Every button is one the
/// server will accept from this person now; where someone has to wait, the screen says for what.
class LabRequestScreen extends StatefulWidget {
  const LabRequestScreen({super.key, required this.requestId, this.repository});

  final String requestId;
  final LabRepository? repository;

  @override
  State<LabRequestScreen> createState() => _LabRequestScreenState();
}

/// What was just done, said beside the thing it was done to: [at] is a test's id, or 'samples'.
typedef _Said = ({String at, Widget notice});

class _LabRequestScreenState extends State<LabRequestScreen> {
  LabRequestDetail? _d;
  String? _error;
  _Said? _said;

  LabRepository get _repo => widget.repository ?? LabRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    setState(() => _error = null);
    try {
      final d = await _repo.request(widget.requestId);
      if (mounted) setState(() => _d = d);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  /// After every action, whether it worked or was refused: someone else may have done it meanwhile.
  Future<void> _done(String at, Widget? notice) async {
    if (!mounted) return;
    setState(() => _said = notice == null ? null : (at: at, notice: notice));
    await _load();
  }

  Widget? _saidAt(String at) => _said?.at == at ? _said!.notice : null;

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    final d = _d;
    return Scaffold(
      appBar: AppBar(title: const Text('Laboratory request'), actions: [
        if (d != null && d.items.any((i) => i.status == 'verified'))
          TextButton.icon(icon: const Icon(Icons.description_outlined), label: const Text('Report'), onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => LabReportScreen(requestId: d.id, status: d.status, repository: widget.repository)))),
        IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: _load),
        const SizedBox(width: 12),
      ]),
      body: ScreenList(wide: true, onRefresh: _load, children: [
        if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
        if (d == null && _error == null) const Placeholders(),
        if (d != null) ...[
          PatientHeader(name: d.patient['name'] ?? 'Patient', lines: labPatientLines(d), pills: [
            if (d.priority != 'routine') labPriorityPill(d.priority),
            labStatusPill(d.status),
            if (d.items.any((i) => i.overdue)) const Pill('Overdue', SaloraColors.red, icon: Icons.alarm),
          ]),
          if (d.status == 'cancelled') Notice('This request was cancelled${d.cancelReason.isEmpty ? '.' : ': ${d.cancelReason}'}', icon: Icons.block, tone: SaloraColors.red),
          // On a phone the samples come first: nothing can be tested before they arrive.
          Sides(sideFirst: true, main: [
            for (final i in d.items) _Test(key: ValueKey(i.id), item: i, request: d, session: session, repository: _repo, said: _saidAt(i.id), onDone: (n) => _done(i.id, n)),
          ], side: [
            _Samples(request: d, session: session, repository: _repo, said: _saidAt('samples'), onDone: (n) => _done('samples', n)),
            if (d.notes.isNotEmpty || d.orderedBy.isNotEmpty)
              Panel(children: [
                const PanelTitle('About the request'),
                if (d.notes.isNotEmpty) IconLine(Icons.notes, d.notes),
                if (d.orderedBy.isNotEmpty) IconLine(Icons.person_outline, 'Asked for by ${d.orderedBy}'),
                if (d.createdAt != null) IconLine(Icons.schedule, stamp(d.createdAt!)),
              ]),
          ]),
        ],
      ]),
    );
  }
}

/// Who the samples and values belong to, in the words used at the bench.
List<String> labPatientLines(LabRequestDetail d) => [
      [d.patient['mrn'], if (d.patient['date_of_birth'] != null) 'born ${d.patient['date_of_birth']}', d.patient['sex']].whereType<String>().join(' · '),
      d.number,
    ];

/// Stays busy until the new state is on the screen, so nothing can be done twice. What was refused is said, and the state looked up again.
Future<void> _do(Busy screen, Future<Widget?> Function() action, Future<void> Function(Widget? notice) onDone) async {
  var refused = true;
  await screen.run(() async {
    final said = await action();
    refused = false;
    await onDone(said);
  });
  if (refused) await onDone(null);
}

// -------------------------------------------------------------------- samples

class _Samples extends StatefulWidget {
  const _Samples({required this.request, required this.session, required this.repository, required this.said, required this.onDone});

  final LabRequestDetail request;
  final Session session;
  final LabRepository repository;
  final Widget? said;
  final Future<void> Function(Widget? notice) onDone;

  @override
  State<_Samples> createState() => _SamplesState();
}

class _SamplesState extends State<_Samples> with Busy {
  LabRequestDetail get _d => widget.request;

  Future<void> _act(Future<Widget?> Function() action) => _do(this, action, widget.onDone);

  Future<void> _collect() async {
    final who = [_d.patient['name'], if (_d.patient['date_of_birth'] != null) 'born ${_d.patient['date_of_birth']}'].whereType<String>().join(', ');
    final yes = await ask(context, title: 'Samples taken?', text: '${who.isEmpty ? 'Check' : 'This is recorded for $who. Check'} the name and date of birth with the patient. The numbers to write on the tubes come next.', yes: 'Samples taken');
    if (!yes) return;
    await _act(() async {
      final tubes = await widget.repository.collect(_d.id);
      return Notice('Write the number on ${tubes.length == 1 ? 'the tube' : 'each tube'}: ${[for (final t in tubes) '${specimenText(t.specimen)} ${t.number}'].join(', ')}.');
    });
  }

  Future<void> _reject(LabSample s) async {
    final why = await showDialog<String>(
      context: context,
      builder: (_) => ReasonDialog(
        title: 'Reject ${s.number}?',
        text: 'The ${specimenText(s.specimen).toLowerCase()} sample will not be used, and has to be taken again.',
        yes: 'Reject the sample',
        common: const ['Clotted', 'Haemolysed', 'Not enough', 'Wrong container', 'Not labelled', 'Leaking'],
      ),
    );
    if (why == null) return;
    await _act(() async {
      await widget.repository.rejectSample(s.id, why);
      return Notice('${s.number} was rejected. A new sample is needed.', icon: Icons.info_outline, tone: SaloraColors.amber);
    });
  }

  @override
  Widget build(BuildContext context) {
    final style = Theme.of(context).textTheme;
    final open = !const ['completed', 'cancelled'].contains(_d.status);
    final missing = open ? _d.toCollect : const <LabItem>[];
    final manage = widget.session.can('lab-samples.manage') && open;
    return Panel(children: [
      const PanelTitle('Samples'),
      if (widget.said != null) widget.said!,
      problemBanner(),
      if (missing.isEmpty && _d.samples.isEmpty) const Text('No sample was taken.'),
      if (missing.isNotEmpty) ...[
        for (final kind in {for (final i in missing) i.specimen}) ...[
          IconLine(Icons.vaccines_outlined, [
            specimenText(kind),
            {for (final i in missing) if (i.specimen == kind && i.container.isNotEmpty) i.container}.join(' or '),
            'for ${[for (final i in missing) if (i.specimen == kind) i.test].join(', ')}',
          ].where((w) => w.isNotEmpty).join(' · ')),
          for (final words in {for (final i in missing) if (i.specimen == kind && i.instructions.isNotEmpty) i.instructions}) IconLine(Icons.info_outline, words, tone: SaloraColors.info),
        ],
        const SizedBox(height: 12),
        if (widget.session.can('lab-samples.collect'))
          FilledButton.icon(icon: const Icon(Icons.vaccines_outlined), label: Text(busy ? 'Working…' : 'Record the collection'), onPressed: busy ? null : _collect)
        else
          const Text('Waiting for the samples to be taken.'),
        const SizedBox(height: 8),
      ],
      for (final (i, s) in _d.samples.reversed.indexed) ...[
        if (i > 0 || missing.isNotEmpty) const Divider(height: 24),
        Text(s.number, style: style.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700, fontFeatures: const [FontFeature.tabularFigures()])),
        Text([specimenText(s.specimen), if (s.collectedAt != null) 'taken ${stamp(s.collectedAt!)}'].join(' · '), style: style.bodyMedium?.copyWith(color: SaloraColors.muted)),
        const SizedBox(height: 8),
        switch (s.status) {
          'collected' => const Pill('Not received yet', SaloraColors.amber, icon: Icons.local_shipping_outlined),
          'received' => const Pill('Received', SaloraColors.green, icon: Icons.check),
          'processing' => const Pill('Being tested', SaloraColors.info, icon: Icons.science_outlined),
          'rejected' => const Pill('Rejected', SaloraColors.red, icon: Icons.close),
          'stored' => const Pill('Stored', SaloraColors.muted, icon: Icons.inventory_2_outlined),
          'disposed' => const Pill('Disposed of', SaloraColors.muted, icon: Icons.delete_outline),
          _ => Pill(s.status, SaloraColors.muted),
        },
        if (s.rejectedBecause.isNotEmpty) IconLine(Icons.notes, s.rejectedBecause, tone: SaloraColors.red),
        if (manage && const ['collected', 'received'].contains(s.status))
          Padding(
            padding: const EdgeInsets.only(top: 8),
            child: Wrap(spacing: 8, runSpacing: 4, crossAxisAlignment: WrapCrossAlignment.center, children: [
              if (s.status == 'collected') FilledButton.tonalIcon(icon: const Icon(Icons.move_to_inbox_outlined), label: const Text('Receive'), onPressed: busy ? null : () => _act(() async {
                await widget.repository.receive(s.id);
                return Notice('${s.number} was received.');
              })),
              TextButton(style: TextButton.styleFrom(foregroundColor: SaloraColors.red), onPressed: busy ? null : () => _reject(s), child: const Text('Reject')),
            ]),
          ),
      ],
    ]);
  }
}

// ---------------------------------------------------------------------- tests

class _Test extends StatefulWidget {
  const _Test({super.key, required this.item, required this.request, required this.session, required this.repository, required this.said, required this.onDone});

  final LabItem item;
  final LabRequestDetail request;
  final Session session;
  final LabRepository repository;
  final Widget? said;
  final Future<void> Function(Widget? notice) onDone;

  @override
  State<_Test> createState() => _TestState();
}

class _TestState extends State<_Test> with Busy {
  LabItem get _i => widget.item;

  Future<void> _act(Future<Widget?> Function() action) => _do(this, action, widget.onDone);

  Future<void> _approve() async {
    final reviewed = await showDialog<bool>(context: context, builder: (_) => _ApproveDialog(item: _i, patient: widget.request.patient['name'] ?? 'this patient'));
    if (reviewed == null) return;
    await _act(() async {
      await widget.repository.approve(_i.id, changeReviewed: reviewed);
      return const Notice('Verified. Clinicians can see these results now.', icon: Icons.verified_outlined);
    });
  }

  Future<void> _sendBack() async {
    final why = await showDialog<String>(context: context, builder: (_) => ReasonDialog(title: 'Send ${_i.test} back?', text: 'The test has to be entered again. Whoever does it sees your reason.', yes: 'Send back'));
    if (why == null) return;
    await _act(() async {
      await widget.repository.sendBack(_i.id, why);
      return const Notice('Sent back to be entered again.', icon: Icons.undo, tone: SaloraColors.amber);
    });
  }

  Future<void> _correct() async {
    if (_i.isCulture) return _culture();
    final fix = await showDialog<({String id, String value, String reason})>(context: context, builder: (_) => _CorrectDialog(item: _i));
    if (fix == null) return;
    await _act(() async {
      await widget.repository.correct(fix.id, fix.value, fix.reason);
      return const Notice('Corrected. The earlier value is kept in the record, and the new one has to be verified.');
    });
  }

  Future<void> _cancel() async {
    final why = await showDialog<String>(context: context, builder: (_) => ReasonDialog(title: 'Cancel ${_i.test}?', text: 'The test will not be done. This cannot be undone; it can be ordered again.', yes: 'Cancel the test'));
    if (why == null) return;
    await _act(() async {
      await widget.repository.cancelTest(_i.id, why);
      return null;
    });
  }

  Future<void> _culture() async {
    final saved = await Navigator.of(context).push<bool>(MaterialPageRoute(builder: (_) => LabCultureScreen(item: _i, request: widget.request, repository: widget.repository)));
    if (saved == true) await widget.onDone(const Notice('The culture report was saved. Clinicians see it once it is verified.'));
  }

  Future<void> _quality(LabParameter p) async {
    final r = await recordQcRun(context, widget.repository, parameter: p, facilityId: widget.request.facilityId);
    if (r != null) await widget.onDone(qcNotice(r));
  }

  @override
  Widget build(BuildContext context) {
    final can = widget.session.can;
    final sample = widget.request.sampleFor(_i);
    final atBench = sample != null && const ['received', 'processing'].contains(sample.status);
    final entering = _i.status == 'pending' && atBench && can('lab-results.enter');
    final (words, tone, icon) = switch (_i.status) {
      'pending' when sample == null => ('Needs a sample', SaloraColors.amber, Icons.vaccines_outlined),
      'pending' when !atBench => ('Sample not received yet', SaloraColors.amber, Icons.local_shipping_outlined),
      'pending' => ('Results to enter', SaloraColors.info, Icons.edit_note),
      'resulted' => ('To be verified', SaloraColors.amber, Icons.fact_check_outlined),
      'verified' => ('Verified', SaloraColors.green, Icons.verified_outlined),
      'cancelled' => ('Cancelled', SaloraColors.red, Icons.block),
      _ => (_i.status, SaloraColors.muted, Icons.info_outline),
    };
    final blocked = [for (final p in _i.parameters) if (p.qcProblem != null) p];
    final open = const ['pending', 'resulted'].contains(_i.status);
    final done = const ['resulted', 'verified'].contains(_i.status);

    return Panel(children: [
      SizedBox(
        width: double.infinity,
        child: Wrap(alignment: WrapAlignment.spaceBetween, crossAxisAlignment: WrapCrossAlignment.center, spacing: 12, runSpacing: 4, children: [PanelTitle(_i.test), Pill(words, tone, icon: icon)]),
      ),
      if (widget.said != null) Padding(padding: const EdgeInsets.only(top: 8), child: widget.said),
      if (problem != null) Padding(padding: const EdgeInsets.only(top: 8), child: problemBanner()),
      if (_i.cancelReason.isNotEmpty) IconLine(Icons.notes, _i.cancelReason),
      if (open && _i.dueAt != null) IconLine(_i.overdue ? Icons.alarm : Icons.schedule, _i.overdue ? 'Overdue: it was promised by ${stamp(_i.dueAt!)}' : 'Promised by ${stamp(_i.dueAt!)}', tone: _i.overdue ? SaloraColors.red : SaloraColors.brand),
      if (_i.status == 'pending' && _i.sentBackBecause != null) ...[
        const SizedBox(height: 8),
        Notice('Sent back: ${_i.sentBackBecause}${_i.results.isEmpty ? '' : '\nThe values were ${[for (final r in _i.results) '${r.parameter} ${r.withUnit}'].join(', ')}.'}', icon: Icons.undo, tone: SaloraColors.amber),
      ],

      if (entering && _i.isCulture)
        Padding(padding: const EdgeInsets.only(top: 12), child: FilledButton.icon(icon: const Icon(Icons.edit_note), label: const Text('Enter the culture report'), onPressed: _culture))
      else if (entering && blocked.isNotEmpty) ...[
        const SizedBox(height: 8),
        for (final p in blocked) Notice(p.qcProblem!, icon: Icons.rule, tone: SaloraColors.amber),
        if (can('lab-qc.manage'))
          Wrap(spacing: 8, runSpacing: 8, children: [for (final p in blocked) OutlinedButton.icon(icon: const Icon(Icons.rule), label: Text('Record the control for ${p.name}'), onPressed: () => _quality(p))])
        else
          const Text('Someone who records quality control has to do this first.'),
      ] else if (entering && _i.parameters.isEmpty)
        const Padding(padding: EdgeInsets.only(top: 8), child: Text('This test has nothing to fill in yet. Add what it measures to the laboratory\'s list of tests.'))
      else if (entering)
        _Entry(key: ValueKey('entry-${_i.id}'), item: _i, repository: widget.repository, onDone: widget.onDone),

      if (done) ...[
        const SizedBox(height: 8),
        if (_i.results.isNotEmpty) LabResults(_i.results),
        if (_i.culture != null) LabCultureView(_i.culture!),
        if (_i.results.isEmpty && _i.culture == null) const Text('The laboratory is checking the results. They appear here once they are verified.'),
        for (final r in _i.results) if (r.correctionReason.isNotEmpty) IconLine(Icons.history, '${r.parameter} replaced an earlier value: ${r.correctionReason}'),
      ],
      if (_i.status == 'resulted') ...[
        for (final r in _i.results) if (r.changed) Padding(padding: const EdgeInsets.only(top: 8), child: Notice(_change(r), icon: Icons.swap_vert, tone: SaloraColors.amber)),
        if (can('lab-results.verify') && _i.needsSomeoneElse) const IconLine(Icons.people_outline, 'You entered these results, so someone else has to verify them.'),
        if (can('lab-results.verify') && !_i.needsSomeoneElse)
          Padding(
            padding: const EdgeInsets.only(top: 12),
            child: Wrap(spacing: 8, runSpacing: 8, children: [
              FilledButton.icon(icon: const Icon(Icons.verified_outlined), label: Text(busy ? 'Working…' : 'Verify'), onPressed: busy ? null : _approve),
              OutlinedButton.icon(icon: const Icon(Icons.undo), label: const Text('Send back'), onPressed: busy ? null : _sendBack),
            ]),
          ),
      ],
      if (done && can('lab-results.enter') || _i.status == 'pending' && _i.sentBackBecause == null && _i.results.isEmpty && (can('lab-samples.manage') || can('lab-requests.create')))
        Align(
          alignment: Alignment.centerRight,
          child: done
              ? TextButton(onPressed: busy ? null : _correct, child: Text(_i.isCulture ? 'Correct the report' : 'Correct a value'))
              : TextButton(style: TextButton.styleFrom(foregroundColor: SaloraColors.red), onPressed: busy ? null : _cancel, child: const Text('Cancel this test')),
        ),
    ]);
  }
}

String _change(LabResultRow r) =>
    '${r.parameter} was ${r.previous ?? 'different'}${r.unit == null || r.previous == null ? '' : ' ${r.unit}'} the last time${r.changePercent == null ? '' : ', a change of ${r.changePercent! > 0 ? '+' : ''}${r.changePercent}%'}. Make sure that the sample belongs to this patient.';

/// The values of one test, typed in at the bench.
class _Entry extends StatefulWidget {
  const _Entry({super.key, required this.item, required this.repository, required this.onDone});

  final LabItem item;
  final LabRepository repository;
  final Future<void> Function(Widget? notice) onDone;

  @override
  State<_Entry> createState() => _EntryState();
}

class _EntryState extends State<_Entry> with Busy {
  final _form = GlobalKey<FormState>();
  late final _values = {for (final p in widget.item.parameters) p.id: TextEditingController()};
  late final _comments = {for (final p in widget.item.parameters) p.id: TextEditingController()};
  bool _withComments = false;

  @override
  void dispose() {
    for (final c in [..._values.values, ..._comments.values]) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _save() async {
    if (!_form.currentState!.validate()) return;
    await _do(this, () async {
      final saved = await widget.repository.enter(widget.item.id, [for (final p in widget.item.parameters) (parameter: p.id, value: _values[p.id]!.text.trim(), comment: _comments[p.id]!.text.trim())]);
      final danger = [for (final r in saved) if (r.critical) '${r.parameter} ${r.withUnit} is ${r.flagText.toLowerCase()}'];
      return danger.isEmpty
          ? const Notice('Saved. The results are shown to clinicians once they are verified.')
          : Notice('Saved. ${danger.join('; ')}. It is on the list of critical results now, for a clinician to act on.', icon: Icons.priority_high, tone: SaloraColors.red);
    }, widget.onDone);
  }

  Widget _field(LabParameter p, bool last) {
    String? need(String? v) => (v ?? '').trim().isEmpty ? 'Enter a result' : null;
    final c = _values[p.id]!;
    return Padding(
      padding: const EdgeInsets.only(bottom: 12),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        if (p.type == 'option')
          DropdownButtonFormField<String>(
            value: c.text.isEmpty ? null : c.text,
            isExpanded: true,
            decoration: InputDecoration(labelText: p.name),
            items: [for (final o in p.options) DropdownMenuItem(value: o, child: Text(o, overflow: TextOverflow.ellipsis))],
            onChanged: busy ? null : (v) => c.text = v ?? '',
            validator: need,
          )
        else
          TextFormField(
            controller: c,
            enabled: !busy,
            autocorrect: false,
            keyboardType: p.type == 'numeric' ? const TextInputType.numberWithOptions(decimal: true, signed: true) : TextInputType.text,
            textInputAction: last ? TextInputAction.done : TextInputAction.next,
            onFieldSubmitted: last ? (_) => _save() : null,
            decoration: InputDecoration(labelText: p.withUnit),
            validator: (v) => need(v) ?? (p.type == 'numeric' && double.tryParse(v!.trim()) == null ? 'Enter a number, such as 13.5' : null),
          ),
        if (_withComments)
          Padding(padding: const EdgeInsets.only(top: 8), child: TextFormField(controller: _comments[p.id], enabled: !busy, maxLength: 500, decoration: InputDecoration(labelText: 'Comment on ${p.name} (optional)'))),
      ]),
    );
  }

  @override
  Widget build(BuildContext context) {
    final p = widget.item.parameters;
    return KeepTyping(
      fields: [..._values.values, ..._comments.values],
      child: Form(
        key: _form,
        child: Padding(
          padding: const EdgeInsets.only(top: 14),
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            problemBanner(),
            for (var i = 0; i < p.length; i += 2)
              i + 1 < p.length ? Pair(_field(p[i], false), _field(p[i + 1], i + 2 >= p.length), from: 460) : Pair(_field(p[i], true), const SizedBox(), from: 460),
            Wrap(spacing: 8, runSpacing: 8, crossAxisAlignment: WrapCrossAlignment.center, children: [
              FilledButton(onPressed: busy ? null : _save, child: Text(busy ? 'Saving…' : 'Save results')),
              if (!_withComments) TextButton(onPressed: () => setState(() => _withComments = true), child: const Text('Add a comment')),
            ]),
          ]),
        ),
      ),
    );
  }
}

/// Shows the values once more before clinicians see them. Closes with whether a large change was looked at, or with null.
class _ApproveDialog extends StatefulWidget {
  const _ApproveDialog({required this.item, required this.patient});

  final LabItem item;
  final String patient;

  @override
  State<_ApproveDialog> createState() => _ApproveDialogState();
}

class _ApproveDialogState extends State<_ApproveDialog> {
  bool _reviewed = false;

  @override
  Widget build(BuildContext context) {
    final changed = widget.item.results.where((r) => r.changed).toList();
    return AlertDialog(
      scrollable: true,
      title: Text('Verify ${widget.item.test}?'),
      content: SizedBox(
        width: 420,
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text('For ${widget.patient}. Clinicians see the results as soon as they are verified.'),
          for (final r in widget.item.results)
            Padding(
              padding: const EdgeInsets.only(top: 8),
              child: Text('${r.parameter}: ${r.withUnit}${r.abnormal ? ' (${r.flagText.toLowerCase()})' : ''}', style: TextStyle(fontWeight: FontWeight.w700, color: r.abnormal ? SaloraColors.red : SaloraColors.ink)),
            ),
          if (changed.isNotEmpty) ...[
            const SizedBox(height: 12),
            for (final r in changed) Text(_change(r)),
            CheckboxListTile(contentPadding: EdgeInsets.zero, controlAffinity: ListTileControlAffinity.leading, value: _reviewed, title: const Text('I have looked at this change'), onChanged: (v) => setState(() => _reviewed = v ?? false)),
          ],
        ]),
      ),
      actions: [
        TextButton(onPressed: () => Navigator.pop(context), child: const Text('Back')),
        FilledButton(onPressed: changed.isNotEmpty && !_reviewed ? null : () => Navigator.pop(context, _reviewed), child: const Text('Verify')),
      ],
    );
  }
}

/// Replaces one value of a test that was already entered.
class _CorrectDialog extends StatefulWidget {
  const _CorrectDialog({required this.item});

  final LabItem item;

  @override
  State<_CorrectDialog> createState() => _CorrectDialogState();
}

class _CorrectDialogState extends State<_CorrectDialog> {
  final _form = GlobalKey<FormState>();
  final _value = TextEditingController(), _why = TextEditingController();
  late LabResultRow? _row = widget.item.results.length == 1 ? widget.item.results.first : null;

  @override
  void dispose() {
    _value.dispose();
    _why.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final r = _row;
    final p = r == null ? null : widget.item.parameters.where((p) => p.name == r.parameter).firstOrNull;
    return AlertDialog(
      scrollable: true,
      title: Text(r == null ? 'Correct a value' : 'Correct ${r.parameter}'),
      content: SizedBox(
        width: 420,
        child: Form(
          key: _form,
          child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            const Text('The earlier value stays in the record. The new one is hidden from clinicians until it is verified.'),
            const SizedBox(height: 14),
            if (widget.item.results.length > 1)
              Padding(
                padding: const EdgeInsets.only(bottom: 12),
                child: DropdownButtonFormField<LabResultRow>(
                  value: r,
                  isExpanded: true,
                  decoration: const InputDecoration(labelText: 'Which value'),
                  items: [for (final x in widget.item.results) DropdownMenuItem(value: x, child: Text('${x.parameter}: ${x.withUnit}', overflow: TextOverflow.ellipsis))],
                  onChanged: (v) => setState(() {
                    _row = v;
                    _value.clear();
                  }),
                ),
              ),
            if (r != null) ...[
              Text('Now: ${r.withUnit}', style: const TextStyle(fontWeight: FontWeight.w700)),
              const SizedBox(height: 12),
              if (p?.type == 'option')
                DropdownButtonFormField<String>(
                  key: ValueKey(r.id),
                  isExpanded: true,
                  decoration: const InputDecoration(labelText: 'Correct value'),
                  items: [for (final o in p!.options) DropdownMenuItem(value: o, child: Text(o, overflow: TextOverflow.ellipsis))],
                  onChanged: (v) => _value.text = v ?? '',
                  validator: (v) => v == null ? 'Choose the correct value' : null,
                )
              else
                TextFormField(
                  controller: _value,
                  autocorrect: false,
                  decoration: InputDecoration(labelText: (r.unit ?? '').isEmpty ? 'Correct value' : 'Correct value (${r.unit})'),
                  validator: (v) => (v ?? '').trim().isEmpty ? 'Enter the correct value' : p?.type == 'numeric' && double.tryParse(v!.trim()) == null ? 'Enter a number, such as 13.5' : null,
                ),
              const SizedBox(height: 12),
              TextFormField(controller: _why, maxLength: 500, minLines: 1, maxLines: 3, decoration: const InputDecoration(labelText: 'Why it was wrong'), validator: (v) => (v ?? '').trim().length < 5 ? 'Say why, in at least 5 characters' : null),
            ],
          ]),
        ),
      ),
      actions: [
        TextButton(onPressed: () => Navigator.pop(context), child: const Text('Back')),
        FilledButton(
          onPressed: r == null
              ? null
              : () {
                  if (_form.currentState!.validate()) Navigator.pop(context, (id: r.id, value: _value.text.trim(), reason: _why.text.trim()));
                },
          child: const Text('Correct'),
        ),
      ],
    );
  }
}

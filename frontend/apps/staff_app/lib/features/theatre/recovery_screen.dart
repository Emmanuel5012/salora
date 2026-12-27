import 'package:flutter/material.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../nursing/nursing_repository.dart' show dayAndTime;
import '../nursing/ward_part.dart' show Said;
import '../staff/staff_repository.dart' show hour;
import 'operation_screen.dart' show OperationHeader;
import 'theatre_repository.dart';

/// The five questions of the Aldrete score. Each answer is worth two points, one or none.
const _questions = [
  ('Moving', ['Moves arms and legs', 'Moves two of them', 'Moves none']),
  ('Breathing', ['Breathes deeply and coughs', 'Breathes with difficulty', 'Does not breathe alone']),
  ('Blood pressure', ['Close to before (within 20%)', '20 to 50% away from before', 'More than 50% away']),
  ('Awake', ['Fully awake', 'Wakes when called', 'Does not answer']),
  ('Oxygen', ['Above 92% without oxygen', 'Needs oxygen to stay above 90%', 'Below 90% even with oxygen']),
];

/// Waking up after an operation: how the patient is, again and again, until they can leave.
class RecoveryScreen extends StatefulWidget {
  const RecoveryScreen({super.key, required this.operation, required this.repository, this.now = DateTime.now});

  final Operation operation;
  final TheatreRepository repository;
  final DateTime Function() now;

  @override
  State<RecoveryScreen> createState() => _RecoveryScreenState();
}

class _RecoveryScreenState extends State<RecoveryScreen> with Busy {
  final _note = TextEditingController();
  Recovery? _r;
  String? _error, _said;
  List<int?> _points = List.filled(_questions.length, null);
  int? _pain;

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    try {
      final r = await widget.repository.recovery(widget.operation.id);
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

  int get _left => _points.where((p) => p == null).length;
  int get _score => _points.fold(0, (sum, p) => sum + (p ?? 0));

  Future<void> _write(Recovery r) async {
    final score = _score;
    await run(() async {
      await widget.repository.look(r.id, score: score, pain: _pain, note: _note.text.trim());
      if (mounted) {
        setState(() {
          _said = 'Written down: $score of 10.${score >= r.least ? ' That is enough to leave recovery.' : ''}';
          _points = List.filled(_questions.length, null);
          _pain = null;
          _note.clear();
        });
      }
    });
    if (mounted) await _load();
  }

  Future<void> _leave(Recovery r) async {
    final said = await showDialog<String>(context: context, builder: (_) => _LeaveDialog(recovery: r, repository: widget.repository));
    if (said != null && mounted) Navigator.of(context).pop(said);
  }

  @override
  Widget build(BuildContext context) {
    final r = _r, now = widget.now();
    return Scaffold(
      appBar: AppBar(title: const Text('Recovery'), actions: [IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: _load), const SizedBox(width: 12)]),
      body: KeepTyping(
        fields: [_note],
        also: () => _points.any((p) => p != null),
        child: ScreenList(wide: true, children: [
          OperationHeader(widget.operation, now: now),
          if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
          if (r == null && _error == null) const Placeholders(),
          if (r != null) r.here ? Sides(main: [_form(r)], side: [_state(r, now), _history(r, now)]) : Sides(main: [_history(r, now)], side: [_state(r, now)]),
        ]),
      ),
    );
  }

  Widget _state(Recovery r, DateTime now) {
    final last = r.checks.lastOrNull;
    return Panel(children: [
      PanelTitle(r.here ? 'In recovery' : 'Has left recovery'),
      if (last != null) Text('${last.score} of 10', style: Theme.of(context).textTheme.headlineSmall?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
      if (last?.at != null) Text('at ${hour(last!.at!)}${last.pain == null ? '' : ', pain ${last.pain} of 10'}'),
      if (r.arrivedAt != null) IconLine(Icons.login, 'Came ${dayAndTime(r.arrivedAt!, now)}${r.arrivedBy.isEmpty ? '' : ', ${r.arrivedBy}'}'),
      if (r.leftAt != null) IconLine(Icons.logout, '${recoveryPlaceText(r.leftTo)} ${dayAndTime(r.leftAt!, now)}${r.leftBy.isEmpty ? '' : ', ${r.leftBy}'}'),
      Said('Left sooner because', r.soonerBecause),
      if (r.here) ...[
        const SizedBox(height: 12),
        if (last == null)
          const Text('Look at the patient once before they leave.')
        else
          last.score >= r.least
              ? FilledButton.icon(icon: const Icon(Icons.logout), label: const Text('The patient leaves recovery'), onPressed: busy ? null : () => _leave(r))
              : OutlinedButton.icon(icon: const Icon(Icons.logout), label: const Text('The patient leaves recovery'), onPressed: busy ? null : () => _leave(r)),
      ],
    ]);
  }

  Widget _form(Recovery r) => Panel(children: [
        const PanelTitle('How is the patient now?'),
        for (final (n, (what, answers)) in _questions.indexed) ...[
          const SizedBox(height: 8),
          Text(what, style: Theme.of(context).textTheme.labelLarge),
          const SizedBox(height: 4),
          Choices(options: [for (final (i, a) in answers.indexed) (2 - i, a)], value: _points[n], onChanged: (p) => setState(() => _points[n] = p)),
        ],
        const SizedBox(height: 8),
        Text('Pain, from 0 (none) to 10 (the worst)', style: Theme.of(context).textTheme.labelLarge),
        const SizedBox(height: 4),
        Choices(options: [for (var i = 0; i <= 10; i++) (i, '$i')], value: _pain, onChanged: (p) => setState(() => _pain = p == _pain ? null : p)),
        TextField(controller: _note, minLines: 1, maxLines: 3, maxLength: 1000, decoration: const InputDecoration(labelText: 'Anything else', hintText: 'The dressing is dry', counterText: '')),
        const SizedBox(height: 12),
        FilledButton.icon(
          icon: busy ? buttonSpinner : const Icon(Icons.add),
          label: Text(_left > 0 ? '$_left still to answer' : 'Write down $_score of 10'),
          onPressed: busy || _left > 0 ? null : () => _write(r),
        ),
        // Below the button, where it was pressed.
        if (_said != null || problem != null) const SizedBox(height: 12),
        if (_said != null && problem == null) Notice(_said!),
        problemBanner(),
      ]);

  Widget _history(Recovery r, DateTime now) => Panel(children: [
        const PanelTitle('So far'),
        if (r.checks.isEmpty) const Text('Nothing written down yet.'),
        for (final c in r.checks.reversed)
          MergeSemantics(
            child: Padding(
              padding: const EdgeInsets.symmetric(vertical: 6),
              child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                SizedBox(width: 52, child: Text(c.at == null ? '' : hour(c.at!), style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w600, fontFeatures: [FontFeature.tabularFigures()]))),
                Expanded(
                  child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    Text('${c.score} of 10${c.pain == null ? '' : ', pain ${c.pain} of 10'}', style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w600)),
                    if (c.note.isNotEmpty) Text(c.note, style: const TextStyle(color: SaloraColors.ink)),
                    if (c.by.isNotEmpty) Text(c.by, style: const TextStyle(color: SaloraColors.muted)),
                  ]),
                ),
              ]),
            ),
          ),
      ]);
}

class _LeaveDialog extends StatefulWidget {
  const _LeaveDialog({required this.recovery, required this.repository});

  final Recovery recovery;
  final TheatreRepository repository;

  @override
  State<_LeaveDialog> createState() => _LeaveDialogState();
}

class _LeaveDialogState extends State<_LeaveDialog> with Busy {
  final _why = TextEditingController();
  String? _to;

  @override
  void dispose() {
    _why.dispose();
    super.dispose();
  }

  bool get _soon => widget.recovery.checks.last.score < widget.recovery.least;

  Future<void> _save() => run(() async {
        await widget.repository.leaveRecovery(widget.recovery.id, _to!, sooner: _soon ? _why.text.trim() : '');
        if (mounted) Navigator.pop(context, 'The patient has left recovery: ${recoveryPlaceText(_to!).toLowerCase()}.');
      });

  @override
  Widget build(BuildContext context) => FormDialog(
        title: 'Where does the patient go?',
        yes: _to == null ? 'Choose where first' : _soon && _why.text.trim().length < 10 ? 'Write why first' : 'Leaves recovery',
        busy: busy,
        onYes: _to == null || (_soon && _why.text.trim().length < 10) ? null : _save,
        children: [
          problemBanner(),
          Choices(options: recoveryPlaces, value: _to, onChanged: (t) => setState(() => _to = t)),
          if (_soon) ...[
            Notice('The last score is ${widget.recovery.checks.last.score} of 10. With less than ${widget.recovery.least} a patient stays, unless there is a reason.', icon: Icons.warning_amber_rounded, tone: SaloraColors.amber),
            TextField(controller: _why, minLines: 1, maxLines: 3, maxLength: 500, onChanged: (_) => setState(() {}), decoration: const InputDecoration(labelText: 'Why they leave sooner')),
          ],
        ],
      );
}

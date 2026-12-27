import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../nursing/ward_part.dart' show Said;
import 'staff_parts.dart';
import 'staff_repository.dart';

/// What is usually looked at. Others can be added.
const _usual = ['Knowledge of the work', 'Care for patients', 'Teamwork', 'Reliability', 'Communication'];
const _marks = [(1, '1 Weak'), (2, '2 Below what is needed'), (3, '3 Good'), (4, '4 Very good'), (5, '5 Outstanding')];

String markText(int n) => _marks.where((m) => m.$1 == n).map((m) => m.$2).firstOrNull ?? '$n';

/// An appraisal: written by the staff office while it is a draft, then read by the person it is about. [mine] is how that person sees it.
class AppraisalScreen extends StatefulWidget {
  const AppraisalScreen({super.key, required this.appraisal, required this.name, this.mine = false, this.repository, this.now = DateTime.now});

  final Appraisal appraisal;
  final String name;
  final bool mine;
  final StaffRepository? repository;
  final DateTime Function() now;

  @override
  State<AppraisalScreen> createState() => _AppraisalScreenState();
}

class _AppraisalScreenState extends State<AppraisalScreen> with Busy {
  Appraisal get _a => widget.appraisal;
  late final StaffRepository _repo = widget.repository ?? StaffRepository(context.read<Session>().api);
  late final Map<String, int> _ratings = Map.of(_a.ratings);
  late final List<String> _topics = [..._usual, for (final t in _a.ratings.keys) if (!_usual.contains(t)) t];
  late final _strengths = TextEditingController(text: _a.strengths), _improve = TextEditingController(text: _a.improve), _goals = TextEditingController(text: _a.goals);
  final _comment = TextEditingController(), _topic = TextEditingController();

  @override
  void dispose() {
    for (final c in [_strengths, _improve, _goals, _comment, _topic]) {
      c.dispose();
    }
    super.dispose();
  }

  bool get _ready => _ratings.isNotEmpty && _goals.text.trim().isNotEmpty;
  bool get _changed => _ratings.length != _a.ratings.length || _ratings.entries.any((e) => _a.ratings[e.key] != e.value);
  Future<void> _write() => _repo.saveAppraisal(_a.id, ratings: _ratings, strengths: _strengths.text, improve: _improve.text, goals: _goals.text);

  Future<void> _save() => run(() async {
        await _write();
        if (mounted) Navigator.pop(context, 'The appraisal of ${widget.name} is saved. Only the staff office sees it.');
      });

  Future<void> _submit() async {
    if (!await ask(context, title: 'Hand it over to ${widget.name}?', text: 'They can read it from now on, and it cannot be changed any more.', yes: 'Hand it over')) return;
    await run(() async {
      await _write();
      await _repo.submitAppraisal(_a.id);
      if (mounted) Navigator.pop(context, '${widget.name} can read the appraisal now.');
    });
  }

  Future<void> _read() => run(() async {
        await _repo.acknowledge(_a.id, _comment.text);
        if (mounted) Navigator.pop(context, 'You have confirmed that you read your appraisal.');
      });

  void _add() {
    final t = _topic.text.trim();
    if (t.isEmpty || _topics.contains(t) || _topics.length >= 12) return;
    setState(() {
      _topics.add(t);
      _topic.clear();
    });
  }

  @override
  Widget build(BuildContext context) {
    final draft = _a.status == 'draft' && !widget.mine, now = widget.now();
    final body = ScreenList(wide: true, children: [
      PatientHeader(name: widget.name, lines: ['${shortDay(_a.from, now)} to ${shortDay(_a.to, now)}', if (_a.by.isNotEmpty) 'Written by ${_a.by}'], pills: [appraisalPill(_a, mine: widget.mine)]),
      problemBanner(),
      ...draft ? _form(context) : _text(context),
    ]);
    return Scaffold(
      appBar: AppBar(title: const Text('Appraisal')),
      body: draft ? KeepTyping(fields: [_strengths, _improve, _goals], also: () => _changed, child: body) : body,
    );
  }

  List<Widget> _form(BuildContext context) => [
        Panel(children: [
          const PanelTitle('How the work is done'),
          const Text('Rate what applies. What is left open is not counted.'),
          for (final t in _topics) ...[
            const SizedBox(height: 14),
            Text(t, style: Theme.of(context).textTheme.labelLarge),
            const SizedBox(height: 4),
            Wrap(spacing: 8, runSpacing: 2, children: [
              for (final (n, label) in _marks)
                ChoiceChip(label: Text(label, semanticsLabel: '$t: $label'), selected: _ratings[t] == n, onSelected: (on) => setState(() => on ? _ratings[t] = n : _ratings.remove(t))),
            ]),
          ],
          if (_topics.length < 12) ...[
            const SizedBox(height: 16),
            Row(children: [
              Expanded(child: TextField(controller: _topic, maxLength: 60, onSubmitted: (_) => _add(), decoration: const InputDecoration(labelText: 'Something else to rate (optional)', counterText: ''))),
              const SizedBox(width: 12),
              OutlinedButton(onPressed: _add, child: const Text('Add')),
            ]),
          ],
        ]),
        Panel(children: [
          for (final (c, label, helper) in [(_strengths, 'What goes well', null), (_improve, 'What could be better', null), (_goals, 'Goals', 'Agreed with ${widget.name}. Needed before it is handed over.')]) ...[
            const SizedBox(height: 6),
            TextField(controller: c, minLines: 2, maxLines: 8, maxLength: 3000, onChanged: (_) => setState(() {}), decoration: InputDecoration(labelText: label, helperText: helper, helperMaxLines: 2, alignLabelWithHint: true)),
          ],
        ]),
        Wrap(spacing: 12, runSpacing: 12, children: [
          FilledButton.icon(icon: const Icon(Icons.outgoing_mail), label: const Text('Hand it over'), onPressed: busy || !_ready ? null : _submit),
          OutlinedButton(onPressed: busy ? null : _save, child: Text(busy ? 'Saving…' : 'Save for later')),
        ]),
        if (!_ready) const Padding(padding: EdgeInsets.only(top: 8), child: Text('To hand it over, rate at least one thing and write the goals.', style: TextStyle(color: SaloraColors.muted))),
      ];

  List<Widget> _text(BuildContext context) => [
        Panel(children: [
          PanelTitle(_a.overall == null ? 'How the work is done' : 'How the work is done: ${_a.overall!.toStringAsFixed(1)} of 5'),
          for (final e in _a.ratings.entries) Amount(e.key, markText(e.value)),
          Said('What goes well', _a.strengths),
          Said('What could be better', _a.improve),
          Said('Goals', _a.goals),
        ]),
        if (_a.readAt != null) Panel(children: [PanelTitle(widget.mine ? 'You read it on ${shortDay(_a.readAt!, widget.now())}' : 'Read on ${shortDay(_a.readAt!, widget.now())}'), Text(_a.comment.isEmpty ? 'No comment.' : _a.comment)]),
        if (_a.readAt == null && !widget.mine) Notice.info('${widget.name} has not confirmed yet that they read it.'),
        if (_a.readAt == null && widget.mine)
          Panel(children: [
            const PanelTitle('Have you read it?'),
            const Text('Confirming only says that you read it, not that you agree. You can add a comment.'),
            const SizedBox(height: 12),
            TextField(controller: _comment, minLines: 2, maxLines: 6, maxLength: 2000, decoration: const InputDecoration(labelText: 'Your comment (optional)', alignLabelWithHint: true)),
            const SizedBox(height: 6),
            FilledButton(onPressed: busy ? null : _read, child: Text(busy ? 'Saving…' : 'I have read it')),
          ]),
      ];
}

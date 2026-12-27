import 'package:flutter/material.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../nursing/nursing_repository.dart' show dayAndTime;
import '../nursing/ward_part.dart' show Said;
import '../staff/staff_repository.dart' show hour;
import 'operation_screen.dart' show OperationHeader;
import 'theatre_repository.dart';

/// How well somebody is before an anaesthetic (ASA class).
const _classes = ['Healthy', 'A mild illness', 'A severe illness', 'An illness that is a danger to life', 'Would not live without the operation', 'Brain-dead, gives organs'];

/// Words that are written again and again, so that they need one press. Medicines are names only: how much is always written by the person.
const _often = {
  'drug': ['Propofol', 'Ketamine', 'Fentanyl', 'Suxamethonium', 'Atracurium', 'Bupivacaine', 'Lidocaine', 'Sevoflurane', 'Ephedrine', 'Antibiotic'],
  'fluid': ["Ringer's lactate", 'Normal saline', 'Blood', 'Urine', 'Blood lost'],
  'event': ['Asleep', 'Tube in place', 'Numb where needed', 'First cut', 'Last stitch', 'Tube out', 'Awake'],
};

const _units = {
  'drug': ['mg', 'mcg', 'g', 'mL', 'units', '%'],
  'fluid': ['mL'],
};

/// Read off the monitor together, every few minutes: one field for each, and only what is filled in is written down.
const _readings = [('Pulse', '/min'), ('Systolic pressure', 'mmHg'), ('Diastolic pressure', 'mmHg'), ('Oxygen', '%'), ('Carbon dioxide', 'mmHg'), ('Temperature', '°C')];

/// The anaesthetic, minute by minute. Nothing that was written can be changed; a mistake is corrected with another line.
class AnaesthesiaScreen extends StatefulWidget {
  const AnaesthesiaScreen({super.key, required this.operation, required this.repository, this.now = DateTime.now});

  final Operation operation;
  final TheatreRepository repository;
  final DateTime Function() now;

  @override
  State<AnaesthesiaScreen> createState() => _AnaesthesiaScreenState();
}

class _AnaesthesiaScreenState extends State<AnaesthesiaScreen> with Busy {
  final _before = TextEditingController(), _airway = TextEditingController(), _label = TextEditingController(), _value = TextEditingController(), _note = TextEditingController();
  final _numbers = {for (final (what, _) in _readings) what: TextEditingController()};
  late Operation _o = widget.operation;
  Anaesthesia? _a;
  bool _known = false, _emergency = false;
  String? _error, _said, _technique;
  int? _asa;
  String _kind = 'drug', _ago = '0', _unit = 'mg';

  @override
  void initState() {
    super.initState();
    _load();
  }

  List<TextEditingController> get _typed => [_before, _airway, _label, _value, _note, ..._numbers.values];

  @override
  void dispose() {
    for (final c in _typed) {
      c.dispose();
    }
    super.dispose();
  }

  /// [again]: also how far the operation is, since somebody else signs the patient in while this page is open.
  Future<void> _load({bool again = false}) async {
    try {
      final o = again ? await widget.repository.operation(_o.id) : _o, a = await widget.repository.anaesthesia(_o.id);
      if (mounted) {
        setState(() {
          _o = o;
          _a = a;
          _known = true;
          _error = null;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _begin() async {
    await run(() async {
      await widget.repository.beginAnaesthesia(_o.id, technique: _technique!, asa: _asa!, emergency: _emergency, assessment: _before.text.trim(), airway: _airway.text.trim());
      if (mounted) {
        setState(() {
          _said = 'The record is open.';
          _before.clear();
          _airway.clear();
        });
      }
    });
    if (mounted) await _load();
  }

  double? _in(TextEditingController c) => double.tryParse(c.text.trim().replaceAll(',', '.'));
  double? get _amount => _in(_value);

  /// A medicine or a fluid is nothing without its amount.
  String? get _missing => _kind == 'vital'
      ? (_numbers.values.any((c) => c.text.trim().isNotEmpty && _in(c) == null) ? 'One of them is not a number' : _numbers.values.every((c) => c.text.trim().isEmpty) ? 'Fill in one first' : null)
      : _label.text.trim().length < 2
      ? 'Say what first'
      : _value.text.trim().isNotEmpty && _amount == null
          ? 'That is not a number'
          : _kind != 'event' && _amount == null
              ? 'Say how much first'
              : null;

  Future<void> _write(Anaesthesia a) async {
    final ago = int.parse(_ago), note = _note.text.trim(), at = ago == 0 ? null : widget.now().subtract(Duration(minutes: ago));
    await run(() async {
      final done = <String>[];
      if (_kind == 'vital') {
        for (final (what, unit) in _readings) {
          final value = _in(_numbers[what]!);
          if (value == null) continue;
          await widget.repository.write(a.id, kind: 'vital', label: what, value: value, unit: unit, note: done.isEmpty ? note : '', at: at);
          done.add('${what.toLowerCase()} ${amountText(value)} $unit');
          _numbers[what]!.clear(); // written already, should the next one fail
        }
      } else {
        final label = _label.text.trim(), value = _kind == 'event' ? null : _amount;
        await widget.repository.write(a.id, kind: _kind, label: label, value: value, unit: _unit, note: note, at: at);
        done.add('$label${value == null ? '' : ' ${amountText(value)} $_unit'}');
      }
      if (mounted) {
        setState(() {
          _said = 'Written down: ${done.join(', ')}.';
          _label.clear();
          _value.clear();
          _note.clear();
          _ago = '0';
        });
      }
    });
    if (mounted) await _load();
  }

  Future<void> _close(Anaesthesia a) async {
    final sure = await ask(
      context,
      title: 'Close the anaesthesia record?',
      text: '${_o.over == null ? 'The operation is not over yet. ' : ''}After this nobody can add a line, not even you.',
      yes: 'Close the record',
    );
    if (!sure || !mounted) return;
    await run(() async {
      await widget.repository.closeAnaesthesia(a.id);
      if (mounted) setState(() => _said = 'The record is closed.');
    });
    if (mounted) await _load();
  }

  void _of(String kind) => setState(() {
        _kind = kind;
        _unit = _units[kind]?.first ?? '';
        _label.clear();
        _value.clear();
      });

  @override
  Widget build(BuildContext context) {
    final a = _a, o = _o, now = widget.now();
    return Scaffold(
      appBar: AppBar(title: const Text('Anaesthesia record'), actions: [IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: () => _load(again: true)), const SizedBox(width: 12)]),
      body: KeepTyping(
        fields: _typed,
        child: ScreenList(wide: true, children: [
          OperationHeader(o, now: now),
          if (_said != null && a != null && !a.open) Notice(_said!),
          if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
          if (!_known && _error == null) const Placeholders(),
          if (_known && a == null) _first(),
          if (a != null)
            !a.open
                ? Sides(main: [_log(a, now)], side: [_about(a, now)])
                : Sides(main: [
                    if (o.phases.contains('sign_in')) _form(a) else const Notice.info('Medicines and readings can be written down once the patient has been signed in.'),
                    _about(a, now),
                  ], side: [_log(a, now)]),
        ]),
      ),
    );
  }

  Widget _first() => Panel(children: [
        const PanelTitle('Before the anaesthetic'),
        const SizedBox(height: 4),
        Text('Which kind?', style: Theme.of(context).textTheme.labelLarge),
        const SizedBox(height: 4),
        Choices(options: anaesthetics, value: _technique, onChanged: (t) => setState(() => _technique = t)),
        const SizedBox(height: 4),
        DropdownButtonFormField<int>(
          value: _asa,
          isExpanded: true,
          decoration: const InputDecoration(labelText: 'How well is the patient? (ASA class)'),
          items: [for (final (i, c) in _classes.indexed) DropdownMenuItem(value: i + 1, child: Text('${i + 1}: $c', overflow: TextOverflow.ellipsis))],
          onChanged: (v) => setState(() => _asa = v),
        ),
        SwitchListTile(contentPadding: EdgeInsets.zero, title: const Text('It is an emergency'), value: _emergency, onChanged: (v) => setState(() => _emergency = v)),
        TextField(controller: _before, minLines: 2, maxLines: 5, maxLength: 4000, decoration: const InputDecoration(labelText: 'What was found before', hintText: 'Heart, lungs, medicines, last meal, anaesthetics before', counterText: '')),
        const SizedBox(height: 12),
        TextField(controller: _airway, minLines: 1, maxLines: 3, maxLength: 2000, decoration: const InputDecoration(labelText: 'Mouth, teeth and neck', counterText: '')),
        const SizedBox(height: 12),
        FilledButton.icon(
          icon: busy ? buttonSpinner : const Icon(Icons.add),
          label: Text(_technique == null ? 'Choose the kind first' : _asa == null ? 'Choose the ASA class first' : 'Open the record'),
          onPressed: busy || _technique == null || _asa == null ? null : _begin,
        ),
        if (problem != null) const SizedBox(height: 12),
        problemBanner(),
      ]);

  Widget _form(Anaesthesia a) {
    final often = _often[_kind] ?? const <String>[], units = _units[_kind] ?? const <String>[], missing = _missing;
    return Panel(children: [
      const PanelTitle('What is written down?'),
      const SizedBox(height: 4),
      Choices(options: anaesthesiaKinds, value: _kind, onChanged: _of),
      const SizedBox(height: 4),
      if (_kind == 'vital')
        Wrap(spacing: 12, runSpacing: 12, children: [
          for (final (what, unit) in _readings)
            SizedBox(
              width: 172,
              child: TextField(
                controller: _numbers[what],
                keyboardType: const TextInputType.numberWithOptions(decimal: true),
                textInputAction: TextInputAction.next,
                onChanged: (_) => setState(() {}),
                decoration: InputDecoration(labelText: what, suffixText: unit),
              ),
            ),
        ])
      else ...[
        Choices(options: [for (final w in often) (w, w)], value: often.contains(_label.text) ? _label.text : null, onChanged: (w) => setState(() => _label.text = w)),
        TextField(controller: _label, maxLength: 100, onChanged: (_) => setState(() {}), decoration: InputDecoration(labelText: _kind == 'drug' ? 'Which medicine' : 'What', counterText: '')),
      ],
      if (_kind == 'drug' || _kind == 'fluid') ...[
        const SizedBox(height: 10),
        TextField(
          controller: _value,
          keyboardType: const TextInputType.numberWithOptions(decimal: true),
          onChanged: (_) => setState(() {}),
          onSubmitted: (_) => missing == null && !busy ? _write(a) : null,
          decoration: InputDecoration(labelText: 'How much', suffixText: _unit),
        ),
        if (units.length > 1) ...[const SizedBox(height: 8), Choices(options: [for (final u in units) (u, u)], value: _unit, onChanged: (u) => setState(() => _unit = u))],
      ],
      const SizedBox(height: 10),
      TextField(controller: _note, maxLength: 1000, decoration: const InputDecoration(labelText: 'More, if needed', counterText: '')),
      const SizedBox(height: 10),
      Text('When', style: Theme.of(context).textTheme.labelLarge),
      const SizedBox(height: 4),
      Choices(options: const [('0', 'Now'), ('2', '2 minutes ago'), ('5', '5 minutes ago'), ('10', '10 minutes ago')], value: _ago, onChanged: (t) => setState(() => _ago = t)),
      const SizedBox(height: 8),
      Wrap(spacing: 12, runSpacing: 8, children: [
        FilledButton.icon(icon: busy ? buttonSpinner : const Icon(Icons.add), label: Text(missing ?? 'Write it down'), onPressed: busy || missing != null ? null : () => _write(a)),
        OutlinedButton.icon(icon: const Icon(Icons.lock_outline), label: const Text('Close the record'), onPressed: busy ? null : () => _close(a)),
      ]),
      // Below the buttons, so that nothing moves away under the finger of somebody who is in a hurry.
      if (_said != null || problem != null) const SizedBox(height: 12),
      if (_said != null && problem == null) Notice(_said!),
      problemBanner(),
    ]);
  }

  Widget _about(Anaesthesia a, DateTime now) => Panel(children: [
        PanelTitle(anaestheticText(a.technique)),
        IconLine(Icons.monitor_heart_outlined, 'ASA ${a.asa}${a.asa >= 1 && a.asa <= _classes.length ? ': ${_classes[a.asa - 1].toLowerCase()}' : ''}'),
        if (a.emergency) const IconLine(Icons.priority_high, 'An emergency', tone: SaloraColors.red),
        IconLine(Icons.edit_outlined, 'Opened ${a.startedAt == null ? '' : dayAndTime(a.startedAt!, now)}${a.by.isEmpty ? '' : ', ${a.by}'}', tone: SaloraColors.muted),
        if (a.closedAt != null) IconLine(Icons.lock_outline, 'Closed ${dayAndTime(a.closedAt!, now)}${a.closedBy.isEmpty ? '' : ', ${a.closedBy}'}', tone: SaloraColors.green),
        Said('Found before', a.assessment),
        Said('Mouth, teeth and neck', a.airway),
      ]);

  /// What one person wrote for the same minute stands on one line, as it was read off the monitor.
  List<({String at, String by, String words, String note})> _together(List<AnaesthesiaLine> lines) {
    final rows = <({String at, String by, String words, String note})>[];
    for (final e in lines) {
      final at = e.at == null ? '' : hour(e.at!), last = rows.lastOrNull;
      if (last != null && last.at == at && last.by == e.by && last.note.isEmpty && e.note.isEmpty) {
        rows.last = (at: at, by: e.by, words: '${last.words} · ${e.words}', note: '');
      } else {
        rows.add((at: at, by: e.by, words: e.words, note: e.note));
      }
    }
    return rows;
  }

  Widget _log(Anaesthesia a, DateTime now) {
    final begun = _o.begun;
    return Panel(children: [
      const PanelTitle('Minute by minute'),
      if (begun != null) Text('The operation began at ${hour(begun)}.', style: const TextStyle(color: SaloraColors.muted)),
      if (a.lines.isEmpty) const Text('Nothing written down yet.'),
      for (final e in _together(a.lines).reversed)
        MergeSemantics(
          child: Padding(
            padding: const EdgeInsets.symmetric(vertical: 6),
            child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
              SizedBox(width: 52, child: Text(e.at, style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w600, fontFeatures: [FontFeature.tabularFigures()]))),
              Expanded(
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text(e.words, style: const TextStyle(color: SaloraColors.ink)),
                  if (e.note.isNotEmpty) Text(e.note, style: const TextStyle(color: SaloraColors.ink)),
                  if (e.by.isNotEmpty && e.by != a.by) Text(e.by, style: const TextStyle(color: SaloraColors.muted)),
                ]),
              ),
            ]),
          ),
        ),
    ]);
  }
}

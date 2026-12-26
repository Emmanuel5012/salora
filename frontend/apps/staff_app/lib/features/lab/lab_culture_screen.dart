import 'package:flutter/material.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import 'lab_repository.dart';
import 'lab_request_screen.dart' show labPatientLines;

/// What grew in a culture and which medicines work against it: a first report, or a correction of one. Closes with true once it is saved.
class LabCultureScreen extends StatefulWidget {
  const LabCultureScreen({super.key, required this.item, required this.request, required this.repository});

  final LabItem item;
  final LabRequestDetail request;
  final LabRepository repository;

  @override
  State<LabCultureScreen> createState() => _LabCultureScreenState();
}

class _Organism {
  _Organism([String name = '', String count = '']) : name = TextEditingController(text: name), count = TextEditingController(text: count);

  final TextEditingController name, count;
  final List<_Medicine> medicines = [];

  void dispose() {
    name.dispose();
    count.dispose();
    for (final m in medicines) {
      m.name.dispose();
    }
  }
}

class _Medicine {
  _Medicine([String name = '', this.answer]) : name = TextEditingController(text: name);

  final TextEditingController name;
  String? answer;
}

class _LabCultureScreenState extends State<LabCultureScreen> with Busy {
  final _form = GlobalKey<FormState>();
  late final _gram = TextEditingController(text: widget.item.culture?.gramStain);
  late final _comment = TextEditingController(text: widget.item.culture?.comment);
  final _why = TextEditingController();
  late String? _growth = widget.item.culture?.growth;
  final List<_Organism> _organisms = [];
  bool _changed = false;

  /// A report that was already given in is corrected, which needs a reason. One that was sent back is simply entered again.
  bool get _correcting => widget.item.culture != null && widget.item.status != 'pending';

  @override
  void initState() {
    super.initState();
    for (final i in widget.item.culture?.isolates ?? const []) {
      _organisms.add(_Organism(i.organism, i.count)..medicines.addAll([for (final m in i.medicines) _Medicine(m.name, m.answer)]));
    }
  }

  @override
  void dispose() {
    for (final c in [_gram, _comment, _why]) {
      c.dispose();
    }
    for (final o in _organisms) {
      o.dispose();
    }
    super.dispose();
  }

  void _touch([VoidCallback? change]) => setState(() {
        change?.call();
        _changed = true;
      });

  Future<void> _save() async {
    if (_growth == null) return setState(() => problem = 'Choose whether anything grew.');
    if (!_form.currentState!.validate()) return setState(() => problem = 'Some fields need attention.');
    var saved = false;
    await run(() async {
      await widget.repository.enterCulture(widget.item.id, {
        'growth': _growth,
        if (_gram.text.trim().isNotEmpty) 'gram_stain': _gram.text.trim(),
        if (_comment.text.trim().isNotEmpty) 'comment': _comment.text.trim(),
        if (_correcting) 'correction_reason': _why.text.trim(),
        if (_growth == 'growth')
          'organisms': [
            for (final o in _organisms)
              {
                'name': o.name.text.trim(),
                if (o.count.text.trim().isNotEmpty) 'colony_count': o.count.text.trim(),
                'susceptibilities': [for (final m in o.medicines) {'antibiotic': m.name.text.trim(), 'interpretation': m.answer}],
              },
          ],
      });
      saved = true;
    });
    if (saved && mounted) Navigator.pop(context, true);
  }

  Widget _text(TextEditingController c, String label, {int lines = 1, int max = 1000, String? Function(String)? check}) => Padding(
        padding: const EdgeInsets.only(top: 12),
        child: TextFormField(
          controller: c,
          minLines: 1,
          maxLines: lines,
          maxLength: max > 300 ? max : null,
          decoration: InputDecoration(labelText: label),
          onChanged: (_) => _touch(),
          validator: (v) {
            final t = (v ?? '').trim();
            return check?.call(t) ?? (t.length > max ? 'At most $max characters' : null);
          },
        ),
      );

  Widget _organism(int n, _Organism o) => Panel(children: [
        Row(children: [
          Expanded(child: PanelTitle('Organism ${n + 1}')),
          IconButton(tooltip: 'Remove organism ${n + 1}', icon: const Icon(Icons.delete_outline), onPressed: () => _touch(() => _organisms.remove(o))),
        ]),
        Pair(_text(o.name, 'Name of the organism', max: 150, check: (t) => t.isEmpty ? 'Name the organism' : null), _text(o.count, 'Colony count (optional)', max: 40), from: 460),
        const SizedBox(height: 8),
        for (final (i, m) in o.medicines.indexed)
          Padding(
            padding: const EdgeInsets.only(bottom: 8),
            child: Pair(
              _text(m.name, 'Medicine ${i + 1}', max: 100, check: (t) => t.isEmpty ? 'Name the medicine' : o.medicines.where((x) => x.name.text.trim().toLowerCase() == t.toLowerCase()).length > 1 ? 'This medicine is listed twice' : null),
              Row(children: [
                Expanded(
                  child: Padding(
                    padding: const EdgeInsets.only(top: 12),
                    child: DropdownButtonFormField<String>(
                      value: m.answer,
                      isExpanded: true,
                      decoration: const InputDecoration(labelText: 'Result'),
                      items: const [DropdownMenuItem(value: 'S', child: Text('Susceptible')), DropdownMenuItem(value: 'I', child: Text('Intermediate')), DropdownMenuItem(value: 'R', child: Text('Resistant'))],
                      onChanged: (v) => _touch(() => m.answer = v),
                      validator: (v) => v == null ? 'Choose the result' : null,
                    ),
                  ),
                ),
                IconButton(tooltip: 'Remove medicine ${i + 1}', icon: const Icon(Icons.close), onPressed: () => _touch(() => o.medicines.remove(m))),
              ]),
              from: 460,
            ),
          ),
        TextButton.icon(icon: const Icon(Icons.add), label: const Text('Add a medicine'), onPressed: () => _touch(() => o.medicines.add(_Medicine()))),
      ]);

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: Text(_correcting ? 'Correct the culture report' : 'Culture report')),
        body: KeepTyping(
          fields: const [],
          also: () => _changed,
          child: Form(
            key: _form,
            // One child: a field that scrolls out of a lazy list is not checked by the form any more.
            child: ScreenList(children: [Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
              PatientHeader(name: widget.request.patient['name'] ?? 'Patient', lines: [...labPatientLines(widget.request), widget.item.test]),
              Panel(children: [
                const PanelTitle('Did anything grow?'),
                Choices(
                  options: const [('no_growth', 'No growth'), ('growth', 'Growth'), ('contaminated', 'Contaminated sample')],
                  value: _growth,
                  onChanged: (v) => _touch(() {
                    _growth = v;
                    if (v == 'growth' && _organisms.isEmpty) _organisms.add(_Organism());
                  }),
                ),
                _text(_gram, 'Gram stain (optional)', lines: 3),
                _text(_comment, 'Comment (optional)', lines: 4, max: 2000),
              ]),
              if (_growth == 'growth') ...[
                for (final (n, o) in _organisms.indexed) KeyedSubtree(key: ObjectKey(o), child: _organism(n, o)),
                Align(alignment: Alignment.centerLeft, child: OutlinedButton.icon(icon: const Icon(Icons.add), label: const Text('Add an organism'), onPressed: _organisms.length >= 6 ? null : () => _touch(() => _organisms.add(_Organism())))),
                const SizedBox(height: 12),
              ],
              if (_correcting) Panel(color: SaloraColors.soft(SaloraColors.amber), children: [const Text('The earlier report stays in the record. The new one is hidden from clinicians until it is verified.'), _text(_why, 'Why it was wrong', max: 500, check: (t) => t.length < 5 ? 'Say why, in at least 5 characters' : null)]),
              problemBanner(),
              FilledButton(onPressed: busy || _growth == 'growth' && _organisms.isEmpty ? null : _save, child: Text(busy ? 'Saving…' : 'Save the report')),
            ])]),
          ),
        ),
      );
}

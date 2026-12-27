import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../nursing/ward_part.dart' show openPage;
import '../staff/staff_parts.dart' show DayField;
import '../staff/staff_repository.dart' show dayOf, shortDay;
import 'operation_screen.dart';
import 'theatre_repository.dart';

/// Writes down something that stays in the body. Without a serial or lot number nobody could find this patient when the maker calls it back, so one of them is needed.
class ImplantDialog extends StatefulWidget {
  const ImplantDialog({super.key, required this.operation, required this.repository, required this.now});

  final Operation operation;
  final TheatreRepository repository;
  final DateTime now;

  @override
  State<ImplantDialog> createState() => _ImplantDialogState();
}

class _ImplantDialogState extends State<ImplantDialog> with Busy {
  final _name = TextEditingController(), _maker = TextEditingController(), _model = TextEditingController(), _serial = TextEditingController(), _lot = TextEditingController(), _site = TextEditingController();
  DateTime? _expires;

  @override
  void dispose() {
    for (final c in [_name, _maker, _model, _serial, _lot, _site]) {
      c.dispose();
    }
    super.dispose();
  }

  String? get _missing => _name.text.trim().length < 2 ? 'Name it first' : _serial.text.trim().isEmpty && _lot.text.trim().isEmpty ? 'Serial or lot number first' : null;

  Future<void> _save() => run(() async {
        await widget.repository.addImplant(widget.operation.id,
            name: _name.text.trim(), maker: _maker.text.trim(), model: _model.text.trim(), serial: _serial.text.trim(), lot: _lot.text.trim(), site: _site.text.trim(), expires: _expires);
        if (mounted) Navigator.pop(context, '${_name.text.trim()} is written down.');
      });

  @override
  Widget build(BuildContext context) {
    Widget field(TextEditingController c, String label, int most, {String? hint}) =>
        Padding(padding: const EdgeInsets.only(top: 10), child: TextField(controller: c, onChanged: (_) => setState(() {}), decoration: InputDecoration(labelText: label, hintText: hint, counterText: ''), maxLength: most));
    final today = dayOf(widget.now);
    return FormDialog(title: 'What stays in the body?', yes: _missing ?? 'Write it down', busy: busy, onYes: _missing != null ? null : _save, children: [
      problemBanner(),
      const Text('Copy it from the sticker on the package.'),
      field(_name, 'What it is', 255, hint: 'Hip stem, size 3'),
      field(_serial, 'Serial number', 80),
      field(_lot, 'Lot number', 80),
      field(_maker, 'Maker', 120),
      field(_model, 'Model number', 80),
      field(_site, 'Where in the body', 100, hint: 'Left hip'),
      const SizedBox(height: 10),
      DayField(label: 'Good until', value: _expires, first: today, last: DateTime(today.year + 20), open: today, clear: true, onChanged: (d) => setState(() => _expires = d)),
    ]);
  }
}

/// A maker calls something back: who has it?
class ImplantSearchScreen extends StatefulWidget {
  const ImplantSearchScreen({super.key, this.repository, this.now = DateTime.now});

  final TheatreRepository? repository;
  final DateTime Function() now;

  @override
  State<ImplantSearchScreen> createState() => _ImplantSearchScreenState();
}

class _ImplantSearchScreenState extends State<ImplantSearchScreen> with Busy {
  final _number = TextEditingController();
  String _kind = 'lot', _asked = '';
  List<Implant>? _found;

  @override
  void dispose() {
    _number.dispose();
    super.dispose();
  }

  Future<void> _find() => run(() async {
        final n = _number.text.trim(), repo = widget.repository ?? TheatreRepository(context.read<Session>().api);
        final found = await repo.findImplants(serial: _kind == 'serial' ? n : '', lot: _kind == 'lot' ? n : '');
        if (mounted) {
          setState(() {
            _found = found;
            _asked = n;
          });
        }
      });

  @override
  Widget build(BuildContext context) {
    final found = _found, ready = _number.text.trim().isNotEmpty && !busy, now = widget.now();
    return Scaffold(
      appBar: AppBar(title: const Text('Find an implant')),
      body: ScreenList(wide: true, children: [
        Panel(children: [
          const PanelTitle('Who has this in the body?'),
          const Text('For when a maker calls something back. Every search is kept in the audit trail.'),
          const SizedBox(height: 10),
          Choices(options: const [('lot', 'Lot number'), ('serial', 'Serial number')], value: _kind, onChanged: (k) => setState(() => _kind = k)),
          TextField(
            controller: _number,
            maxLength: 80,
            onChanged: (_) => setState(() {}),
            onSubmitted: (_) => ready ? _find() : null,
            decoration: InputDecoration(labelText: _kind == 'lot' ? 'Lot number' : 'Serial number', helperText: 'The whole number, exactly as on the sticker'),
          ),
          const SizedBox(height: 10),
          FilledButton.icon(icon: busy ? buttonSpinner : const Icon(Icons.search), label: const Text('Find'), onPressed: ready ? _find : null),
        ]),
        problemBanner(),
        if (found != null && found.isEmpty) Empty(icon: Icons.manage_search, title: 'Nobody has "$_asked" here.', text: 'Only what was written down in an operation can be found. Check the number once more.'),
        if (found != null && found.isNotEmpty) ...[
          Heading(found.length == 1 ? '1 found' : '${found.length} found'),
          if (found.length >= 200) const Notice('Only the newest 200 are shown.', icon: Icons.error_outline, tone: SaloraColors.red),
          Rows(titleHead: 'Patient', stateHead: 'State', children: [
            for (final i in found)
              RowCard(
                title: i.patientName.isEmpty ? 'Patient' : i.patientName,
                text: [
                  [i.mrn, i.name, i.site].where((w) => w.isNotEmpty).join(' · '),
                  [i.maker, i.numbers, if (i.at != null) 'put in ${shortDay(i.at!, now)}'].where((w) => w.isNotEmpty).join(' · '),
                ].join('\n'),
                pills: [i.removedAt == null ? const Pill('In the body', SaloraColors.accent, icon: Icons.memory) : Pill('Taken out ${shortDay(i.removedAt!, now)}', SaloraColors.muted, icon: Icons.remove)],
                onTap: () => openPage(context, OperationScreen(operationId: i.operationId, repository: widget.repository, now: widget.now)),
              ),
          ]),
        ],
      ]),
    );
  }
}

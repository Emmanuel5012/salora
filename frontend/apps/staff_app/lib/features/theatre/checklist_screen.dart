import 'package:flutter/material.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import 'operation_screen.dart' show OperationHeader;
import 'theatre_repository.dart';

/// One of the three moments at which the team stops and checks. Every line is ticked by itself: a single "all fine" would be pressed without reading.
class ChecklistScreen extends StatefulWidget {
  const ChecklistScreen({super.key, required this.operation, required this.repository, this.now = DateTime.now});

  final Operation operation;
  final TheatreRepository repository;
  final DateTime Function() now;

  @override
  State<ChecklistScreen> createState() => _ChecklistScreenState();
}

class _ChecklistScreenState extends State<ChecklistScreen> with Busy {
  final _so = <String>{};

  Future<void> _save() => run(() async {
        final o = widget.operation, phase = o.nextPhase!;
        await widget.repository.check(o.id, phase, o.nextItems);
        if (mounted) {
          Navigator.of(context).pop('${phaseText(phase)} is done. ${switch (phase) { 'sign_in' => 'The anaesthetic can begin. Time out comes next, before the first cut.', 'time_out' => 'The operation can begin.', _ => 'The operation can be ended.' }}');
        }
      });

  @override
  Widget build(BuildContext context) {
    final o = widget.operation, phase = o.nextPhase ?? '', left = o.nextItems.length - _so.length;
    return Scaffold(
      appBar: AppBar(title: Text('${phaseText(phase)}: ${phaseWhen(phase)}')),
      body: ScreenList(wide: true, children: [
        OperationHeader(o, now: widget.now()),
        Panel(children: [
          const PanelTitle('Everybody stops and listens'),
          const Text('Read each line aloud. Tick it only when it is so.'),
          const SizedBox(height: 8),
          for (final i in o.nextItems)
            CheckboxListTile(
              contentPadding: EdgeInsets.zero,
              controlAffinity: ListTileControlAffinity.leading,
              title: Text(checkText(i), style: const TextStyle(color: SaloraColors.ink)),
              value: _so.contains(i),
              onChanged: busy ? null : (on) => setState(() => on == true ? _so.add(i) : _so.remove(i)),
            ),
          const SizedBox(height: 8),
          const Text('Is one of them not so? Then stop, and put it right first. Nothing is saved until every line is ticked.', style: TextStyle(color: SaloraColors.muted)),
        ]),
        problemBanner(),
        Align(
          alignment: Alignment.centerLeft,
          child: FilledButton.icon(icon: busy ? buttonSpinner : const Icon(Icons.check), label: Text(left > 0 ? '$left still to check' : '${phaseText(phase)} is done'), onPressed: busy || left > 0 ? null : _save),
        ),
      ]),
    );
  }
}

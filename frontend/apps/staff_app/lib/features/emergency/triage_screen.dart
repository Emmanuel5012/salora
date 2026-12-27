import 'package:flutter/material.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../nursing/nursing_repository.dart' show dayAndTime;
import 'emergency_repository.dart';
import 'emergency_screens.dart';
import 'emergency_visit_screen.dart';

/// Every triage of a visit, the newest first. An earlier one is never changed, so it stays visible that somebody got better or worse.
class TriageHistory extends StatelessWidget {
  const TriageHistory(this.notes, {super.key, required this.now});

  final List<TriageNote> notes;
  final DateTime now;

  @override
  Widget build(BuildContext context) => Panel(children: [
        const PanelTitle('Triage'),
        for (final (i, n) in notes.reversed.indexed) ...[
          if (i > 0) const Divider(height: 24),
          Wrap(spacing: 8, runSpacing: 4, crossAxisAlignment: WrapCrossAlignment.center, children: [
            triagePill(n.colour),
            Text([if (n.at != null) dayAndTime(n.at!, now), if (n.by.isNotEmpty) 'by ${n.by}'].join(' '), style: const TextStyle(color: SaloraColors.muted)),
          ]),
          if (n.findings.isNotEmpty) Padding(padding: const EdgeInsets.only(top: 6), child: Text(n.findings, style: TextStyle(color: i == 0 ? SaloraColors.ink : SaloraColors.muted))),
        ],
      ]);
}

/// How soon this patient has to be seen, and what was found. Closes with what to say.
class TriageScreen extends StatefulWidget {
  const TriageScreen({super.key, required this.visit, required this.repository, this.now = DateTime.now});

  final EmergencyVisit visit;
  final EmergencyRepository repository;
  final DateTime Function() now;

  @override
  State<TriageScreen> createState() => _TriageScreenState();
}

class _TriageScreenState extends State<TriageScreen> with Busy {
  final _findings = TextEditingController();
  String? _colour;

  @override
  void dispose() {
    _findings.dispose();
    super.dispose();
  }

  Future<void> _save() => run(() async {
        await widget.repository.triage(widget.visit.id, _colour!, _findings.text.trim());
        if (mounted) Navigator.of(context).pop('Triage written down: ${triageText(_colour!)}.');
      });

  @override
  Widget build(BuildContext context) {
    final v = widget.visit, now = widget.now(), words = _findings.text.trim().length >= 3;
    return Scaffold(
      appBar: AppBar(title: Text(v.triage.isEmpty ? 'Triage' : 'Triage again')),
      body: KeepTyping(
        fields: [_findings],
        child: ScreenList(wide: true, children: [
          EmergencyHeader(v, now: now),
          Sides(main: [
            Panel(children: [
              const PanelTitle('How soon do they have to be seen?'),
              const SizedBox(height: 4),
              Choices(options: [for (final c in triageColours) (c.$1, '${c.$2}: ${c.$3.toLowerCase()}')], value: _colour, onChanged: (c) => setState(() => _colour = c)),
              if (_colour == 'red') const Notice('The doctors of this place are told at once.', icon: Icons.notifications_active_outlined, tone: SaloraColors.red),
              const SizedBox(height: 12),
              TextField(
                controller: _findings,
                minLines: 4,
                maxLines: 10,
                maxLength: 3000,
                onChanged: (_) => setState(() {}),
                decoration: const InputDecoration(labelText: 'What you found', hintText: 'Airway, breathing, circulation, how awake, pain'),
              ),
            ]),
            problemBanner(),
            Align(
              alignment: Alignment.centerLeft,
              child: FilledButton.icon(
                icon: busy ? buttonSpinner : const Icon(Icons.check),
                label: Text(_colour == null ? 'Choose how soon' : words ? 'Write down the triage' : 'Write what you found'),
                onPressed: busy || _colour == null || !words ? null : _save,
              ),
            ),
          ], side: [
            Panel(children: [const PanelTitle('Why they came'), Text(v.complaint)]),
            if (v.triage.isNotEmpty) TriageHistory(v.triage, now: now),
          ]),
        ]),
      ),
    );
  }
}

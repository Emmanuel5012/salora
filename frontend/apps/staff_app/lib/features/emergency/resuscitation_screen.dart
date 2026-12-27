import 'dart:async';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../vitals/vitals_screen.dart' show stamp;
import 'emergency_repository.dart';
import 'emergency_visit_screen.dart';
import 'leave_screen.dart';

/// Words that are said again and again in a resuscitation, so that they need one press. Medicines are names only: the dose is always written by the person.
const _often = {
  'rhythm': ['Asystole', 'PEA', 'Ventricular fibrillation', 'VT without a pulse', 'Pulse is back'],
  'compressions': ['Started', 'Changed over', 'Paused', 'Stopped'],
  'shock': <String>[],
  'drug': ['Adrenaline', 'Amiodarone', 'Glucose', 'Fluids'],
  'airway': ['Oxygen', 'Bag and mask', 'Laryngeal mask', 'Tube in the windpipe'],
  'access': ['Drip in the arm', 'Needle in the bone'],
  'note': ['Family told', 'Team changed'],
};

const _hints = {'shock': 'How many joules', 'drug': 'Which medicine, how much, and how it was given', 'rhythm': 'What the monitor shows'};

/// What was done to bring somebody back, minute by minute. Nothing that was written can be changed; a mistake is corrected with another line.
class ResuscitationScreen extends StatefulWidget {
  const ResuscitationScreen({super.key, required this.visit, required this.repository, this.now = DateTime.now});

  final EmergencyVisit visit;
  final EmergencyRepository repository;
  final DateTime Function() now;

  @override
  State<ResuscitationScreen> createState() => _ResuscitationScreenState();
}

class _ResuscitationScreenState extends State<ResuscitationScreen> with Busy {
  final _detail = TextEditingController();
  List<Resuscitation>? _all;
  String? _error, _said;
  String _kind = 'rhythm', _ago = '0';
  bool _died = false;
  Timer? _clockwork;

  @override
  void initState() {
    super.initState();
    _load();
    // Only the minutes since it began are drawn again.
    _clockwork = Timer.periodic(const Duration(seconds: 20), (_) {
      if (mounted && (_running?.running ?? false)) setState(() {});
    });
  }

  @override
  void dispose() {
    _clockwork?.cancel();
    _detail.dispose();
    super.dispose();
  }

  Resuscitation? get _running => _all?.where((r) => r.running).firstOrNull;

  Future<void> _load() async {
    try {
      final all = await widget.repository.resuscitations(widget.visit.id);
      if (mounted) {
        setState(() {
          _all = all;
          _error = null;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _write(Resuscitation r) async {
    final kind = _kind, detail = _detail.text.trim(), ago = int.parse(_ago);
    await run(() async {
      await widget.repository.write(r.id, kind, detail, at: ago == 0 ? null : widget.now().subtract(Duration(minutes: ago)));
      if (mounted) {
        setState(() {
          _said = 'Written down: ${resusKindText(kind).toLowerCase()}, $detail.';
          _detail.clear();
          _ago = '0';
        });
      }
    });
    if (mounted) await _load();
  }

  Future<void> _end(Resuscitation r) async {
    final how = await showDialog<String>(
      context: context,
      builder: (context) => SimpleDialog(title: const Text('How did the resuscitation end?'), children: [
        for (final e in resusEnds) SimpleDialogOption(onPressed: () => Navigator.pop(context, e.$1), child: Padding(padding: const EdgeInsets.symmetric(vertical: 8), child: Text(e.$2))),
      ]),
    );
    if (how == null || !mounted) return;
    await run(() async {
      await widget.repository.endResuscitation(r.id, how);
      if (mounted) {
        setState(() {
          _said = 'The resuscitation has ended: ${resusEndText(how).toLowerCase()}.';
          _died = how == 'deceased';
        });
      }
    });
    if (mounted) await _load();
  }

  Future<void> _death() async {
    final said = await Navigator.of(context).push(MaterialPageRoute<String>(builder: (_) => LeaveScreen(visit: widget.visit, repository: widget.repository, outcome: 'deceased', now: widget.now)));
    if (said != null && mounted) Navigator.of(context).pop(said);
  }

  @override
  Widget build(BuildContext context) {
    final v = widget.visit, all = _all, r = _running, now = widget.now();
    return Scaffold(
      appBar: AppBar(title: const Text('Resuscitation'), actions: [IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: _load), const SizedBox(width: 12)]),
      body: KeepTyping(
        fields: [_detail],
        child: ScreenList(wide: true, children: [
          EmergencyHeader(v, now: now),
          if (_said != null && r == null) Notice(_said!),
          if (_died)
            context.read<Session>().can('clinical-notes.sign')
                ? Align(alignment: Alignment.centerLeft, child: Padding(padding: const EdgeInsets.only(bottom: 12), child: FilledButton(onPressed: _death, child: const Text('Record the death'))))
                : const Notice('A doctor has to record the death now, with the time.', icon: Icons.info_outline, tone: SaloraColors.amber),
          problemBanner(),
          if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
          if (all == null && _error == null) const Placeholders(),
          if (all != null && all.isEmpty) const Empty(icon: Icons.monitor_heart_outlined, title: 'No resuscitation was written down.'),
          if (r != null) Sides(sideFirst: false, main: [_form(r)], side: [_log(r, now)]),
          for (final old in (all ?? const <Resuscitation>[]).reversed) if (!old.running) _log(old, now),
        ]),
      ),
    );
  }

  Widget _form(Resuscitation r) {
    final ready = _detail.text.trim().length >= 2;
    return Panel(children: [
      const PanelTitle('What was done?'),
      const SizedBox(height: 4),
      Choices(
        options: resusKinds,
        value: _kind,
        onChanged: (k) => setState(() {
          _kind = k;
          _detail.clear();
        }),
      ),
      if ((_often[_kind] ?? const []).isNotEmpty) ...[
        const SizedBox(height: 4),
        Choices(
          options: [for (final w in _often[_kind]!) (w, w)],
          value: _often[_kind]!.where((w) => _detail.text.startsWith(w)).firstOrNull,
          onChanged: (w) => setState(() {
            _detail.text = _kind == 'drug' ? '$w ' : w;
            _detail.selection = TextSelection.collapsed(offset: _detail.text.length);
          }),
        ),
      ],
      const SizedBox(height: 8),
      TextField(controller: _detail, maxLength: 1000, onChanged: (_) => setState(() {}), onSubmitted: (_) => ready && !busy ? _write(r) : null, decoration: InputDecoration(labelText: _hints[_kind] ?? 'In a few words')),
      const SizedBox(height: 4),
      Text('When', style: Theme.of(context).textTheme.labelLarge),
      const SizedBox(height: 4),
      Choices(options: const [('0', 'Now'), ('1', '1 minute ago'), ('2', '2 minutes ago'), ('5', '5 minutes ago')], value: _ago, onChanged: (a) => setState(() => _ago = a)),
      const SizedBox(height: 12),
      Wrap(spacing: 12, runSpacing: 8, children: [
        FilledButton.icon(icon: busy ? buttonSpinner : const Icon(Icons.add), label: const Text('Write it down'), onPressed: busy || !ready ? null : () => _write(r)),
        OutlinedButton.icon(icon: const Icon(Icons.stop_circle_outlined), label: const Text('End the resuscitation'), onPressed: busy ? null : () => _end(r)),
      ]),
      // Below the buttons, so that nothing moves away under the finger of somebody who is in a hurry.
      if (_said != null) Padding(padding: const EdgeInsets.only(top: 12), child: Notice(_said!)),
    ]);
  }

  Widget _log(Resuscitation r, DateTime now) {
    final from = r.startedAt ?? now;
    int minutes(DateTime t) => t.difference(from).inMinutes;
    return Panel(children: [
      PanelTitle(r.running ? 'Began ${_clock(from)}, ${minutes(now)} min ago' : 'Resuscitation from ${stamp(from)} to ${_clock(r.endedAt!)}'),
      if (!r.running) IconLine(Icons.flag_outlined, '${resusEndText(r.outcome)}, after ${minutes(r.endedAt!)} min', tone: r.outcome == 'rosc' ? SaloraColors.green : SaloraColors.muted),
      if (r.events.isEmpty) const Text('Nothing written down yet.'),
      for (final e in r.events.reversed)
        MergeSemantics(
          child: Padding(
            padding: const EdgeInsets.symmetric(vertical: 6),
            child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
              SizedBox(width: 52, child: Text(e.at == null ? '' : _clock(e.at!), style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w600, fontFeatures: [FontFeature.tabularFigures()]))),
              Expanded(
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text('${resusKindText(e.kind)}: ${e.detail}', style: const TextStyle(color: SaloraColors.ink)),
                  if (e.by.isNotEmpty) Text(e.by, style: const TextStyle(color: SaloraColors.muted)),
                ]),
              ),
            ]),
          ),
        ),
    ]);
  }
}

String _clock(DateTime t) => '${t.hour.toString().padLeft(2, '0')}:${t.minute.toString().padLeft(2, '0')}';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/api_client.dart';
import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../patients/allergy_box.dart';
import '../wards/ward_repository.dart';
import 'medicines.dart';
import 'nursing_repository.dart';
import 'ward_part.dart';

String seenOf(Round r) => '${r.seen} of ${r.onWard} seen';
const _againPill = Pill('To be seen again', SaloraColors.amber, icon: Icons.replay);

/// The ward's rounds: the one going on, a way to start one, and the earlier ones.
class RoundsPart extends StatefulWidget {
  const RoundsPart({super.key, required this.ward, required this.repository, this.turn = 0, this.now = DateTime.now});

  final Ward ward;
  final NursingRepository repository;
  final int turn;
  final DateTime Function() now;

  @override
  State<RoundsPart> createState() => _RoundsPartState();
}

class _RoundsPartState extends State<RoundsPart> with Busy {
  String? _said;

  Future<void> _open(String id, Future<void> Function() reload) async {
    final said = await openPage(context, RoundScreen(roundId: id, repository: widget.repository, now: widget.now));
    if (!mounted) return;
    setState(() => _said = said);
    await reload();
  }

  Future<void> _start(Future<void> Function() reload) => run(() async {
        try {
          final round = await widget.repository.startRound(widget.ward.id);
          if (mounted) await _open(round.id, reload);
        } on ApiException {
          await reload();           // someone else has just started one: show it
          rethrow;
        }
      });

  @override
  Widget build(BuildContext context) => WardPart<List<Round>>(
        turn: widget.turn,
        load: () => widget.repository.rounds(widget.ward.id),
        builder: (context, rounds, reload) {
          final now = widget.now(), open = rounds.where((r) => r.open).firstOrNull, ended = [for (final r in rounds) if (!r.open) r];
          return [
            if (_said != null) Notice(_said!),
            problemBanner(),
            if (open != null)
              Panel(children: [
                const PanelTitle('A round is going on'),
                Text([if (open.startedAt != null) 'Started ${dayAndTime(open.startedAt!, now)}', if (open.by.isNotEmpty) 'by ${open.by}'].join(' ')),
                const SizedBox(height: 10),
                Text(seenOf(open), style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w600)),
                const SizedBox(height: 6),
                Fraction(open.onWard == 0 ? 0 : open.seen / open.onWard),
                const SizedBox(height: 14),
                FilledButton.icon(icon: const Icon(Icons.arrow_forward), label: const Text('Go on with the round'), onPressed: () => _open(open.id, reload)),
              ]),
            if (open == null && widget.ward.isActive)
              Padding(
                padding: const EdgeInsets.only(bottom: 14),
                child: Align(alignment: Alignment.centerLeft, child: FilledButton.icon(icon: busy ? buttonSpinner : const Icon(Icons.directions_walk), label: const Text('Start a round'), onPressed: busy ? null : () => _start(reload))),
              ),
            if (rounds.isEmpty) const Empty(icon: Icons.directions_walk, title: 'No round has been recorded here yet.', text: 'On a round, what was found and planned is written down for each patient, and nobody is forgotten.'),
            Rows(titleHead: 'Round', stateHead: 'Patients', children: [
              for (final r in ended)
                RowCard(
                  title: r.startedAt == null ? 'Round' : dayAndTime(r.startedAt!, now),
                  text: r.by.isEmpty ? null : 'by ${r.by}',
                  pills: [Pill(seenOf(r), r.seen < r.onWard ? SaloraColors.amber : SaloraColors.green, icon: r.seen < r.onWard ? Icons.person_off_outlined : Icons.check)],
                  onTap: () => _open(r.id, reload),
                ),
            ]),
          ];
        },
      );
}

/// What was found and planned for one patient.
class RoundNote extends StatelessWidget {
  const RoundNote(this.e, {super.key, required this.now});

  final RoundEntry e;
  final DateTime now;

  @override
  Widget build(BuildContext context) => Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Said('Found', e.note),
        Said('Plan', e.plan),
        Padding(padding: const EdgeInsets.only(top: 8), child: Text([if (e.at != null) dayAndTime(e.at!, now), if (e.by.isNotEmpty) e.by].join(' · '), style: Theme.of(context).textTheme.bodySmall?.copyWith(color: SaloraColors.muted))),
      ]);
}

/// One round: who is still to be seen, and what was written about the others. Closes with what to say once it has ended.
class RoundScreen extends StatefulWidget {
  const RoundScreen({super.key, required this.roundId, this.repository, this.now = DateTime.now});

  final String roundId;
  final NursingRepository? repository;
  final DateTime Function() now;

  @override
  State<RoundScreen> createState() => _RoundScreenState();
}

class _RoundScreenState extends State<RoundScreen> with Busy {
  Round? _r;
  String? _error, _said;

  NursingRepository get _repo => widget.repository ?? NursingRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    setState(() => _error = null);
    try {
      final r = await _repo.round(widget.roundId);
      if (mounted) setState(() => _r = r);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _go(Widget page) async {
    final said = await openPage(context, page);
    if (!mounted) return;
    setState(() => _said = said);
    await _load();
  }

  Future<void> _end(Round r) async {
    final summary = await showDialog<String>(context: context, builder: (_) => _EndDialog(waiting: r.waiting));
    if (summary == null || !mounted) return;
    await run(() async {
      await _repo.endRound(r.id, summary);
      if (mounted) Navigator.of(context).pop('The round has ended: ${seenOf(r)}.');
    });
  }

  @override
  Widget build(BuildContext context) {
    final r = _r, now = widget.now(), medicines = seesMedicines(context.watch<Session>());
    return Scaffold(
      appBar: AppBar(title: const Text('Ward round'), actions: [IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: _load), const SizedBox(width: 12)]),
      body: ScreenList(wide: true, onRefresh: _load, children: [
        if (_said != null) Notice(_said!),
        if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
        if (r == null && _error == null) const Placeholders(),
        if (r != null) ...[
          Panel(children: [
            PanelTitle(r.wardName),
            Text([if (r.startedAt != null) 'Started ${dayAndTime(r.startedAt!, now)}', if (r.by.isNotEmpty) 'by ${r.by}'].join(' ')),
            if (r.endedAt != null) Text(['Ended ${dayAndTime(r.endedAt!, now)}', if (r.endedBy.isNotEmpty) 'by ${r.endedBy}'].join(' ')),
            const SizedBox(height: 10),
            Text(seenOf(r), style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w600)),
            const SizedBox(height: 6),
            Fraction(r.onWard == 0 ? 0 : r.seen / r.onWard),
            Said('Summary', r.summary),
          ]),
          problemBanner(),
          if (r.open && r.waiting.isNotEmpty) ...[
            const Heading('Still to be seen'),
            for (final w in r.waiting)
              Panel(key: ValueKey(w.who.stayId), children: [
                OnWardTitle(
                  w.who,
                  now: now,
                  pills: [if (w.last?.again ?? false) _againPill],
                  trailing: Wrap(spacing: 8, runSpacing: 8, children: [
                    if (medicines) OutlinedButton(onPressed: () => _go(MedicineChartScreen(stayId: w.who.stayId, repository: widget.repository, now: widget.now)), child: Text('Medicines', semanticsLabel: 'Medicines of ${w.who.name}')),
                    FilledButton.tonal(onPressed: () => _go(RoundEntryScreen(roundId: r.id, patient: w, repository: _repo, now: widget.now)), child: Text('Write', semanticsLabel: 'Write about ${w.who.name}')),
                  ]),
                ),
                if (w.last != null) Said(w.last!.plan.isEmpty ? 'Found last time' : 'Planned last time', '${w.last!.plan.isEmpty ? w.last!.note : w.last!.plan}\n${[if (w.last!.at != null) dayAndTime(w.last!.at!, now), if (w.last!.by.isNotEmpty) w.last!.by].join(' · ')}'),
              ]),
          ],
          if (r.open && r.onWard == 0) const Empty(icon: Icons.bed_outlined, title: 'Nobody is in this ward.'),
          if (r.open && r.onWard > 0 && r.waiting.isEmpty) const Notice('Everybody on the ward has been seen.'),
          if (r.open)
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 8),
              child: Align(alignment: Alignment.centerLeft, child: r.waiting.isEmpty ? FilledButton.icon(icon: busy ? buttonSpinner : const Icon(Icons.flag_outlined), label: const Text('End the round'), onPressed: busy ? null : () => _end(r)) : OutlinedButton.icon(icon: busy ? buttonSpinner : const Icon(Icons.flag_outlined), label: const Text('End the round'), onPressed: busy ? null : () => _end(r))),
            ),
          if (r.entries.isNotEmpty) ...[
            const Heading('Seen'),
            for (final e in r.entries) Panel(key: ValueKey(e.who.stayId), children: [OnWardTitle(e.who, now: now, pills: [if (e.again) _againPill]), RoundNote(e, now: now)]),
          ],
          if (!r.open && r.entries.isEmpty) const Empty(icon: Icons.directions_walk, title: 'Nobody was seen on this round.'),
        ],
      ]),
    );
  }
}

/// Says who would be left out, and closes with the summary, which may be empty.
class _EndDialog extends StatefulWidget {
  const _EndDialog({required this.waiting});

  final List<ToSee> waiting;

  @override
  State<_EndDialog> createState() => _EndDialogState();
}

class _EndDialogState extends State<_EndDialog> {
  final _summary = TextEditingController();

  @override
  void dispose() {
    _summary.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
        scrollable: true,
        title: const Text('End the round?'),
        content: SizedBox(
          width: 420,
          child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(widget.waiting.isEmpty ? 'Everybody was seen. Nothing can be added once it has ended.' : 'Not seen yet: ${widget.waiting.map((w) => w.who.at).join('; ')}. Nothing can be added once it has ended.'),
            const SizedBox(height: 12),
            TextField(controller: _summary, minLines: 2, maxLines: 5, maxLength: 4000, decoration: const InputDecoration(labelText: 'Summary for the ward (optional)')),
          ]),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(context), child: const Text('Back')),
          FilledButton(onPressed: () => Navigator.pop(context, _summary.text.trim()), child: const Text('End the round')),
        ],
      );
}

/// Writes down what was found and planned for one patient on a round.
class RoundEntryScreen extends StatefulWidget {
  const RoundEntryScreen({super.key, required this.roundId, required this.patient, required this.repository, this.now = DateTime.now});

  final String roundId;
  final ToSee patient;
  final NursingRepository repository;
  final DateTime Function() now;

  @override
  State<RoundEntryScreen> createState() => _RoundEntryScreenState();
}

class _RoundEntryScreenState extends State<RoundEntryScreen> with Busy {
  final _note = TextEditingController(), _plan = TextEditingController();
  bool _again = false;

  @override
  void dispose() {
    _note.dispose();
    _plan.dispose();
    super.dispose();
  }

  Future<void> _save() => run(() async {
        await widget.repository.seeOnRound(widget.roundId, widget.patient.who.stayId, note: _note.text, plan: _plan.text, again: _again);
        if (mounted) Navigator.of(context).pop('${widget.patient.who.name} has been seen.');
      });

  @override
  Widget build(BuildContext context) {
    final who = widget.patient.who, last = widget.patient.last, now = widget.now();
    final ready = _note.text.trim().length >= 3;
    return Scaffold(
      appBar: AppBar(title: const Text('Write about a patient')),
      body: KeepTyping(
        fields: [_note, _plan],
        also: () => _again,
        child: ScreenList(wide: true, children: [
          Sides(main: [
            PatientHeader(name: who.name, lines: [who.who(now)], pills: [if (who.bed.isNotEmpty) Pill('Bed ${who.bed}', SaloraColors.brandStrong, icon: Icons.bed_outlined), if (last?.again ?? false) _againPill]),
          ], side: [if (who.patientId.isNotEmpty) AllergyBox(who.patientId)]),
          Sides(sideFirst: true, main: [
            Panel(children: [
              const PanelTitle('This round'),
              TextField(controller: _note, minLines: 3, maxLines: 10, maxLength: 4000, onChanged: (_) => setState(() {}), decoration: const InputDecoration(labelText: 'What was found', hintText: 'How the patient is, what the examination and the readings show')),
              const SizedBox(height: 8),
              TextField(controller: _plan, minLines: 2, maxLines: 10, maxLength: 4000, decoration: const InputDecoration(labelText: 'Plan', hintText: 'What happens next, and who does it')),
              CheckboxListTile(contentPadding: EdgeInsets.zero, controlAffinity: ListTileControlAffinity.leading, title: const Text('To be seen again before the next round'), value: _again, onChanged: (v) => setState(() => _again = v ?? false)),
            ]),
            problemBanner(),
            Align(alignment: Alignment.centerLeft, child: FilledButton.icon(icon: busy ? buttonSpinner : const Icon(Icons.check), label: Text(ready ? 'Save: ${who.name} was seen' : 'Write what was found'), onPressed: busy || !ready ? null : _save)),
            const SizedBox(height: 12),
          ], side: [if (last != null) Panel(children: [const PanelTitle('Last time'), RoundNote(last, now: now)])]),
        ]),
      ),
    );
  }
}

/// What was found and planned on the rounds of one stay. The newest few, and the rest when asked for.
class StayRounds extends StatefulWidget {
  const StayRounds({super.key, required this.stayId, this.repository, this.now = DateTime.now});

  final String stayId;
  final NursingRepository? repository;
  final DateTime Function() now;

  @override
  State<StayRounds> createState() => _StayRoundsState();
}

class _StayRoundsState extends State<StayRounds> with AutomaticKeepAliveClientMixin {
  @override
  bool get wantKeepAlive => true;

  List<RoundEntry>? _list;
  String? _error;
  bool _all = false;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() => _error = null);
    try {
      final list = await (widget.repository ?? NursingRepository(context.read<Session>().api)).roundsOfStay(widget.stayId);
      if (mounted) setState(() => _list = list);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  @override
  Widget build(BuildContext context) {
    super.build(context);
    final list = _list, now = widget.now();
    return Panel(children: [
      const PanelTitle('Ward rounds'),
      if (_error != null) ...[ErrorBanner(_error!), TextButton(onPressed: _load, child: const Text('Try again'))] else if (list == null) const LoadingLines(bare: true) else if (list.isEmpty) const Text('Not seen on a round yet.') else ...[
        for (final (i, e) in (_all ? list : list.take(2)).indexed) ...[
          if (i > 0) const Padding(padding: EdgeInsets.only(top: 12), child: Divider(height: 1)),
          if (e.again) const Padding(padding: EdgeInsets.only(top: 8), child: _againPill),
          RoundNote(e, now: now),
        ],
        if (!_all && list.length > 2) TextButton(onPressed: () => setState(() => _all = true), child: Text('Show all ${list.length}')),
      ],
    ]);
  }
}

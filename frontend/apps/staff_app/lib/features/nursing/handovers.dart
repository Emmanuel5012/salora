import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/api_client.dart';
import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../wards/ward_repository.dart';
import 'nursing_repository.dart';
import 'ward_part.dart';

const _risks = <(String, String)>[('none', 'No special risk'), ('watch', 'Watch closely'), ('high', 'High risk')];

Pill? riskPill(String risk) => switch (risk) {
      'high' => const Pill('High risk', SaloraColors.red, icon: Icons.priority_high),
      'watch' => const Pill('Watch closely', SaloraColors.amber, icon: Icons.visibility_outlined),
      _ => null,
    };

Pill _received(Handover h, DateTime now) => h.waiting
    ? const Pill('Not received yet', SaloraColors.amber, icon: Icons.schedule)
    : Pill('Received${h.receivedBy.isEmpty ? '' : ' by ${h.receivedBy}'}', SaloraColors.green, icon: Icons.check);

/// Shift handovers of a ward: the newest first, and a way to write one.
class HandoversPart extends StatefulWidget {
  const HandoversPart({super.key, required this.ward, required this.repository, this.turn = 0, this.now = DateTime.now});

  final Ward ward;
  final NursingRepository repository;
  final int turn;
  final DateTime Function() now;

  @override
  State<HandoversPart> createState() => _HandoversPartState();
}

class _HandoversPartState extends State<HandoversPart> {
  String? _said;

  Future<void> _go(Widget page, Future<void> Function() reload) async {
    final said = await openPage(context, page);
    if (!mounted) return;
    setState(() => _said = said);
    await reload();
  }

  @override
  Widget build(BuildContext context) => WardPart<List<Handover>>(
        turn: widget.turn,
        load: () => widget.repository.handovers(widget.ward.id),
        builder: (context, list, reload) {
          final now = widget.now(), newest = list.firstOrNull;
          Future<void> open(Handover h) => _go(HandoverScreen(handoverId: h.id, repository: widget.repository, now: widget.now), reload);
          return [
            if (_said != null) Notice(_said!),
            if (newest != null && newest.waiting && !newest.isYours)
              Panel(children: [
                const PanelTitle('A handover is waiting for you'),
                Text('${shiftText(newest.shift)}${newest.at == null ? '' : ', ${dayAndTime(newest.at!, now)}'}${newest.by.isEmpty ? '' : ', from ${newest.by}'}. Read it, then confirm that you have received it.'),
                if (newest.highRisk > 0) Padding(padding: const EdgeInsets.only(top: 8), child: Pill('${newest.highRisk} at high risk', SaloraColors.red, icon: Icons.priority_high)),
                const SizedBox(height: 14),
                FilledButton.icon(icon: const Icon(Icons.arrow_forward), label: const Text('Read the handover'), onPressed: () => open(newest)),
              ]),
            Padding(
              padding: const EdgeInsets.only(bottom: 14),
              child: Align(alignment: Alignment.centerLeft, child: OutlinedButton.icon(icon: const Icon(Icons.edit_note), label: const Text('Write a handover'), onPressed: () => _go(WriteHandoverScreen(ward: widget.ward, repository: widget.repository, now: widget.now), reload))),
            ),
            if (list.isEmpty) const Empty(icon: Icons.sync_alt, title: 'No handover has been written here yet.', text: 'At the end of a shift, write for each patient what the next shift must know.'),
            Rows(titleHead: 'Handover', stateHead: 'State', children: [
              for (final h in list)
                RowCard(
                  title: '${shiftText(h.shift)}${h.at == null ? '' : ', ${dayAndTime(h.at!, now)}'}',
                  text: [if (h.by.isNotEmpty) h.isYours ? 'by you' : 'by ${h.by}', '${h.covered} of ${h.onWard} patients'].join(' · '),
                  pills: [_received(h, now), if (h.highRisk > 0) Pill('${h.highRisk} at high risk', SaloraColors.red, icon: Icons.priority_high)],
                  onTap: () => open(h),
                ),
            ]),
          ];
        },
      );
}

/// One handover as it was written: those at high risk first. The incoming nurse confirms that they have it.
class HandoverScreen extends StatefulWidget {
  const HandoverScreen({super.key, required this.handoverId, this.repository, this.now = DateTime.now});

  final String handoverId;
  final NursingRepository? repository;
  final DateTime Function() now;

  @override
  State<HandoverScreen> createState() => _HandoverScreenState();
}

class _HandoverScreenState extends State<HandoverScreen> with Busy {
  Handover? _h;
  String? _error;

  NursingRepository get _repo => widget.repository ?? NursingRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    setState(() => _error = null);
    try {
      final h = await _repo.handover(widget.handoverId);
      if (mounted) setState(() => _h = h);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _receive() => run(() async {
        try {
          await _repo.receive(widget.handoverId);
        } finally {
          if (mounted) await _load();           // someone else may have confirmed it meanwhile
        }
      });

  @override
  Widget build(BuildContext context) {
    final h = _h, now = widget.now();
    return Scaffold(
      appBar: AppBar(title: const Text('Shift handover'), actions: [IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: _load), const SizedBox(width: 12)]),
      body: ScreenList(wide: true, onRefresh: _load, children: [
        if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
        if (h == null && _error == null) const Placeholders(),
        if (h != null) ...[
          Panel(children: [
            PanelTitle('${shiftText(h.shift)}, ${h.wardName}'),
            Text([if (h.at != null) dayAndTime(h.at!, now), if (h.by.isNotEmpty) h.isYours ? 'written by you' : 'written by ${h.by}'].join(', ')),
            const SizedBox(height: 8),
            Wrap(spacing: 8, runSpacing: 4, crossAxisAlignment: WrapCrossAlignment.center, children: [_received(h, now), if (h.receivedAt != null) Text(dayAndTime(h.receivedAt!, now), style: const TextStyle(color: SaloraColors.muted))]),
            Said('For the whole ward', h.summary),
          ]),
          if (h.leftOut.isNotEmpty) Notice('Nothing was written about: ${h.leftOut.map((p) => p.at).join('; ')}. Ask before the other shift leaves.', icon: Icons.warning_amber_rounded, tone: SaloraColors.amber),
          for (final i in h.items)
            Panel(key: ValueKey(i.who.stayId), children: [
              OnWardTitle(i.who, now: now, pills: [if (riskPill(i.risk) != null) riskPill(i.risk)!]),
              if (Desk.of(context) && !largeText(context)) ...[
                Pair(Said('Situation', i.situation), Said('Background', i.background), gap: 24, from: 640),
                Pair(Said('Assessment', i.assessment), Said('What to do', i.recommendation), gap: 24, from: 640),
              ] else ...[
                Said('Situation', i.situation),
                Said('Background', i.background),
                Said('Assessment', i.assessment),
                Said('What to do', i.recommendation),
              ],
            ]),
          problemBanner(),
          if (h.waiting && !h.isYours) Align(alignment: Alignment.centerLeft, child: FilledButton.icon(icon: busy ? buttonSpinner : const Icon(Icons.check), label: const Text('I have received this handover'), onPressed: busy ? null : _receive)),
          if (h.waiting && h.isYours) const Notice.info('Somebody from the next shift confirms that they have received it.'),
        ],
      ]),
    );
  }
}

/// What is being written about one patient.
class _Draft {
  _Draft(this.who, this.last);

  OnWard who;
  HandoverItem? last;

  /// Chosen every time: someone who was watched closely must not become "no special risk" because nobody looked.
  String? risk;
  final situation = TextEditingController(), background = TextEditingController(), assessment = TextEditingController(), recommendation = TextEditingController();

  List<TextEditingController> get fields => [situation, background, assessment, recommendation];
  bool get empty => risk == null && fields.every((f) => f.text.trim().isEmpty);

  /// The server wants to know at least what is happening.
  bool get said => situation.text.trim().length >= 3;
  bool get ready => said && risk != null;

  void useLast() {
    final l = last!;
    risk = l.risk.isEmpty ? null : l.risk;
    for (final (field, text) in [(situation, l.situation), (background, l.background), (assessment, l.assessment), (recommendation, l.recommendation)]) {
      if (field.text.trim().isEmpty) field.text = text;
    }
  }

  Map<String, String> toJson() => {
        'admission_id': who.stayId, 'risk': risk!, 'situation': situation.text.trim(),
        for (final (key, field) in [('background', background), ('assessment', assessment), ('recommendation', recommendation)]) if (field.text.trim().isNotEmpty) key: field.text.trim(),
      };

  void dispose() {
    for (final f in fields) {
      f.dispose();
    }
  }
}

/// The handover at the end of a shift: something for the whole ward, and four short answers about each patient. Closes with what to say once it is sent.
class WriteHandoverScreen extends StatefulWidget {
  const WriteHandoverScreen({super.key, required this.ward, required this.repository, this.now = DateTime.now});

  final Ward ward;
  final NursingRepository repository;
  final DateTime Function() now;

  @override
  State<WriteHandoverScreen> createState() => _WriteHandoverScreenState();
}

class _WriteHandoverScreenState extends State<WriteHandoverScreen> with Busy {
  final _summary = TextEditingController();
  List<_Draft>? _patients;
  String? _shift, _lastId, _open, _error, _newer;

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _summary.dispose();
    for (final d in _patients ?? const <_Draft>[]) {
      d.dispose();
    }
    super.dispose();
  }

  /// What was typed stays with its patient when the ward is read again.
  Future<void> _load() async {
    setState(() => _error = null);
    try {
      final d = await widget.repository.draft(widget.ward.id);
      if (!mounted) return;
      final before = {for (final p in _patients ?? const <_Draft>[]) p.who.stayId: p};
      setState(() {
        _lastId = d.lastId;
        _patients = [
          for (final p in d.patients)
            (before.remove(p.who.stayId) ?? _Draft(p.who, p.last))
              ..who = p.who
              ..last = p.last,
        ];
        _open ??= _patients!.firstOrNull?.who.stayId;
      });
      WidgetsBinding.instance.addPostFrameCallback((_) {
        for (final gone in before.values) {
          gone.dispose();
        }
      });
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _send() async {
    final all = _patients!, out = [for (final p in all) if (!p.ready) p];
    final sure = out.isEmpty ||
        await ask(context, title: 'Leave ${out.length == 1 ? 'one patient' : '${out.length} patients'} out?', text: 'Nothing is written about ${out.map((p) => p.who.at).join('; ')}. The next shift is told that they were left out.', yes: 'Send it like this');
    if (!sure || !mounted) return;
    await run(() async {
      try {
        await widget.repository.sendHandover(widget.ward.id, shift: _shift!, summary: _summary.text, lastId: _lastId, items: [for (final p in all) if (p.ready) p.toJson()]);
      } on ApiException catch (e) {
        if (const ['handover_exists', 'not_on_ward'].contains(e.code)) {
          await _load();
          if (e.code == 'handover_exists' && mounted) setState(() => _newer = _lastId);
        }
        rethrow;
      }
      if (mounted) Navigator.of(context).pop('The handover is sent. Somebody from the next shift confirms that they have it.');
    });
  }

  @override
  Widget build(BuildContext context) {
    final all = _patients, now = widget.now();
    final written = all?.where((p) => p.ready).length ?? 0;
    final half = all?.where((p) => !p.ready && !p.empty).firstOrNull;
    final missing = _shift == null ? 'Choose the shift' : half != null ? (half.said ? 'Choose the risk for ${half.who.name}' : 'Say what is happening with ${half.who.name}') : written == 0 && _summary.text.trim().isEmpty ? 'Write something first' : null;
    return Scaffold(
      appBar: AppBar(title: const Text('Write a handover')),
      body: KeepTyping(
        fields: [_summary],
        also: () => _shift != null || (_patients?.any((p) => !p.empty) ?? false),
        child: ScreenList(wide: true, children: [
          if (_error != null) ...[ErrorBanner(_error!), Align(alignment: Alignment.centerLeft, child: TextButton(onPressed: _load, child: const Text('Try again')))],
          if (all == null && _error == null) const Placeholders(),
          if (all != null) ...[
            Panel(children: [
              PanelTitle(widget.ward.name),
              Text('Which shift is ending?', style: Theme.of(context).textTheme.labelLarge),
              const SizedBox(height: 4),
              Choices(options: shifts, value: _shift, onChanged: (v) => setState(() => _shift = v)),
              const SizedBox(height: 8),
              TextField(controller: _summary, minLines: 2, maxLines: 6, maxLength: 4000, onChanged: (_) => setState(() {}), decoration: const InputDecoration(labelText: 'For the whole ward (optional)', hintText: 'Staff, equipment, visitors, anything that is not about one patient')),
            ]),
            if (all.isEmpty) const Empty(icon: Icons.bed_outlined, title: 'Nobody is in this ward.'),
            if (all.isNotEmpty) Heading('Patients ($written of ${all.length} written)'),
            for (final p in all) _patient(p, now),
            problemBanner(),
            if (_newer != null)
              Padding(
                padding: const EdgeInsets.only(bottom: 12),
                child: Align(alignment: Alignment.centerLeft, child: OutlinedButton.icon(icon: const Icon(Icons.open_in_new), label: const Text('Read the other handover'), onPressed: () => openPage(context, HandoverScreen(handoverId: _newer!, repository: widget.repository, now: widget.now)))),
              ),
            Align(alignment: Alignment.centerLeft, child: FilledButton.icon(icon: busy ? buttonSpinner : const Icon(Icons.send_outlined), label: Text(missing ?? 'Send the handover'), onPressed: busy || missing != null ? null : _send)),
            const SizedBox(height: 12),
          ],
        ]),
      ),
    );
  }

  Widget _patient(_Draft p, DateTime now) {
    final open = _open == p.who.stayId, last = p.last, risk = riskPill(p.risk ?? '');
    final next = _patients!.skip(_patients!.indexOf(p) + 1).where((x) => !x.ready).firstOrNull;
    void changed(String _) => setState(() {});
    TextField field(TextEditingController c, String label, String hint) => TextField(controller: c, minLines: 2, maxLines: 8, maxLength: 2000, onChanged: changed, decoration: InputDecoration(labelText: label, hintText: hint, hintMaxLines: 2, counterText: ''));
    Widget gap(Widget w) => Padding(padding: const EdgeInsets.only(top: 12), child: w);
    return Panel(key: ValueKey(p.who.stayId), children: [
      OnWardTitle(
        p.who,
        now: now,
        pills: [
          p.ready ? const Pill('Written', SaloraColors.green, icon: Icons.check) : Pill(p.empty ? 'Nothing written yet' : 'Not finished', p.empty ? SaloraColors.muted : SaloraColors.amber, icon: Icons.edit_outlined),
          if (risk != null) risk,
        ],
        trailing: open ? null : OutlinedButton(onPressed: () => setState(() => _open = p.who.stayId), child: Text(p.empty ? 'Write' : 'Change', semanticsLabel: '${p.empty ? 'Write' : 'Change'}: ${p.who.name}')),
      ),
      if (open) ...[
        if (last != null)
          gap(Container(
            width: double.infinity,
            padding: const EdgeInsets.all(12),
            decoration: BoxDecoration(color: SaloraColors.page, borderRadius: BorderRadius.circular(12)),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text('Said last time${last.at == null ? '' : ', ${dayAndTime(last.at!, now)}'}', style: Theme.of(context).textTheme.labelLarge),
              if (riskPill(last.risk) != null) Padding(padding: const EdgeInsets.only(top: 6), child: riskPill(last.risk)!),
              Said('Situation', last.situation),
              Said('Background', last.background),
              Said('Assessment', last.assessment),
              Said('What to do', last.recommendation),
              if (p.empty) Padding(padding: const EdgeInsets.only(top: 8), child: TextButton(onPressed: () => setState(p.useLast), child: const Text('Start from this text'))),
            ]),
          )),
        const SizedBox(height: 14),
        Text('How closely must they be watched?', style: Theme.of(context).textTheme.labelLarge),
        const SizedBox(height: 4),
        Choices(options: _risks, value: p.risk, onChanged: (v) => setState(() => p.risk = v)),
        gap(Pair(field(p.situation, 'Situation', 'What is happening now'), Padding(padding: EdgeInsets.only(top: _stacked ? 12 : 0), child: field(p.background, 'Background', 'Why they are here, what was done')), from: 640)),
        gap(Pair(field(p.assessment, 'Assessment', 'What you think, readings that worry you'), Padding(padding: EdgeInsets.only(top: _stacked ? 12 : 0), child: field(p.recommendation, 'What to do', 'What the next shift must do, and when')), from: 640)),
        if (next != null) gap(Align(alignment: Alignment.centerRight, child: OutlinedButton.icon(icon: const Icon(Icons.arrow_downward), label: Text('Next: ${next.who.at}'), onPressed: () => setState(() => _open = next.who.stayId)))),
      ],
    ]);
  }

  bool get _stacked => MediaQuery.sizeOf(context).width < 720 || largeText(context);
}

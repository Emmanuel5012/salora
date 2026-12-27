import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/api_client.dart';
import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../patients/allergy_box.dart';
import '../patients/patient_repository.dart';
import '../prescribing/order_screen.dart' show stopMedicine;
import '../prescribing/prescribe_screen.dart';
import '../prescribing/prescribing_repository.dart';
import '../vitals/vitals_screen.dart' show stamp;
import '../wards/ward_repository.dart';
import 'nursing_repository.dart';
import 'ward_part.dart';

Pill dosePill(Dose d) => switch (d.status) {
      _ when d.replaced => const Pill('Replaced', SaloraColors.muted, icon: Icons.history),
      'given' => const Pill('Given', SaloraColors.green, icon: Icons.check),
      'refused' => const Pill('Refused', SaloraColors.amber, icon: Icons.do_not_disturb_alt),
      'held' => const Pill('Held back', SaloraColors.amber, icon: Icons.pause),
      'missed' => const Pill('Missed', SaloraColors.red, icon: Icons.event_busy_outlined),
      _ => Pill(d.status, SaloraColors.muted),
    };

/// One medicine: what was ordered, what was last recorded, and a button to record the next. It never says that a dose is due, because how often it is given
/// is written in the prescriber's own words.
class MedicineLine extends StatelessWidget {
  const MedicineLine(this.m, {super.key, required this.now, this.whose = '', this.onRecord, this.onStop, this.detailed = false});

  final OrderedMedicine m;
  final DateTime now;

  /// Whose medicine it is, for someone who hears the button instead of seeing what it is next to.
  final String whose;
  final VoidCallback? onRecord;

  /// For a doctor: end this medicine.
  final VoidCallback? onStop;
  final bool detailed;

  String get _ended {
    final why = m.stoppedBecause.isEmpty ? '' : ': ${m.stoppedBecause}';
    if (m.stoppedAt != null) return 'Stopped ${dayAndTime(m.stoppedAt!, now)}${m.stoppedBy.isEmpty ? '' : ' by ${m.stoppedBy}'}$why';
    if (m.status == 'rejected') return why.isEmpty ? 'The pharmacy did not approve it.' : 'The pharmacy did not approve it$why';
    return why.isEmpty ? 'The order was cancelled.' : 'Cancelled$why';
  }

  DateTime? get _ends => m.days == null || m.orderedAt == null ? null : m.orderedAt!.add(Duration(days: m.days!));

  @override
  Widget build(BuildContext context) {
    final style = Theme.of(context).textTheme, ends = _ends;
    final ordered = Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      Wrap(spacing: 8, runSpacing: 4, crossAxisAlignment: WrapCrossAlignment.center, children: [
        Text(m.name, style: style.titleSmall?.copyWith(fontSize: 15, color: SaloraColors.ink, fontWeight: FontWeight.w700)),
        if (m.controlled) const Pill('Controlled', SaloraColors.accent, icon: Icons.lock_outline),
        if (m.stopped) const Pill('Stopped', SaloraColors.red, icon: Icons.block),
        if (!m.stopped && ends != null && ends.isBefore(now)) Pill('Ordered for ${m.days} ${m.days == 1 ? 'day' : 'days'}, now over', SaloraColors.amber, icon: Icons.event_available_outlined),
      ]),
      Text(m.order, style: style.bodyMedium?.copyWith(color: SaloraColors.text)),
      if (m.instructions.isNotEmpty) Text(m.instructions, style: style.bodyMedium?.copyWith(color: SaloraColors.text)),
      if (detailed) ...[
        Text(
          [if (m.product.isNotEmpty) m.product, if (m.orderedAt != null) 'Ordered ${dayAndTime(m.orderedAt!, now)}', if (m.orderedBy.isNotEmpty) 'by ${m.orderedBy}', if (m.days != null) 'for ${m.days} ${m.days == 1 ? 'day' : 'days'}'].join(' · '),
          style: style.bodySmall?.copyWith(color: SaloraColors.muted),
        ),
        if (m.stopped) Text(_ended, style: style.bodyMedium?.copyWith(color: SaloraColors.red)),
      ],
      if (!m.stopped && m.unchecked) Text('Not checked by the pharmacy yet', style: style.bodySmall?.copyWith(color: SaloraColors.amber, fontWeight: FontWeight.w600)),
    ]);
    final last = LastDose(m, now: now);
    final whom = whose.isEmpty ? '' : ' for $whose';
    final button = onRecord == null && onStop == null
        ? null
        : Wrap(alignment: WrapAlignment.end, spacing: 8, runSpacing: 4, children: [
            if (onStop != null) TextButton(style: TextButton.styleFrom(foregroundColor: SaloraColors.red), onPressed: onStop, child: Text('Stop', semanticsLabel: 'Stop ${m.name}$whom')),
            if (onRecord != null) FilledButton.tonal(onPressed: onRecord, child: Text(m.stopped ? 'Earlier dose' : 'Record', semanticsLabel: m.stopped ? 'Record a dose of ${m.name}$whom from before it was stopped' : 'Record ${m.name}$whom')),
          ]);
    return LayoutBuilder(
      builder: (context, box) => Padding(
        padding: const EdgeInsets.symmetric(vertical: 10),
        child: Desk.of(context) && box.maxWidth >= 640 && !largeText(context)
            ? Row(crossAxisAlignment: CrossAxisAlignment.start, children: [Expanded(flex: 6, child: ordered), const SizedBox(width: 16), Expanded(flex: 5, child: last), if (button != null) ...[const SizedBox(width: 16), SizedBox(width: 100, child: Align(alignment: Alignment.topRight, child: button))]])
            : Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [ordered, const SizedBox(height: 6), last, if (button != null) Align(alignment: Alignment.centerRight, child: button)]),
      ),
    );
  }
}

/// What was last recorded about a medicine. When that was not "given", the last time it was given is said as well.
class LastDose extends StatelessWidget {
  const LastDose(this.m, {super.key, required this.now});

  final OrderedMedicine m;
  final DateTime now;

  String _said(Dose d) => ['${doseState(d.status)} ${d.at == null ? '' : '${dayAndTime(d.at!, now)} (${ago(d.at!, now)})'}', [if (d.amount.isNotEmpty) d.amount, if (d.by.isNotEmpty) d.by].join(', ')].where((w) => w.isNotEmpty).join('\n');

  @override
  Widget build(BuildContext context) {
    final last = m.last, given = m.lastGiven;
    if (last == null) return const IconLine(Icons.remove_circle_outline, 'Nothing recorded yet', tone: SaloraColors.muted);
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      IconLine(last.given ? Icons.check_circle_outline : Icons.info_outline, [_said(last), if (!last.given && last.reason.isNotEmpty) last.reason].join('\n'), tone: last.given ? SaloraColors.green : SaloraColors.amber),
      if (!last.given) IconLine(given == null ? Icons.remove_circle_outline : Icons.check_circle_outline, given == null ? 'Not given yet' : _said(given), tone: given == null ? SaloraColors.muted : SaloraColors.green),
    ]);
  }
}

List<Widget> allergyPills(List<AllergyLine>? list) => list == null
    ? const [Pill('Allergies are not shown to you', SaloraColors.muted, icon: Icons.visibility_off_outlined)]
    : list.isEmpty
        ? const [Pill('No allergies recorded', SaloraColors.muted)]
        : [for (final a in list) Pill('Allergy: ${a.allergen} (${a.severity})', SaloraColors.red, icon: Icons.warning_amber_rounded)];

/// The medicine round: everybody on the ward, bed by bed, with what they get and when it was last given.
class MedicinesPart extends StatefulWidget {
  const MedicinesPart({super.key, required this.ward, required this.repository, this.turn = 0, this.now = DateTime.now});

  final Ward ward;
  final NursingRepository repository;
  final int turn;
  final DateTime Function() now;

  @override
  State<MedicinesPart> createState() => _MedicinesPartState();
}

class _MedicinesPartState extends State<MedicinesPart> {
  String? _said;
  DateTime? _asOf;

  Future<List<PatientMedicines>> _load() async {
    final list = await widget.repository.wardMedicines(widget.ward.id);
    _asOf = widget.now();
    return list;
  }

  Future<void> _go(Widget page, Future<void> Function() reload) async {
    final said = await openPage(context, page);
    if (!mounted) return;
    setState(() => _said = said);
    await reload();
  }

  @override
  Widget build(BuildContext context) {
    final records = recordsNursing(context.watch<Session>()), now = widget.now();
    return WardPart<List<PatientMedicines>>(
      turn: widget.turn,
      load: _load,
      builder: (context, people, reload) => [
        if (_said != null) Notice(_said!),
        if (people.isEmpty) const Empty(icon: Icons.medication_outlined, title: 'Nobody is in this ward.'),
        if (people.isNotEmpty)
          Padding(
            padding: const EdgeInsets.only(bottom: 10),
            child: Text('As recorded at ${stamp(_asOf ?? now).substring(11)}. Press refresh before you start, so that you see what colleagues gave since.', style: const TextStyle(color: SaloraColors.muted)),
          ),
        for (final p in people)
          Panel(key: ValueKey(p.who.stayId), children: [
            OnWardTitle(
              p.who,
              now: now,
              pills: allergyPills(p.allergies),
              trailing: OutlinedButton(
                onPressed: () => _go(MedicineChartScreen(stayId: p.who.stayId, walk: [for (final x in people) x.who], repository: widget.repository, now: widget.now), reload),
                child: Text('Open chart', semanticsLabel: 'Open the chart of ${p.who.name}'),
              ),
            ),
            const SizedBox(height: 6),
            if (p.current.isEmpty) const Text('No medicines are ordered.', style: TextStyle(color: SaloraColors.muted)),
            for (final m in p.current) ...[
              const Divider(height: 1),
              MedicineLine(m, now: now, whose: p.who.name, onRecord: records ? () => _go(RecordMedicineScreen(who: p.who, facilityId: widget.ward.facilityId, medicine: m, repository: widget.repository, now: widget.now), reload) : null),
            ],
          ]),
      ],
    );
  }
}

/// Everything about one patient's medicines during a stay: what is ordered, what was stopped, and every entry that was made.
class MedicineChartScreen extends StatefulWidget {
  const MedicineChartScreen({super.key, required this.stayId, this.walk = const [], this.repository, this.now = DateTime.now});

  final String stayId;

  /// The ward's patients in the order of their beds, so that a medicine round goes on from here.
  final List<OnWard> walk;
  final NursingRepository? repository;
  final DateTime Function() now;

  @override
  State<MedicineChartScreen> createState() => _MedicineChartScreenState();
}

class _MedicineChartScreenState extends State<MedicineChartScreen> {
  MedicineChart? _c;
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
      final c = await _repo.chart(widget.stayId);
      if (mounted) setState(() => _c = c);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _record(OrderedMedicine m, {Dose? wrong}) async {
    final c = _c!;
    final said = await openPage(context, RecordMedicineScreen(who: c.who, facilityId: c.facilityId, medicine: m, wrong: wrong, repository: _repo, now: widget.now));
    if (!mounted) return;
    setState(() => _said = said);
    await _load();
  }

  static PatientSummary _patient(OnWard w) => PatientSummary(id: w.patientId, mrn: w.mrn, name: w.name, dateOfBirth: w.born, sex: w.sex, status: '');

  Future<void> _prescribe() async {
    final said = await openPage(context, PrescribeScreen(patient: _patient(_c!.who), place: ForStay(widget.stayId), now: widget.now));
    if (!mounted) return;
    setState(() => _said = said);
    await _load();
  }

  Future<void> _stop(OrderedMedicine m) async {
    try {
      final said = await stopMedicine(context, PrescribingRepository(context.read<Session>().api), itemId: m.id, name: m.name);
      if (said == null || !mounted) return;
      setState(() => _said = said);
      await _load();
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    final c = _c, now = widget.now(), records = recordsNursing(session), orders = prescribes(session) && (c?.open ?? false);
    final next = widget.walk.indexWhere((w) => w.stayId == widget.stayId) + 1;
    final stopped = [for (final m in c?.medicines ?? const <OrderedMedicine>[]) if (m.stopped) m];
    return Scaffold(
      appBar: AppBar(title: const Text('Medicines'), actions: [IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: _load), const SizedBox(width: 12)]),
      body: ScreenList(wide: true, onRefresh: _load, children: [
        if (_said != null) Notice(_said!),
        if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
        if (c == null && _error == null) const Placeholders(),
        if (c != null) ...[
          Sides(main: [
            PatientHeader(name: c.who.name, lines: [c.who.who(now)], pills: [Pill([c.wardName, if (c.who.bed.isNotEmpty) 'bed ${c.who.bed}'].join(', '), SaloraColors.brandStrong, icon: Icons.bed_outlined), if (!c.open) const Pill('The stay has ended', SaloraColors.muted, icon: Icons.logout)]),
          ], side: [if (c.who.patientId.isNotEmpty) AllergyBox(c.who.patientId, givingMedicine: true)]),
          const Heading('Ordered now'),
          if (orders) Align(alignment: Alignment.centerLeft, child: Padding(padding: const EdgeInsets.only(bottom: 12), child: FilledButton.icon(icon: const Icon(Icons.edit_note), label: const Text('Prescribe a medicine'), onPressed: _prescribe))),
          if (c.current.isEmpty) Empty(icon: Icons.medication_outlined, title: 'No medicines are ordered.', text: orders ? null : 'A doctor orders them with a prescription for this patient.'),
          if (c.current.isNotEmpty)
            Panel(children: [
              for (final (i, m) in c.current.indexed) ...[if (i > 0) const Divider(height: 1), MedicineLine(m, now: now, whose: c.who.name, detailed: true, onRecord: records && c.open ? () => _record(m) : null, onStop: orders ? () => _stop(m) : null)],
            ]),
          if (c.before.isNotEmpty)
            Panel(children: [
              const PanelTitle('Ordered here before this stay'),
              const Text('As far as this hospital knows, they were still taking these when they came in. The doctor decides which go on.'),
              for (final m in c.before)
                Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Expanded(child: IconLine(Icons.medication_outlined, ['${m.name}: ${m.order}', if (m.orderedAt != null) 'Ordered ${dayAndTime(m.orderedAt!, now)}'].join('\n'), tone: SaloraColors.muted)),
                  if (orders && m.id.isNotEmpty) TextButton(style: TextButton.styleFrom(foregroundColor: SaloraColors.red), onPressed: () => _stop(m), child: Text('Stop', semanticsLabel: 'Stop ${m.name} for ${c.who.name}')),
                ]),
            ]),
          const Heading('What was recorded'),
          if (c.entries.isEmpty) const Empty(icon: Icons.fact_check_outlined, title: 'Nothing recorded yet.'),
          Rows(titleHead: 'Medicine', stateHead: 'What happened', trailingHead: 'When', children: [
            for (final e in c.entries)
              RowCard(
                title: [e.name, if (e.amount.isNotEmpty) e.amount].join(', '),
                quiet: e.replaced,
                text: [
                  [if (e.by.isNotEmpty) 'by ${e.by}', if (e.witness.isNotEmpty) 'watched by ${e.witness}'].join(', '),
                  if (e.reason.isNotEmpty) e.reason,
                  if (e.replaced) 'This entry was wrong. A later one replaces it.',
                  if (e.isCorrection) 'Corrects an earlier entry',
                  if (e.at != null && e.recordedAt != null && e.recordedAt!.difference(e.at!).inMinutes > 60) 'Written down ${dayAndTime(e.recordedAt!, now)}',
                ].where((l) => l.isNotEmpty).join('\n'),
                pills: [dosePill(e)],
                trailing: e.at == null ? null : Text(dayAndTime(e.at!, now), textAlign: TextAlign.right, style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w600)),
                actions: [
                  if (records && !e.replaced) TextButton(onPressed: () => _record(c.medicines.firstWhere((m) => m.id == e.itemId), wrong: e), child: Text('Correct', semanticsLabel: 'Correct the entry for ${e.name}${e.at == null ? '' : ', ${dayAndTime(e.at!, now)}'}')),
                ],
              ),
          ]),
          if (stopped.isNotEmpty) ...[
            const Heading('Stopped during this stay'),
            Panel(children: [for (final (i, m) in stopped.indexed) ...[if (i > 0) const Divider(height: 1), MedicineLine(m, now: now, whose: c.who.name, detailed: true, onRecord: records && c.open && m.stoppedAt != null ? () => _record(m) : null)]]),
          ],
          if (next > 0 && next < widget.walk.length)
            Align(
              alignment: Alignment.centerRight,
              child: FilledButton.icon(
                icon: const Icon(Icons.arrow_forward),
                label: Text('Next: ${widget.walk[next].at}'),
                onPressed: () => Navigator.of(context).pushReplacement(MaterialPageRoute<void>(builder: (_) => MedicineChartScreen(stayId: widget.walk[next].stayId, walk: widget.walk, repository: widget.repository, now: widget.now))),
              ),
            ),
        ],
      ]),
    );
  }
}

const _reasons = {
  'refused': ['Feels sick', 'Does not want it', 'Asleep, did not want to be woken'],
  'held': ['Nothing by mouth', 'Blood pressure too low', 'Doctor asked to wait', 'Already taken at home'],
  'missed': ['Not in stock', 'Away from the ward', 'No line into a vein'],
};

/// Writes down what happened with one dose, or replaces a wrong entry ([wrong]) with a right one. Closes with what to say once it is recorded.
class RecordMedicineScreen extends StatefulWidget {
  const RecordMedicineScreen({super.key, required this.who, required this.facilityId, required this.medicine, required this.repository, this.wrong, this.now = DateTime.now});

  final OnWard who;
  final String facilityId;
  final OrderedMedicine medicine;
  final Dose? wrong;
  final NursingRepository repository;
  final DateTime Function() now;

  @override
  State<RecordMedicineScreen> createState() => _RecordMedicineScreenState();
}

class _RecordMedicineScreenState extends State<RecordMedicineScreen> with Busy {
  late OrderedMedicine _m = widget.medicine;
  late String? _state = widget.wrong?.status;
  late final _dose = TextEditingController(text: (widget.wrong?.amount ?? '').isEmpty ? _m.dose : widget.wrong!.amount);
  final _reason = TextEditingController(), _password = TextEditingController();

  /// Null is now.
  late DateTime? _at = widget.wrong?.at;
  List<Colleague>? _people;
  String? _witness, _peopleError;

  bool get _correcting => widget.wrong != null;
  bool get _given => _state == 'given';

  /// A second person watches a controlled medicine being given.
  bool get _watched => _given && _m.controlled;
  bool get _needsReason => _state != null && (!_given || _correcting || (_watched && _witness == null));

  @override
  void initState() {
    super.initState();
    if (_m.controlled) _loadPeople();
  }

  @override
  void dispose() {
    _password.clear();
    for (final c in [_dose, _reason, _password]) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _loadPeople() async {
    setState(() => _peopleError = null);
    try {
      final people = await widget.repository.witnesses(widget.facilityId);
      if (mounted) setState(() => _people = people);
    } catch (e) {
      if (mounted) setState(() => _peopleError = friendlyError(e));
    }
  }

  Future<void> _earlier() async {
    final now = widget.now(), first = _m.orderedAt ?? now.subtract(const Duration(days: 7)), at = _at ?? now;
    final d = await showDatePicker(context: context, initialDate: at, firstDate: DateTime(first.year, first.month, first.day), lastDate: now);
    if (d == null || !mounted) return;
    final t = await showTimePicker(context: context, initialTime: TimeOfDay.fromDateTime(at));
    if (t == null || !mounted) return;
    final picked = DateTime(d.year, d.month, d.day, t.hour, t.minute);
    setState(() {
      problem = picked.isAfter(widget.now()) ? 'That time has not come yet.' : _late(picked) ? 'The medicine was stopped ${dayAndTime(_m.stoppedAt!, now)}. Choose a time before that.' : null;
      if (problem == null) _at = picked;
    });
  }

  Future<void> _save() => run(() async {
        final witness = _watched ? _witness : null, password = _password.text;
        _password.clear();
        try {
          if (_correcting) {
            await widget.repository.correct(widget.wrong!.id, status: _state!, dose: _dose.text, reason: _reason.text, at: _at, witnessId: witness, witnessPassword: password);
          } else {
            await widget.repository.record(_m.id, seen: _m.entries, status: _state!, dose: _dose.text, reason: _reason.text, at: _at, witnessId: witness, witnessPassword: password);
          }
        } on ApiException catch (e) {
          // Somebody was quicker, or the first try did arrive: show what is on the chart now, and let the person decide again.
          if (e.code == 'chart_changed') {
            final now = (await widget.repository.chart(widget.who.stayId)).medicines.where((m) => m.id == _m.id).firstOrNull;
            if (now != null && mounted) setState(() => _m = now);
          }
          rethrow;
        }
        if (mounted) Navigator.of(context).pop(_correcting ? 'The entry for ${_m.name} is corrected. The wrong one stays on the chart, marked as replaced.' : '${_m.name}, ${_what()}: recorded for ${widget.who.name}.');
      });

  String _what() => _given ? '${_dose.text.trim()} given' : doseState(_state!).toLowerCase();

  /// After the doctor stopped it, only what happened before that can be written down. Correcting an entry is always possible.
  bool _late(DateTime t) => !_correcting && _m.stoppedAt != null && t.isAfter(_m.stoppedAt!);

  /// What is still missing, or null when it can be saved.
  String? _missing() {
    if (_state == null) return 'Choose what happened';
    if (_late(_at ?? widget.now())) return 'Choose when it was, before it was stopped';
    if (_given && _dose.text.trim().isEmpty) return 'Write the dose that was given';
    if (_watched && _witness != null && _password.text.isEmpty) return 'The witness types their password';
    if (_needsReason && _reason.text.trim().length < (_correcting ? 5 : 3)) return _watched && _witness == null && !_correcting ? 'Name a witness, or write why there is none' : 'Write the reason';
    return null;
  }

  @override
  Widget build(BuildContext context) {
    final now = widget.now(), last = _m.lastGiven;
    final style = Theme.of(context).textTheme;
    void changed(String _) => setState(() {});
    return Scaffold(
      appBar: AppBar(title: Text(_correcting ? 'Correct an entry' : 'Record a medicine')),
      body: KeepTyping(
        fields: [_dose, _reason, _password],
        also: () => _state != widget.wrong?.status || _at != widget.wrong?.at,
        child: ScreenList(wide: true, children: [
          Sides(main: [
            PatientHeader(name: widget.who.name, lines: [widget.who.who(now)], pills: [if (widget.who.bed.isNotEmpty) Pill('Bed ${widget.who.bed}', SaloraColors.brandStrong, icon: Icons.bed_outlined)]),
            Panel(children: [const PanelTitle('What was ordered'), MedicineLine(_m, now: now, detailed: true)]),
          ], side: [if (widget.who.patientId.isNotEmpty) AllergyBox(widget.who.patientId, givingMedicine: true)]),
          if (!_correcting && last?.at != null && now.difference(last!.at!).inMinutes < 60)
            Notice('This was given ${ago(last.at!, now)}${last.by.isEmpty ? '' : ' by ${last.by}'}. Make sure another dose is right.', icon: Icons.warning_amber_rounded, tone: SaloraColors.amber),
          if (_correcting)
            Notice('The entry to correct: ${doseState(widget.wrong!.status).toLowerCase()}${widget.wrong!.amount.isEmpty ? '' : ' ${widget.wrong!.amount}'}${widget.wrong!.at == null ? '' : ', ${dayAndTime(widget.wrong!.at!, now)}'}${widget.wrong!.by.isEmpty ? '' : ', by ${widget.wrong!.by}'}. It stays on the chart, marked as replaced.', icon: Icons.history, tone: SaloraColors.info),
          Panel(children: [
            PanelTitle(_correcting ? 'What really happened' : 'What happened'),
            Choices(options: doseStates, value: _state, onChanged: (v) => setState(() => _state = v)),
            if (_given) ...[
              const SizedBox(height: 8),
              ConstrainedBox(constraints: const BoxConstraints(maxWidth: 420), child: TextField(controller: _dose, maxLength: 100, onChanged: changed, decoration: InputDecoration(labelText: 'Dose that was given', helperText: 'Ordered: ${_m.dose}', helperMaxLines: 2))),
            ],
            if (_state != null) ...[
              const SizedBox(height: 8),
              Text(_given ? 'When it was given' : 'When', style: style.labelLarge),
              const SizedBox(height: 4),
              Wrap(spacing: 8, runSpacing: 4, crossAxisAlignment: WrapCrossAlignment.center, children: [
                if (!_correcting && _m.stoppedAt == null) ChoiceChip(label: const Text('Now'), selected: _at == null, onSelected: (_) => setState(() => _at = null)),
                ChoiceChip(label: Text(_at == null ? 'Earlier…' : dayAndTime(_at!, now)), selected: _at != null, onSelected: (_) => _earlier()),
              ]),
            ],
            if (_state != null && !_watched) ...[
              const SizedBox(height: 14),
              if (!_given && !_correcting) Choices(options: [for (final r in _reasons[_state] ?? const <String>[]) (r, r)], value: _reason.text, onChanged: (r) => setState(() => _reason.text = r)),
              _reasonField(changed),
            ],
          ]),
          if (_watched)
            Panel(children: [
              const PanelTitle('Who watched it being given'),
              const Text('This is a controlled medicine. A second person watches, and confirms by typing their own password here.'),
              const SizedBox(height: 12),
              if (_peopleError != null) ...[ErrorBanner(_peopleError!), TextButton(onPressed: _loadPeople, child: const Text('Try again'))],
              if (_people == null && _peopleError == null) const LoadingLines(bare: true),
              if (_people != null)
                ConstrainedBox(
                  constraints: const BoxConstraints(maxWidth: 420),
                  child: DropdownButtonFormField<String?>(
                    value: _witness,
                    isExpanded: true,
                    decoration: const InputDecoration(labelText: 'Witness'),
                    items: [const DropdownMenuItem(child: Text('Nobody could watch')), for (final p in _people!) DropdownMenuItem(value: p.id, child: Text(p.name, overflow: TextOverflow.ellipsis))],
                    onChanged: (v) => setState(() {
                      _witness = v;
                      _password.clear();
                    }),
                  ),
                ),
              const SizedBox(height: 14),
              if (_witness != null)
                ConstrainedBox(
                  constraints: const BoxConstraints(maxWidth: 420),
                  child: PasswordField(controller: _password, label: 'Password of ${_people!.firstWhere((p) => p.id == _witness).name}', helper: 'Sent once to confirm that they are here, and not kept.'),
                ),
              if (_witness == null || _correcting) _reasonField(changed),
            ]),
          problemBanner(),
          ListenableBuilder(
            listenable: _password,
            builder: (context, _) {
              final missing = _missing();
              return Align(
                alignment: Alignment.centerLeft,
                child: FilledButton.icon(
                  icon: busy ? buttonSpinner : const Icon(Icons.check),
                  label: Text(missing ?? (_correcting ? 'Correct the entry' : 'Record: ${_what()} ${_at == null ? 'now' : dayAndTime(_at!, now)}')),
                  onPressed: busy || missing != null ? null : _save,
                ),
              );
            },
          ),
        ]),
      ),
    );
  }

  Widget _reasonField(ValueChanged<String> changed) => TextField(
        controller: _reason,
        minLines: 1,
        maxLines: 4,
        maxLength: 500,
        onChanged: changed,
        decoration: InputDecoration(labelText: _correcting ? 'What was wrong with the entry' : _watched ? 'Why nobody could watch' : _given ? 'Note (optional)' : 'Reason'),
      );
}

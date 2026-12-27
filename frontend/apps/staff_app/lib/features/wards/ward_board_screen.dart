import 'dart:async';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../patients/patient_repository.dart';
import '../nursing/handovers.dart';
import '../nursing/medicines.dart';
import '../nursing/nursing_repository.dart';
import '../nursing/rounds.dart';
import '../patients/patient_search_screen.dart';
import '../vitals/vitals_screen.dart' show stamp;
import 'stay_forms.dart';
import 'stay_screen.dart';
import 'ward_repository.dart';
import 'ward_setup.dart';

Pill bedPill(String status) => switch (status) {
      'available' => const Pill('Free', SaloraColors.green, icon: Icons.check),
      'occupied' => const Pill('Occupied', SaloraColors.brandStrong, icon: Icons.bed_outlined),
      'cleaning' => const Pill('Being cleaned', SaloraColors.amber, icon: Icons.cleaning_services_outlined),
      'out_of_service' => const Pill('Out of use', SaloraColors.red, icon: Icons.block),
      _ => Pill(status, SaloraColors.muted),
    };

/// What someone looking for a bed needs to know, short enough to be read whole on a phone. The other counts are on the choices under the list.
String bedCounts(Ward w) => w.total == 0 ? 'no beds yet' : '${w.free} of ${w.total} free';

/// The parts of the ward page, for the people who work with each. Someone who only runs the beds sees the beds and nothing else.
List<(String, String)> wardParts(Session s) => [('beds', 'Beds'), if (seesMedicines(s)) ('medicines', 'Medicines'), if (seesRounds(s)) ('rounds', 'Rounds'), if (recordsNursing(s)) ('handovers', 'Handovers')];

/// One ward as it stands: every bed, who is in it, and which ones can take somebody. Patients are admitted, moved and discharged from here, and the ward's
/// medicines, rounds and handovers are beside it.
class WardBoardScreen extends StatefulWidget {
  const WardBoardScreen({super.key, this.wardId, this.repository, this.patients, this.lookEvery = const Duration(minutes: 1), this.now = DateTime.now});

  /// The ward to start with; otherwise the first one.
  final String? wardId;
  final WardRepository? repository;
  final PatientRepository? patients;

  /// How often to look for changes. The list on screen never moves by itself: a line says that something has changed.
  final Duration? lookEvery;
  final DateTime Function() now;

  @override
  State<WardBoardScreen> createState() => _WardBoardScreenState();
}

class _WardBoardScreenState extends State<WardBoardScreen> with Busy {
  Timer? _timer;
  List<Ward>? _wards;
  Map<String, String> _places = const {};
  late String? _id = widget.wardId;
  Ward? _ward, _newer;
  String _show = 'all', _part = 'beds';

  /// Counted up when the page is refreshed, so that the part on screen looks again.
  int _turn = 0;
  String? _error;

  /// What the server refused, said on the bed it was about.
  ({String bed, String text})? _refused;
  int _loadId = 0;

  WardRepository get _repo => widget.repository ?? WardRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
    if (widget.lookEvery != null) _timer = Timer.periodic(widget.lookEvery!, (_) => _look());
  }

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }

  Future<void> _load({bool keep = false}) async {
    final mine = ++_loadId;
    final setsUp = context.read<Session>().can('facilities.manage');
    setState(() {
      _error = null;
      _newer = null;
      if (!keep) _ward = null;
    });
    try {
      // A closed ward is only of interest to the people who can open it again.
      final wards = (await _repo.wards()).where((w) => w.isActive || setsUp).toList();
      if (!mounted || mine != _loadId) return;
      if (!wards.any((w) => w.id == _id)) _id = (wards.where((w) => w.isActive).firstOrNull ?? wards.firstOrNull)?.id;
      if (_places.isEmpty && {for (final w in wards) w.facilityId}.length > 1) _places = await facilityNames(_repo.api);
      final ward = _id == null ? null : await _repo.ward(_id!);
      if (!mounted || mine != _loadId) return;
      setState(() {
        _wards = wards;
        _ward = ward;
      });
    } catch (e) {
      if (mounted && mine == _loadId) setState(() => _error = friendlyError(e));
    }
  }

  /// Rows that change while someone reaches for one lead to the wrong patient, so a change is announced and the list waits to be asked.
  Future<void> _look() async {
    if (_ward == null || _part != 'beds' || busy || !mounted || !(ModalRoute.of(context)?.isCurrent ?? true)) return;
    final mine = _loadId;
    String sign(Ward w) => [for (final b in w.beds) '${b.id}${b.status}${b.note}${b.stay?.id}'].join('|');
    try {
      final w = await _repo.ward(_id!);
      if (mounted && mine == _loadId) setState(() => _newer = sign(w) == sign(_ward!) ? null : w);
    } catch (_) {
      // Nobody asked for this look; the next one, or a refresh, will say what is wrong.
    }
  }

  Future<void> _refresh() async {
    setState(() => _turn++);
    await _load(keep: true);
  }

  Future<void> _go(Widget screen) async {
    await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => screen));
    if (mounted) await _load(keep: true);
  }

  Future<void> _admit([Bed? bed]) async {
    final p = await Navigator.of(context).push(MaterialPageRoute<PatientSummary>(builder: (_) => PatientSearchScreen(pickMode: true, repository: widget.patients)));
    if (p == null || !mounted) return;
    await admit(context, p, wardId: _id, bedId: bed?.id, repository: widget.repository, now: widget.now);
    if (mounted) await _load(keep: true);
  }

  Future<void> _set(Bed b, String to, {String? note}) => run(() async {
        _refused = null;
        try {
          await _repo.setBed(b.id, to, note: note);
        } catch (e) {
          _refused = (bed: b.id, text: friendlyError(e));
        }
        await _load(keep: true);
      });

  Future<void> _outOfUse(Bed b) async {
    final why = await showDialog<String>(
      context: context,
      builder: (_) => ReasonDialog(title: 'Take bed ${b.label} out of use?', text: 'Nobody can be admitted to it until it is put back in use.', yes: 'Take out of use', max: 200, common: const ['Broken', 'Mattress missing', 'Being repaired', 'Kept for isolation']),
    );
    if (why != null) await _set(b, 'out_of_service', note: why);
  }

  Future<void> _setUp(Future<String?> Function() dialog) async {
    final id = await dialog();
    if (id == null || !mounted) return;
    _id = id;
    await _load();
  }

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    final wards = _wards, ward = _ward;
    final admits = session.can('admissions.manage'), setsUp = session.can('facilities.manage');
    final parts = wardParts(session), nursing = NursingRepository(_repo.api);
    return WorkScreen(
      title: 'Wards',
      icon: Icons.person_add_alt_1,
      label: 'Admit a patient',
      onPressed: _part == 'beds' && admits && session.can('patients.view') && (wards ?? const []).isNotEmpty ? _admit : null,
      actions: [
        IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: _refresh),
        if (setsUp && wards != null)
          PopupMenuButton<Future<String?> Function()>(
            tooltip: 'Set up wards and beds',
            icon: const Icon(Icons.tune),
            onSelected: _setUp,
            itemBuilder: (_) => [
              PopupMenuItem(value: () => addWard(context, _repo), child: const Text('Add a ward')),
              if (ward != null) ...[
                PopupMenuItem(value: () => addBeds(context, _repo, ward), child: Text('Add beds to ${ward.name}')),
                PopupMenuItem(value: () => editWard(context, _repo, ward), child: Text('Name and price of ${ward.name}')),
                PopupMenuItem(value: () => openOrClose(context, _repo, ward), child: Text(ward.isActive ? 'Close ${ward.name}' : 'Open ${ward.name} again')),
              ],
            ],
          ),
        const SizedBox(width: 12),
      ],
      body: ScreenList(wide: true, underButton: admits && _part == 'beds', onRefresh: _refresh, children: [
        if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
        if (wards == null && _error == null) const Placeholders(),
        if (wards != null && wards.isEmpty)
          Empty(
            icon: Icons.bed_outlined,
            title: 'No wards have been set up yet.',
            text: setsUp ? 'Add a ward with its beds, and patients can be admitted to it.' : 'An administrator adds the wards and their beds.',
            action: setsUp ? FilledButton.icon(icon: const Icon(Icons.add), label: const Text('Add a ward'), onPressed: () => _setUp(() => addWard(context, _repo))) : null,
          ),
        if (wards != null && wards.isNotEmpty) ...[
          Align(
            alignment: Alignment.centerLeft,
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 520),
              child: DropdownButtonFormField<String>(
                key: ValueKey(_id),
                value: _id,
                isExpanded: true,
                decoration: const InputDecoration(labelText: 'Ward', prefixIcon: Icon(Icons.meeting_room_outlined)),
                items: [
                  for (final w in wards)
                    DropdownMenuItem(
                      value: w.id,
                      child: Text([if (_places[w.facilityId] != null) '${_places[w.facilityId]}: ', w.name, w.isActive ? ' (${bedCounts(w)})' : ' (closed)'].join(), overflow: TextOverflow.ellipsis),
                    ),
                ],
                onChanged: (v) {
                  if (v == null || v == _id) return;
                  _id = v;
                  _refused = null;
                  _load();
                },
              ),
            ),
          ),
          const SizedBox(height: 4),
          if (parts.length > 1)
            Padding(
              padding: const EdgeInsets.only(bottom: 14),
              child: DefaultTabController(
                key: ValueKey(parts.length),
                length: parts.length,
                initialIndex: parts.indexWhere((p) => p.$1 == _part).clamp(0, parts.length - 1),
                child: TabBar(isScrollable: true, tabAlignment: TabAlignment.start, tabs: [for (final p in parts) Tab(text: p.$2)], onTap: (i) => setState(() => _part = parts[i].$1)),
              ),
            )
          else
            const SizedBox(height: 8),
          if (ward == null && _error == null) const Placeholders(),
          if (ward != null)
            ...switch (_part) {
              'medicines' => [MedicinesPart(key: ValueKey('m${ward.id}'), ward: ward, repository: nursing, turn: _turn, now: widget.now)],
              'rounds' => [RoundsPart(key: ValueKey('r${ward.id}'), ward: ward, repository: nursing, turn: _turn, now: widget.now)],
              'handovers' => [HandoversPart(key: ValueKey('h${ward.id}'), ward: ward, repository: nursing, turn: _turn, now: widget.now)],
              _ => _beds(session, ward, admits: admits),
            },
        ],
      ]),
    );
  }

  List<Widget> _beds(Session session, Ward ward, {required bool admits}) {
    final now = widget.now();
    final shown = switch (_show) { 'patients' => ward.beds.where((b) => b.status == 'occupied'), 'free' => ward.beds.where((b) => b.status == 'available'), 'other' => ward.beds.where((b) => b.status != 'occupied' && b.status != 'available'), _ => ward.beds }.toList();
    // Short labels get a column of their own; long ones stay readable in front of the name.
    final tags = ward.beds.every((b) => b.label.length <= 5);
    return [
      if (!ward.isActive) const Notice('This ward is closed. Nobody can be admitted to it.', icon: Icons.lock_outline, tone: SaloraColors.amber),
      if (ward.beds.isEmpty) Empty(icon: Icons.bed_outlined, title: '${ward.name} has no beds yet.', text: session.can('facilities.manage') ? null : 'An administrator adds them.', action: session.can('facilities.manage') ? FilledButton.icon(icon: const Icon(Icons.add), label: const Text('Add beds'), onPressed: () => _setUp(() => addBeds(context, _repo, ward))) : null),
      if (ward.beds.isNotEmpty)
        Choices(
          options: [('all', 'All beds (${ward.total})'), ('patients', 'Patients (${ward.occupied})'), ('free', 'Free (${ward.free})'), ('other', 'Not ready (${ward.other})')],
          value: _show,
          onChanged: (v) => setState(() => _show = v),
        ),
      if (_newer != null)
        Padding(
          padding: const EdgeInsets.only(bottom: 12),
          child: Semantics(
            liveRegion: true,
            child: OutlinedButton.icon(
              icon: const Icon(Icons.update),
              label: const Text('The ward has changed. Show it as it is now'),
              onPressed: () => setState(() {
                _ward = _newer;
                _newer = null;
              }),
            ),
          ),
        ),
      if (ward.beds.isNotEmpty && shown.isEmpty) Empty(icon: Icons.bed_outlined, title: switch (_show) { 'patients' => 'Nobody is in this ward.', 'free' => 'No bed is free.', _ => 'Every bed can be used.' }),
      Rows(leadingHead: 'Bed', titleHead: tags ? 'Patient' : 'Bed and patient', stateHead: 'State', trailingHead: 'Stay', children: [
        for (final b in shown)
          (() {
            final stay = b.stay, refused = _refused?.bed == b.id ? _refused!.text : null;
            final name = stay == null ? (b.status == 'occupied' ? 'Occupied' : 'Nobody') : stay.patientName ?? 'Occupied';
            return RowCard(
              key: ValueKey(b.id),
              edge: refused != null ? SaloraColors.red : null,
              leading: tags ? BedTag(b.label) : null,
              title: tags ? name : '${b.label}: $name',
              quiet: tags && b.status != 'occupied',
              text: [
                if (refused != null) refused,
                if (stay?.patientName != null) stay!.who(now),
                if (stay?.patientName != null && stay!.doctor.isNotEmpty) 'Responsible: ${stay.doctor}',
                if (b.note.isNotEmpty) b.note,
                if (const ['cleaning', 'out_of_service'].contains(b.status) && b.since != null) 'Since ${stamp(b.since!)}',
              ].join('\n'),
              pills: [bedPill(b.status)],
              trailing: stay?.day(now) == null ? null : Text('Day ${stay!.day(now)}', style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
              actions: admits ? _actions(session, ward, b) : const [],
              onTap: stay?.patientName == null ? null : () => _go(StayScreen(stayId: stay!.id, repository: widget.repository, now: widget.now)),
            );
          })(),
      ]),
    ];
  }

  List<Widget> _actions(Session session, Ward ward, Bed b) {
    final more = PopupMenuButton<VoidCallback>(tooltip: 'More for bed ${b.label}', enabled: !busy, icon: const Icon(Icons.more_vert), onSelected: (act) => act(), itemBuilder: (_) => [PopupMenuItem(value: () => _outOfUse(b), child: const Text('Take out of use'))]);
    return switch (b.status) {
      'available' => [
          if (ward.isActive && session.can('patients.view')) FilledButton.tonal(onPressed: busy ? null : () => _admit(b), child: Text('Admit here', semanticsLabel: 'Admit someone to bed ${b.label}')),
          more,
        ],
      'cleaning' => [FilledButton.tonal(onPressed: busy ? null : () => _set(b, 'available'), child: Text('Bed is ready', semanticsLabel: 'Bed ${b.label} is ready')), more],
      'out_of_service' => [OutlinedButton(onPressed: busy ? null : () => _set(b, 'available'), child: Text('Back in use', semanticsLabel: 'Put bed ${b.label} back in use'))],
      _ => const [],
    };
  }
}

/// A bed's label, the way it is written on the wall.
class BedTag extends StatelessWidget {
  const BedTag(this.label, {super.key});

  final String label;

  @override
  Widget build(BuildContext context) => Semantics(
        label: 'Bed $label',
        excludeSemantics: true,
        child: Container(
          constraints: const BoxConstraints(minWidth: 52, minHeight: 52),
          padding: const EdgeInsets.all(8),
          alignment: Alignment.center,
          decoration: BoxDecoration(color: SaloraColors.brandSoft, borderRadius: BorderRadius.circular(14)),
          child: Text(label, style: Theme.of(context).textTheme.titleMedium?.copyWith(color: SaloraColors.brandStrong, fontWeight: FontWeight.w700)),
        ),
      );
}

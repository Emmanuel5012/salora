import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/work_list.dart';
import '../appointments/appointment_list_screen.dart' show TimeTag;
import '../nursing/ward_part.dart' show openPage;
import '../patients/patient_repository.dart';
import '../staff/staff_repository.dart' show dayOf, hour, isoDay, mondayOf, period, plusDays, sameDay, shortDay;
import '../wards/ward_repository.dart' show ageText, facilityNames;
import 'implant_screens.dart';
import 'operation_screen.dart';
import 'plan_screen.dart';
import 'rooms_screen.dart';
import 'theatre_repository.dart';

/// Where an operation stands, in words.
Pill operationPill(OperationRow o) => switch (o.step) {
      'consent' => const Pill('Consent is missing', SaloraColors.amber, icon: Icons.draw_outlined),
      'sign_in' => const Pill('Ready to sign in', SaloraColors.info, icon: Icons.how_to_reg_outlined),
      'time_out' => const Pill('Signed in', SaloraColors.brandStrong, icon: Icons.how_to_reg_outlined),
      'start' => const Pill('Ready to begin', SaloraColors.brandStrong, icon: Icons.play_arrow_outlined),
      'sign_out' || 'complete' => Pill(o.begun == null ? 'Under way' : 'Under way since ${hour(o.begun!)}', SaloraColors.accent, icon: Icons.timelapse),
      'finished' => Pill(o.over == null ? 'Over' : 'Over at ${hour(o.over!)}', SaloraColors.green, icon: Icons.check),
      'in_recovery' => Pill(o.inRecovery == null ? 'In recovery' : 'In recovery since ${hour(o.inRecovery!)}', SaloraColors.info, icon: Icons.airline_seat_flat_outlined),
      'left_recovery' => Pill('Left recovery: ${recoveryPlaceText(o.leftTo).toLowerCase()}', SaloraColors.green, icon: Icons.check),
      _ => const Pill('Cancelled', SaloraColors.muted, icon: Icons.close),
    };

/// Planned for a time that has gone by.
bool isLate(OperationRow o, DateTime now) => o.planned && o.starts.isBefore(now.subtract(const Duration(minutes: 15)));

/// Operations, one line each. Without [patient] it is clear from the page whose they are; [dated] where they are of different days.
Widget operationRows(BuildContext context, List<OperationRow> rows, {bool patient = true, bool dated = false, Map<String, String> places = const {}, TheatreRepository? repository, required DateTime Function() now, required Future<void> Function(String? said) onBack}) => Rows(
      leadingHead: dated ? 'Day' : 'Time',
      titleHead: patient ? 'Patient and operation' : 'Operation',
      stateHead: 'State',
      children: [
        for (final o in rows)
          RowCard(
            edge: isLate(o, now()) ? SaloraColors.amber : null,
            leading: TimeTag(dated ? shortDay(o.starts, now()) : hour(o.starts)),
            title: patient ? o.patientName : o.what,
            text: [
              if (patient) o.what,
              [
                if (patient) ageText(o.born, now()) ?? '',
                if (patient) o.sex,
                '${dated ? '${hour(o.starts)} ' : ''}until ${hour(o.ends)}',
                o.room,
                o.surgeon,
                if (places.length > 1) places[o.facilityId] ?? '',
              ].where((w) => w.isNotEmpty).join(' · '),
            ].join('\n'),
            pills: [operationPill(o), if (isLate(o, now())) const Pill('Later than planned', SaloraColors.amber, icon: Icons.schedule), if (o.mine) const Pill('You are in the team', SaloraColors.brandStrong, icon: Icons.person_outline)],
            onTap: () async => onBack(await openPage(context, OperationScreen(operationId: o.id, repository: repository, now: now))),
          ),
      ],
    );

/// The operating list: one day of a week, in the order of the time.
class TheatreScreen extends StatefulWidget {
  const TheatreScreen({super.key, this.repository, this.lookEvery = const Duration(minutes: 1), this.now = DateTime.now});

  final TheatreRepository? repository;
  final Duration? lookEvery;
  final DateTime Function() now;

  @override
  State<TheatreScreen> createState() => _TheatreScreenState();
}

class _TheatreScreenState extends State<TheatreScreen> {
  var _list = GlobalKey<WorkListState<OperationRow>>();
  late DateTime _week = mondayOf(widget.now());
  late DateTime _first = dayOf(widget.now());
  Map<String, String> _places = const {};
  Set<String> _earlier = const {};
  String _place = '';
  String? _said;

  TheatreRepository get _repo => widget.repository ?? TheatreRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) async {
      try {
        final places = await facilityNames(_repo.api);
        if (mounted && places.length > 1) setState(() => _places = places);
      } catch (_) {
        // The choice of a place is only a help: the list itself says what is wrong.
      }
    });
  }

  Future<WorkPage<OperationRow>> _ask(String step, {String? page}) async {
    final d = await _repo.day(date: DateTime.parse(step), facilityId: _place.isEmpty ? null : _place);
    _earlier = {for (final o in d.earlier) o.id};
    return (rows: [...d.earlier, ...d.operations], next: null, counts: {for (final (day, n) in d.week) isoDay(day): n});
  }

  /// Another week, day or place is another list.
  void _show(DateTime day, {String? place}) => setState(() {
        _first = day;
        _week = mondayOf(day);
        _place = place ?? _place;
        _said = null;
        _list = GlobalKey();
      });

  Future<void> _back(String? said) async {
    if (mounted) setState(() => _said = said);
    await _list.currentState?.refresh();
  }

  Future<void> _plan() async {
    final made = await Navigator.of(context).push(MaterialPageRoute<PlannedOperation>(builder: (_) => PlanOperationScreen(repository: widget.repository, now: widget.now)));
    if (made == null || !mounted) return;
    _show(dayOf(made.day));
    await openPage(context, OperationScreen(operationId: made.id, said: made.said, repository: widget.repository, now: widget.now));
    if (mounted) await _back(null);
  }

  @override
  Widget build(BuildContext context) {
    final now = widget.now(), today = dayOf(now), session = context.watch<Session>();
    final days = [for (var i = 0; i < 7; i++) plusDays(_week, i)];
    return WorkScreen(
      title: 'Operating theatre',
      actions: [
        IconButton(tooltip: 'Find an implant', icon: const Icon(Icons.manage_search), onPressed: () => openPage(context, ImplantSearchScreen(repository: widget.repository, now: widget.now))),
        if (setsUpTheatre(session)) IconButton(tooltip: 'Rooms', icon: const Icon(Icons.meeting_room_outlined), onPressed: () => openPage(context, RoomsScreen(repository: widget.repository))),
        IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: () => _list.currentState?.refresh()),
      ],
      icon: Icons.add,
      label: 'Plan an operation',
      onPressed: _plan,
      body: WorkList<OperationRow>(
        key: _list,
        first: isoDay(_first),
        steps: [for (final d in days) (isoDay(d), sameDay(d, today) ? 'Today' : shortDay(d, d))],
        ask: _ask,
        lookEvery: widget.lookEvery,
        underButton: true,
        sign: (o) => '${o.id}${o.step}${o.starts}${o.ends}${o.roomId}${o.surgeonId}${o.anaesthetistId}',
        above: [
          if (_said != null) Notice(_said!),
          if (_places.length > 1) Choices(options: [('', 'All places'), for (final p in _places.entries) (p.key, p.value)], value: _place, onChanged: (p) => _show(_first, place: p)),
          Padding(
            padding: const EdgeInsets.only(bottom: 6),
            child: Wrap(spacing: 4, runSpacing: 4, crossAxisAlignment: WrapCrossAlignment.center, children: [
              Row(mainAxisSize: MainAxisSize.min, children: [
                IconButton(tooltip: 'The week before', icon: const Icon(Icons.chevron_left), onPressed: () => _show(plusDays(_week, -7))),
                Flexible(child: Semantics(header: true, liveRegion: true, child: Text(period(days.first, days.last, now), style: Theme.of(context).textTheme.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)))),
                IconButton(tooltip: 'The week after', icon: const Icon(Icons.chevron_right), onPressed: () => _show(plusDays(_week, 7))),
              ]),
              if (!sameDay(_week, mondayOf(now))) TextButton(onPressed: () => _show(today), child: const Text('Today')),
            ]),
          ),
        ],
        empty: (day) => Empty(icon: Icons.event_available_outlined, title: 'No operation is planned for ${day == isoDay(today) ? 'today' : shortDay(DateTime.parse(day), now)}.'),
        rows: (rows, _) {
          final open = [for (final o in rows) if (_earlier.contains(o.id)) o], day = [for (final o in rows) if (!_earlier.contains(o.id)) o];
          return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            if (open.isNotEmpty) ...[
              const Heading('Still open from earlier days'),
              operationRows(context, open, dated: true, places: _places, repository: widget.repository, now: widget.now, onBack: _back),
              const Heading('Today'),
              if (day.isEmpty) const Text('No operation is planned for today.'),
            ],
            if (day.isNotEmpty) operationRows(context, day, places: _places, repository: widget.repository, now: widget.now, onBack: _back),
          ]);
        },
      ),
    );
  }
}

/// The operations of one patient, from their record.
class PatientOperationsScreen extends StatefulWidget {
  const PatientOperationsScreen({super.key, required this.patient, this.repository, this.now = DateTime.now});

  final PatientSummary patient;
  final TheatreRepository? repository;
  final DateTime Function() now;

  @override
  State<PatientOperationsScreen> createState() => _PatientOperationsScreenState();
}

class _PatientOperationsScreenState extends State<PatientOperationsScreen> {
  final _list = GlobalKey<WorkListState<OperationRow>>();
  String? _said;

  Future<void> _plan() async {
    final made = await Navigator.of(context).push(MaterialPageRoute<PlannedOperation>(builder: (_) => PlanOperationScreen(patient: widget.patient, repository: widget.repository, now: widget.now)));
    if (made == null || !mounted) return;
    setState(() => _said = made.said);
    await _list.currentState?.refresh();
  }

  @override
  Widget build(BuildContext context) {
    final p = widget.patient;
    return WorkScreen(
      title: 'Operations',
      icon: Icons.add,
      label: 'Plan an operation',
      onPressed: const ['', 'active'].contains(p.status) ? _plan : null,
      body: WorkList<OperationRow>(
        key: _list,
        steps: const [('all', 'All')],
        lookEvery: null,
        underButton: true,
        ask: (_, {page}) async => (rows: await (widget.repository ?? TheatreRepository(context.read<Session>().api)).of(p.id), next: null, counts: const <String, int>{}),
        sign: (o) => o.id,
        above: [
          PatientHeader(name: p.name, lines: [[p.mrn, if (p.dateOfBirth.isNotEmpty) 'born ${p.dateOfBirth}'].join(' · ')]),
          if (_said != null) Notice(_said!),
        ],
        empty: (_) => const Empty(icon: Icons.healing_outlined, title: 'No operations yet.'),
        rows: (rows, reload) => operationRows(context, rows, patient: false, dated: true, repository: widget.repository, now: widget.now, onBack: (_) => reload()),
      ),
    );
  }
}

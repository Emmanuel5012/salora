import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../nursing/ward_part.dart';
import '../patients/allergy_box.dart';
import '../patients/patient_repository.dart';
import '../patients/patient_search_screen.dart';
import '../staff/staff_parts.dart' show DayField, HourField;
import '../staff/staff_repository.dart' show dayOf, hour, plusDays, sameDay, shortDay;
import '../wards/ward_repository.dart' show facilityNames;
import 'operation_screen.dart' show OperationHeader;
import 'rooms_screen.dart';
import 'theatre_repository.dart';

/// What was planned: where to find it, what to say about it, and its day.
typedef PlannedOperation = ({String id, String said, DateTime day});

/// Plans an operation, or gives one that has not begun another time, room or team. What is operated, and on which side, stays with the consent: another
/// operation is planned anew.
class PlanOperationScreen extends StatefulWidget {
  const PlanOperationScreen({super.key, this.patient, this.like, this.moving, this.repository, this.now = DateTime.now});

  final PatientSummary? patient;

  /// One that was cancelled, to plan again.
  final Operation? like;
  final Operation? moving;
  final TheatreRepository? repository;
  final DateTime Function() now;

  @override
  State<PlanOperationScreen> createState() => _PlanOperationScreenState();
}

class _PlanOperationScreenState extends State<PlanOperationScreen> with Busy {
  Operation? get _from => widget.moving ?? widget.like;

  late final _what = TextEditingController(text: widget.like?.procedure), _notes = TextEditingController(text: widget.like?.notes);
  late PatientSummary? _patient = widget.patient;
  List<Room>? _rooms;
  Map<String, String> _places = const {};
  List<TheatrePerson>? _people;
  String? _room, _surgeon, _anaesthetist, _error;
  late String? _side = widget.like == null || widget.like!.side.isEmpty ? null : widget.like!.side;
  late DateTime _day;
  late TimeOfDay _begin, _end;
  int _turn = 0;

  /// What else is in the room on that day, as far as it is known.
  List<OperationRow> _there = const [];

  TheatreRepository get _repo => widget.repository ?? TheatreRepository(context.read<Session>().api);
  Room? get _chosen => _rooms?.where((r) => r.id == _room).firstOrNull;

  @override
  void initState() {
    super.initState();
    final now = widget.now(), m = widget.moving;
    // The next full hour, or the hours it had.
    final start = m?.starts ?? DateTime(now.year, now.month, now.day, now.hour + 1), end = m?.ends ?? start.add(const Duration(hours: 1));
    _day = dayOf(start);
    _begin = TimeOfDay.fromDateTime(start);
    _end = TimeOfDay.fromDateTime(end);
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  @override
  void dispose() {
    _what.dispose();
    _notes.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() => _error = null);
    try {
      final all = await _repo.rooms(), places = await facilityNames(_repo.api);
      if (!mounted) return;
      final rooms = [for (final r in all) if (r.open && places.containsKey(r.facilityId) && (widget.moving == null || r.facilityId == widget.moving!.facilityId)) r];
      setState(() {
        _rooms = rooms;
        _places = places;
        _room = rooms.any((r) => r.id == _from?.roomId) ? _from!.roomId : rooms.length == 1 ? rooms.first.id : null;
      });
      await _team();
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  /// Who can be planned depends on the place of the room.
  Future<void> _team() async {
    final place = _chosen?.facilityId;
    if (place == null) return;
    final people = await _repo.people(place);
    if (!mounted || _chosen?.facilityId != place) return;
    String? here(String? id) => people.any((p) => p.id == id) ? id : null;
    setState(() {
      _people = people;
      _surgeon = here(_surgeon) ?? here(_from?.surgeonId) ?? people.where((p) => p.doctor && p.isYou).firstOrNull?.id;
      _anaesthetist = here(_anaesthetist) ?? here(_from?.anaesthetistId);
      if (_anaesthetist == _surgeon) _anaesthetist = null;
      _turn++;
    });
  }

  Future<void> _choose(String? room) async {
    final before = _chosen?.facilityId;
    setState(() {
      _room = room;
      _there = const [];
      _turn++;
      if (_chosen?.facilityId != before) _people = null;
    });
    if (_people == null) {
      try {
        await _team();
      } catch (e) {
        if (mounted) setState(() => _error = friendlyError(e));
      }
    }
  }

  DateTime _at(DateTime d, TimeOfDay t) => DateTime(d.year, d.month, d.day, t.hour, t.minute);
  DateTime get _starts => _at(_day, _begin);
  bool get _overnight => _end.hour * 60 + _end.minute <= _begin.hour * 60 + _begin.minute;
  DateTime get _ends => _at(_overnight ? plusDays(_day, 1) : _day, _end);

  /// Another operation in the room at that time. The server would refuse it, but here it can be seen while choosing.
  OperationRow? get _inTheWay => _there.where((o) => o.id != widget.moving?.id && o.starts.isBefore(_ends) && o.ends.isAfter(_starts)).firstOrNull;

  /// What is still missing, said on the button.
  String? get _missing => widget.moving == null && widget.like == null && _patient == null
      ? 'Find the patient first'
      : widget.moving == null && _what.text.trim().length < 3
          ? 'Write which operation first'
          : widget.moving == null && _side == null
              ? 'Choose the side first'
              : _room == null
                  ? 'Choose the room first'
                  : _surgeon == null
                      ? 'Choose the surgeon first'
                      : _ends.difference(_starts) > const Duration(hours: 12)
                          ? 'No longer than 12 hours'
                          : _ends.isBefore(widget.now())
                              ? 'That time is over'
                              : _inTheWay != null
                                  ? 'The room is taken then'
                                  : null;

  String get _when => '${shortDay(_starts, widget.now())}, ${hour(_starts)}';

  Future<void> _save() => run(() async {
        final m = widget.moving;
        if (m != null) {
          await _repo.move(m.id, roomId: _room!, from: _starts, until: _ends, surgeonId: _surgeon!, anaesthetistId: _anaesthetist);
          if (mounted) Navigator.of(context).pop('Planned for $_when now, in ${_chosen!.name}. The team has been told.');
          return;
        }
        final id = await _repo.plan(
          facilityId: _chosen!.facilityId,
          patientId: _patient?.id ?? widget.like!.patientId,
          roomId: _room!,
          procedure: _what.text.trim(),
          side: _side!,
          from: _starts,
          until: _ends,
          surgeonId: _surgeon!,
          anaesthetistId: _anaesthetist,
          notes: _notes.text.trim(),
        );
        if (mounted) Navigator.of(context).pop<PlannedOperation>((id: id, said: 'Planned for $_when, in ${_chosen!.name}. The team has been told. The consent comes next.', day: _starts));
      });

  Future<void> _find() async {
    final p = await Navigator.of(context).push(MaterialPageRoute<PatientSummary>(builder: (_) => const PatientSearchScreen(pickMode: true)));
    if (p != null && mounted) setState(() => _patient = p);
  }

  void _length(int minutes) => setState(() => _end = TimeOfDay.fromDateTime(_starts.add(Duration(minutes: minutes))));

  @override
  Widget build(BuildContext context) {
    final rooms = _rooms, missing = _missing, moving = widget.moving, like = widget.like, p = _patient;
    return Scaffold(
      appBar: AppBar(title: Text(moving != null ? 'Move the operation' : 'Plan an operation')),
      body: KeepTyping(
        fields: [_what, _notes],
        child: ScreenList(wide: true, children: [
          if (moving != null || like != null) OperationHeader((moving ?? like)!, now: widget.now()),
          if (moving == null && like != null) const Notice.info('Copied from the operation that was cancelled. The patient has to agree again.'),
          if (_error != null) ...[ErrorBanner(_error!), Align(alignment: Alignment.centerLeft, child: TextButton(onPressed: _load, child: const Text('Try again')))],
          if (rooms == null && _error == null) const LoadingLines(),
          if (rooms != null && rooms.isEmpty)
            Empty(
              icon: Icons.meeting_room_outlined,
              title: 'There is no room to plan an operation in.',
              text: setsUpTheatre(context.read<Session>()) ? 'Add the first one.' : 'Ask whoever sets up the hospital to add the theatre rooms.',
              action: setsUpTheatre(context.read<Session>())
                  ? OutlinedButton(
                      onPressed: () async {
                        await openPage(context, RoomsScreen(repository: widget.repository));
                        if (mounted) await _load();
                      },
                      child: const Text('Theatre rooms'))
                  : null,
            ),
          if (rooms != null && rooms.isNotEmpty)
            Sides(sideFirst: true, main: [
              if (moving == null)
                Panel(children: [
                  if (like == null) ...[
                    const PanelTitle('Who is operated on?'),
                    if (p != null) ...[
                      Text(p.name, style: Theme.of(context).textTheme.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w600)),
                      Text([p.mrn, if (p.dateOfBirth.isNotEmpty) 'born ${p.dateOfBirth}', p.sex].where((w) => w.isNotEmpty).join(' · ')),
                      const SizedBox(height: 8),
                    ],
                    if (widget.patient == null) Align(alignment: Alignment.centerLeft, child: OutlinedButton.icon(icon: const Icon(Icons.search), label: Text(p == null ? 'Find the patient' : 'Somebody else'), onPressed: _find)),
                    const SizedBox(height: 16),
                  ],
                  const PanelTitle('Which operation?'),
                  TextField(controller: _what, maxLength: 255, onChanged: (_) => setState(() {}), decoration: const InputDecoration(labelText: 'Operation', hintText: 'Hernia repair', counterText: '')),
                  const SizedBox(height: 10),
                  Text('Side', style: Theme.of(context).textTheme.labelLarge),
                  const SizedBox(height: 4),
                  Choices(options: sides, value: _side, onChanged: (s) => setState(() => _side = s)),
                  const SizedBox(height: 4),
                  TextField(controller: _notes, minLines: 1, maxLines: 4, maxLength: 2000, decoration: const InputDecoration(labelText: 'Notes for the team', helperText: 'What has to be ready, for example', counterText: '')),
                ]),
              Panel(children: [
                const PanelTitle('Where and when?'),
                const SizedBox(height: 6),
                DropdownButtonFormField<String>(
                  value: _room,
                  isExpanded: true,
                  decoration: const InputDecoration(labelText: 'Room'),
                  items: [for (final r in rooms) DropdownMenuItem(value: r.id, child: Text([r.name, if (_places.length > 1) _places[r.facilityId] ?? ''].where((w) => w.isNotEmpty).join(', '), overflow: TextOverflow.ellipsis))],
                  onChanged: _choose,
                ),
                const SizedBox(height: 12),
                DayField(
                  label: 'Day',
                  value: _day,
                  first: dayOf(widget.now()),
                  last: plusDays(dayOf(widget.now()), 365),
                  onChanged: (d) => setState(() {
                    _day = d ?? _day;
                    _there = const [];
                    _turn++;
                  }),
                ),
                const SizedBox(height: 12),
                Row(children: [
                  Expanded(
                    child: HourField(
                      label: 'From',
                      value: _begin,
                      onChanged: (t) => setState(() {
                        final length = _ends.difference(_starts);
                        _begin = t;
                        _end = TimeOfDay.fromDateTime(_starts.add(length));
                      }),
                    ),
                  ),
                  const SizedBox(width: 12),
                  Expanded(child: HourField(label: 'Until', value: _end, onChanged: (t) => setState(() => _end = t))),
                ]),
                if (_overnight) const Padding(padding: EdgeInsets.only(top: 6), child: Text('Ends the next day.', style: TextStyle(color: SaloraColors.muted))),
                const SizedBox(height: 8),
                Choices(options: const [(30, '30 min'), (45, '45 min'), (60, '1 hour'), (90, '1½ hours'), (120, '2 hours'), (180, '3 hours'), (240, '4 hours')], value: _ends.difference(_starts).inMinutes, onChanged: _length),
              ]),
              if (_room != null) _alsoThere(),
              Panel(children: [
                const PanelTitle('Who operates?'),
                const SizedBox(height: 6),
                if (_room == null) const Text('Choose the room first.'),
                if (_room != null && _people == null) const LoadingLines(bare: true),
                if (_people != null) ...[
                  DropdownButtonFormField<String>(
                    value: _surgeon,
                    isExpanded: true,
                    menuMaxHeight: 400,
                    decoration: const InputDecoration(labelText: 'Surgeon'),
                    items: [for (final d in _people!) if (d.doctor) DropdownMenuItem(value: d.id, child: Text(d.isYou ? '${d.name} (you)' : d.name, overflow: TextOverflow.ellipsis))],
                    onChanged: (v) => setState(() {
                      _surgeon = v;
                      if (_anaesthetist == v) _anaesthetist = null;
                    }),
                  ),
                  const SizedBox(height: 12),
                  DropdownButtonFormField<String?>(
                    key: ValueKey('anaesthetist $_surgeon'),
                    value: _anaesthetist,
                    isExpanded: true,
                    menuMaxHeight: 400,
                    decoration: const InputDecoration(labelText: 'Anaesthetist'),
                    items: [
                      const DropdownMenuItem(child: Text('Nobody yet')),
                      for (final d in _people!) if (d.id != _surgeon) DropdownMenuItem(value: d.id, child: Text([d.isYou ? '${d.name} (you)' : d.name, if (d.doctor) 'doctor'].join(', '), overflow: TextOverflow.ellipsis)),
                    ],
                    onChanged: (v) => setState(() => _anaesthetist = v),
                  ),
                ],
              ]),
              problemBanner(),
              Align(alignment: Alignment.centerLeft, child: FilledButton.icon(icon: busy ? buttonSpinner : const Icon(Icons.check), label: Text(missing ?? (moving != null ? 'Move it' : 'Plan the operation')), onPressed: busy || missing != null ? null : _save)),
              const SizedBox(height: 12),
            ], side: [
              if (p != null) AllergyBox(p.id, key: ValueKey(p.id)),
            ]),
        ]),
      ),
    );
  }

  /// What is in the room already on that day, so that a free time is found before the server has to refuse one.
  Widget _alsoThere() {
    final now = widget.now(), way = _inTheWay;
    return Panel(children: [
      PanelTitle('${_chosen!.name}, ${sameDay(_day, now) ? 'today' : shortDay(_day, now)}'),
      WardPart<List<OperationRow>>(
        key: ValueKey('$_room$_day'),
        turn: _turn,
        loading: const LoadingLines(bare: true),
        load: () async {
          final there = await _repo.inRoom(_room!, _day);
          if (mounted) setState(() => _there = there);
          return there;
        },
        builder: (context, all, _) => [
          if (all.isEmpty) const Text('Nothing is planned there yet.'),
          for (final o in all)
            IconLine(
              o.id == way?.id ? Icons.error_outline : Icons.schedule,
              '${hour(o.starts)} to ${hour(o.ends)}: ${o.procedure}${o.id == widget.moving?.id ? ' (this one)' : o.id == way?.id ? ' (at the same time)' : ''}',
              tone: o.id == way?.id ? SaloraColors.red : SaloraColors.muted,
            ),
        ],
      ),
    ]);
  }
}

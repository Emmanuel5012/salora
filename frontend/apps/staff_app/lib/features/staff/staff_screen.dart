import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../appointments/appointment_list_screen.dart' show TimeTag;
import '../nursing/ward_part.dart' show WardPart, openPage;
import '../wards/ward_repository.dart' show facilityNames;
import 'person_screen.dart';
import 'roster.dart';
import 'staff_forms.dart';
import 'staff_parts.dart';
import 'staff_repository.dart';

const staffParts = [('today', 'Today'), ('roster', 'Roster'), ('leave', 'Leave'), ('people', 'People'), ('training', 'Training')];

/// The staff office: who is here today, the roster, leave to decide, the people and their training.
class StaffScreen extends StatefulWidget {
  const StaffScreen({super.key, this.part = 'today', this.repository, this.now = DateTime.now});

  final String part;
  final StaffRepository? repository;
  final DateTime Function() now;

  @override
  State<StaffScreen> createState() => _StaffScreenState();
}

class _StaffScreenState extends State<StaffScreen> {
  late String _part = widget.part;
  late DateTime _week = mondayOf(widget.now());
  Map<String, String>? _facilities;
  String? _facility, _error, _said;
  int _turn = 0;

  late final StaffRepository _repo = widget.repository ?? StaffRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    try {
      final names = await facilityNames(_repo.api);
      if (!mounted) return;
      setState(() {
        _error = null;
        _facilities = names;
        if (!names.containsKey(_facility)) _facility = names.keys.firstOrNull;
      });
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _refresh() async {
    setState(() {
      _turn++;
      _said = null;
    });
    if (_facilities == null) await _load();
  }

  /// Opens a page or a form and shows what it says was done. Something may have changed there even when it says nothing.
  Future<void> _go(Future<String?> Function() open) async {
    if (_error != null) setState(() => _error = null);
    final said = await open();
    if (!mounted) return;
    setState(() {
      _said = said;
      _turn++;
    });
  }

  Future<String?> _dialog(Widget form) => showDialog<String>(context: context, builder: (_) => form);
  void _show(String part) => setState(() {
        _part = part;
        _said = null;
      });
  void _person(String id) => _go(() => openPage(context, PersonScreen(personId: id, repository: widget.repository, now: widget.now)));

  Future<void> _plan({String? personId, DateTime? day}) => _go(() async {
        final List<Person> people;
        try {
          people = await _repo.people();
        } catch (e) {
          if (mounted) setState(() => _error = friendlyError(e));
          return null;
        }
        if (!mounted) return null;
        return _dialog(PlanDialog(repository: _repo, facilityId: _facility!, people: people, week: _week, now: widget.now(), personId: personId, day: day));
      });

  Future<String?> _cancel(Shift s) async {
    final when = shortDay(s.starts, widget.now());
    if (!await ask(context, title: 'Cancel this shift?', text: '${s.name}, $when, ${s.hours}. They will be told.', yes: 'Cancel the shift')) return null;
    try {
      await _repo.cancelShift(s.id);
      return 'The shift of ${s.name} on $when is cancelled.';
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
      return null;
    }
  }

  @override
  Widget build(BuildContext context) {
    final f = _facility, names = _facilities;
    final (IconData, String, VoidCallback)? main = f == null
        ? null
        : switch (_part) {
            'roster' => (Icons.add, 'Plan shifts', _plan),
            'training' => (Icons.add, 'New course', () => _go(() => _dialog(CourseDialog(repository: _repo)))),
            _ => null,
          };
    return WorkScreen(
      title: 'Staff',
      icon: main?.$1,
      label: main?.$2,
      onPressed: main?.$3,
      actions: [IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: _refresh), const SizedBox(width: 12)],
      body: ScreenList(wide: true, underButton: main != null, onRefresh: _refresh, children: [
        if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
        if (names == null && _error == null) const Placeholders(),
        if (names != null && names.isEmpty) const Empty(icon: Icons.badge_outlined, title: 'You are not assigned to a facility.', text: 'An administrator assigns you, and then its staff are shown here.'),
        if (f != null && names != null) ...[
          Padding(
            padding: const EdgeInsets.only(bottom: 14),
            child: DefaultTabController(
              // Built again when a link inside the page leads to another part, so that the line under the tabs follows.
              key: ValueKey(_part),
              length: staffParts.length,
              initialIndex: staffParts.indexWhere((p) => p.$1 == _part).clamp(0, staffParts.length - 1),
              child: TabBar(isScrollable: true, tabAlignment: TabAlignment.start, tabs: [for (final p in staffParts) Tab(text: p.$2)], onTap: (i) => _show(staffParts[i].$1)),
            ),
          ),
          if (_said != null) Notice(_said!),
          if (names.length > 1 && (_part == 'today' || _part == 'roster'))
            Padding(
              padding: const EdgeInsets.only(bottom: 14),
              child: Align(
                alignment: Alignment.centerLeft,
                child: ConstrainedBox(
                  constraints: const BoxConstraints(maxWidth: 520),
                  child: DropdownButtonFormField<String>(
                    value: f,
                    isExpanded: true,
                    decoration: const InputDecoration(labelText: 'Facility', prefixIcon: Icon(Icons.apartment_outlined)),
                    items: [for (final n in names.entries) DropdownMenuItem(value: n.key, child: Text(n.value, overflow: TextOverflow.ellipsis))],
                    onChanged: (v) => setState(() {
                      _facility = v;
                      _said = null;
                    }),
                  ),
                ),
              ),
            ),
          switch (_part) {
            'roster' => Roster(
                key: ValueKey('r$f${isoDay(_week)}'),
                repository: _repo,
                facilityId: f,
                week: _week,
                turn: _turn,
                now: widget.now,
                onWeek: (w) => setState(() {
                  _week = w;
                  _said = null;
                }),
                onPlan: (person, day) => _plan(personId: person, day: day),
                onPerson: _person,
                onCancel: (s) => _go(() => _cancel(s)),
              ),
            'leave' => _LeavePart(key: const ValueKey('l'), repository: _repo, turn: _turn, now: widget.now, onOpen: (l) => _go(() => _dialog(LeaveDialog(repository: _repo, leave: l, now: widget.now()))), go: _go),
            'people' => _People(key: const ValueKey('p'), repository: _repo, turn: _turn, now: widget.now, onOpen: _person),
            'training' => _Training(key: const ValueKey('t'), repository: _repo, turn: _turn, now: widget.now, go: _go),
            _ => _Today(key: ValueKey('d$f'), repository: _repo, facilityId: f, turn: _turn, now: widget.now, onPerson: _person, onPart: _show),
          },
        ],
      ]),
    );
  }
}

/// The shifts of today and whether each person has come.
Widget todayRows(List<Shift> shifts, DateTime now, {required void Function(String id) onOpen}) => Rows(leadingHead: 'From', titleHead: 'Who', stateHead: 'State', children: [
      for (final s in shifts)
        RowCard(
          edge: s.cameAt != null ? null : s.onLeave ? SaloraColors.red : !s.starts.isAfter(now) && s.ends.isAfter(now) ? SaloraColors.amber : null,
          leading: TimeTag(hour(s.starts)),
          title: s.name,
          text: [if (s.jobTitle.isNotEmpty) s.jobTitle, '${shiftKindText(s.kind)} until ${hour(s.ends)}'].join(' · '),
          pills: [presencePill(s, now)],
          onTap: () => onOpen(s.membershipId),
        ),
    ]);

/// Who is planned today and whether they have come, who is here besides, who is away, and what needs a look.
class _Today extends StatelessWidget {
  const _Today({super.key, required this.repository, required this.facilityId, required this.turn, required this.now, required this.onPerson, required this.onPart});

  final StaffRepository repository;
  final String facilityId;
  final int turn;
  final DateTime Function() now;
  final void Function(String id) onPerson;
  final void Function(String part) onPart;

  @override
  Widget build(BuildContext context) => WardPart<StaffDay>(
        turn: turn,
        load: () => repository.today(facilityId),
        builder: (context, day, _) {
          final at = now(), late = day.missing(at);
          return [
            if (late.isNotEmpty) Notice(late.length == 1 ? '${late.first.name} is not here yet. The shift began at ${hour(late.first.starts)}.' : '${late.length} people are not here yet although their shift has begun.', icon: Icons.priority_high, tone: SaloraColors.amber),
            Sides(main: [
              const Heading('Planned today'),
              if (day.planned.isEmpty) Empty(icon: Icons.event_busy_outlined, title: 'No shifts are planned for today.', action: OutlinedButton(onPressed: () => onPart('roster'), child: const Text('Open the roster'))),
              todayRows(day.planned, at, onOpen: onPerson),
              if (day.alsoHere.isNotEmpty) ...[
                const Heading('Here without a shift'),
                Rows(leadingHead: 'Since', titleHead: 'Who', children: [for (final h in day.alsoHere) RowCard(leading: TimeTag(hour(h.since)), title: h.name, onTap: () => onPerson(h.membershipId))]),
              ],
            ], side: [
              _Look(repository: repository, turn: turn, now: at, onPerson: onPerson, onPart: onPart),
              Panel(children: [
                const PanelTitle('On leave today'),
                if (day.away.isEmpty) const Text('Nobody.'),
                for (final a in day.away) LinkLine(Icons.beach_access_outlined, a.until == null ? a.name : '${a.name}, ${sameDay(a.until!, at) ? 'until today' : 'until ${shortDay(a.until!, at)}'}', tone: SaloraColors.muted, onTap: () => onPerson(a.membershipId)),
              ]),
            ]),
          ];
        },
      );
}

typedef _Open = ({int leave, List<Person> licences, int training});

/// What somebody has to decide or renew.
class _Look extends StatelessWidget {
  const _Look({required this.repository, required this.turn, required this.now, required this.onPerson, required this.onPart});

  final StaffRepository repository;
  final int turn;
  final DateTime now;
  final void Function(String id) onPerson;
  final void Function(String part) onPart;

  Future<_Open> _load() async {
    final leave = await repository.leave(status: 'requested'), people = await repository.people(), gaps = await repository.gaps();
    return (leave: leave.where((l) => !l.mine).length, licences: [for (final p in people) if (p.licenceOver || p.licenceSoon) p]..sort((a, b) => a.licenceEnds!.compareTo(b.licenceEnds!)), training: gaps.length);
  }

  @override
  Widget build(BuildContext context) => Panel(children: [
        const PanelTitle('Needs a look'),
        WardPart<_Open>(
          turn: turn,
          load: _load,
          builder: (context, o, _) => [
            if (o.leave == 0 && o.licences.isEmpty && o.training == 0) const IconLine(Icons.check, 'Nothing: no leave to decide, and every licence and certificate is in order.', tone: SaloraColors.green),
            if (o.leave > 0) LinkLine(Icons.beach_access_outlined, o.leave == 1 ? '1 request for leave to decide' : '${o.leave} requests for leave to decide', tone: SaloraColors.amber, onTap: () => onPart('leave')),
            for (final p in o.licences.take(6))
              LinkLine(p.licenceOver ? Icons.error_outline : Icons.event_outlined, '${p.name}: licence ${p.licenceOver ? 'ended' : 'ends'} ${shortDay(p.licenceEnds!, now)}', tone: p.licenceOver ? SaloraColors.red : SaloraColors.amber, onTap: () => onPerson(p.id)),
            if (o.licences.length > 6) LinkLine(Icons.more_horiz, 'and ${o.licences.length - 6} more licences', tone: SaloraColors.muted, onTap: () => onPart('people')),
            if (o.training > 0) LinkLine(Icons.school_outlined, o.training == 1 ? '1 certificate is missing, has ended or ends soon' : '${o.training} certificates are missing, have ended or end soon', tone: SaloraColors.amber, onTap: () => onPart('training')),
          ],
        ),
      ]);
}

/// A line of the list of leave.
RowCard leaveCard(Leave l, DateTime now, {bool named = true, VoidCallback? onTap, List<Widget> actions = const []}) => RowCard(
      edge: l.status == 'requested' ? SaloraColors.amber : l.clashes > 0 ? SaloraColors.red : null,
      quiet: l.status == 'cancelled',
      title: named ? l.name : period(l.from, l.to, now),
      text: [leaveSize(l), if (named) period(l.from, l.to, now)].join('\n'),
      pills: leavePills(l),
      onTap: onTap,
      actions: actions,
    );

class _LeavePart extends StatefulWidget {
  const _LeavePart({super.key, required this.repository, required this.turn, required this.now, required this.onOpen, required this.go});

  final StaffRepository repository;
  final int turn;
  final DateTime Function() now;
  final void Function(Leave) onOpen;
  final Future<void> Function(Future<String?> Function()) go;

  @override
  State<_LeavePart> createState() => _LeavePartState();
}

class _LeavePartState extends State<_LeavePart> {
  String _step = 'requested';

  Future<List<Leave>> _load() async => switch (_step) {
        // Whoever asked first is answered first.
        'requested' => (await widget.repository.leave(status: 'requested')).reversed.toList(),
        'approved' => (await widget.repository.leave(status: 'approved', from: widget.now()))..sort((a, b) => a.from.compareTo(b.from)),
        _ => await widget.repository.leave(),
      };

  @override
  Widget build(BuildContext context) => Sides(main: [
        Choices(options: const [('requested', 'To decide'), ('approved', 'Now and coming'), ('all', 'All')], value: _step, onChanged: (v) => setState(() => _step = v)),
        WardPart<List<Leave>>(
          key: ValueKey(_step),
          turn: widget.turn,
          load: _load,
          builder: (context, list, _) => [
            if (list.isEmpty)
              Empty(icon: Icons.beach_access_outlined, title: switch (_step) { 'requested' => 'No request waits for a decision.', 'approved' => 'Nobody is on leave, and no leave is coming.', _ => 'Nobody has asked for leave yet.' }),
            Rows(titleHead: 'Who and when', stateHead: 'State', children: [for (final l in list) leaveCard(l, widget.now(), onTap: () => widget.onOpen(l))]),
          ],
        ),
      ], side: [
        _Holidays(repository: widget.repository, turn: widget.turn, now: widget.now, go: widget.go),
      ]);
}

/// The public holidays that are still to come. They do not count as days of leave.
class _Holidays extends StatelessWidget {
  const _Holidays({required this.repository, required this.turn, required this.now, required this.go});

  final StaffRepository repository;
  final int turn;
  final DateTime Function() now;
  final Future<void> Function(Future<String?> Function()) go;

  Future<List<Holiday>> _load() async {
    final today = dayOf(now());
    return [for (final y in [today.year, today.year + 1]) for (final h in await repository.holidays(y)) if (!h.day.isBefore(today)) h];
  }

  Future<String?> _remove(BuildContext context, Holiday h) async {
    if (!await ask(context, title: 'Remove ${h.name}?', text: 'It then counts as a day of leave again, also in requests that were decided already.', yes: 'Remove')) return null;
    await repository.removeHoliday(h.id);
    return '${h.name} was removed.';
  }

  @override
  Widget build(BuildContext context) => Panel(children: [
        const PanelTitle('Public holidays'),
        const Text('They do not count as days of leave.'),
        const SizedBox(height: 6),
        WardPart<List<Holiday>>(
          turn: turn,
          load: _load,
          builder: (context, list, _) => [
            if (list.isEmpty) const Text('None written down for this year and the next.', style: TextStyle(color: SaloraColors.muted)),
            for (final h in list)
              Row(children: [
                Expanded(child: Text('${shortDay(h.day, now())}: ${h.name}', style: const TextStyle(color: SaloraColors.ink))),
                IconButton(
                  tooltip: 'Remove ${h.name}, ${shortDay(h.day, now())}',
                  icon: const Icon(Icons.close, size: 20, color: SaloraColors.muted),
                  onPressed: () => go(() async {
                    try {
                      return await _remove(context, h);
                    } catch (e) {
                      return friendlyError(e);
                    }
                  }),
                ),
              ]),
          ],
        ),
        const SizedBox(height: 6),
        OutlinedButton.icon(icon: const Icon(Icons.add), label: const Text('Add a holiday'), onPressed: () => go(() => showDialog<String>(context: context, builder: (_) => HolidayDialog(repository: repository, now: now())))),
      ]);
}

/// Everybody who works here.
class _People extends StatefulWidget {
  const _People({super.key, required this.repository, required this.turn, required this.now, required this.onOpen});

  final StaffRepository repository;
  final int turn;
  final DateTime Function() now;
  final void Function(String id) onOpen;

  @override
  State<_People> createState() => _PeopleState();
}

class _PeopleState extends State<_People> {
  final _find = TextEditingController();
  String _show = 'all';

  @override
  void dispose() {
    _find.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => WardPart<List<Person>>(
        turn: widget.turn,
        load: widget.repository.people,
        builder: (context, all, _) {
          final now = widget.now(), words = _find.text.toLowerCase().trim();
          final list = [
            for (final p in all)
              if ('${p.name} ${p.work} ${p.roles.join(' ')}'.toLowerCase().contains(words) && switch (_show) { 'licence' => p.licenceOver || p.licenceSoon, 'new' => !p.hasRecord, 'here' => p.hereSince != null, _ => true }) p,
          ];
          final open = all.where((p) => !p.hasRecord).length, licences = all.where((p) => p.licenceOver || p.licenceSoon).length;
          return [
            Align(
              alignment: Alignment.centerLeft,
              child: ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 520),
                child: TextField(controller: _find, onChanged: (_) => setState(() {}), decoration: const InputDecoration(labelText: 'Find somebody', hintText: 'Name, job or role', prefixIcon: Icon(Icons.search))),
              ),
            ),
            const SizedBox(height: 12),
            Choices(
              options: [('all', 'Everybody (${all.length})'), ('here', 'Here now (${all.where((p) => p.hereSince != null).length})'), if (licences > 0) ('licence', 'Licence ended or ending ($licences)'), if (open > 0) ('new', 'No record yet ($open)')],
              value: _show,
              onChanged: (v) => setState(() => _show = v),
            ),
            if (list.isEmpty) const Empty(icon: Icons.person_search_outlined, title: 'Nobody matches.'),
            Rows(titleHead: 'Who', stateHead: 'State', children: [
              for (final p in list)
                RowCard(
                  leading: Initials(p.name, person: true),
                  title: p.name,
                  text: [if (p.work.isNotEmpty) p.work, if (p.next != null) 'next shift: ${dayInText(p.next!.starts, now)} ${hour(p.next!.starts)}'].join(' · '),
                  pills: [
                    if (p.hereSince != null) Pill('Here since ${hour(p.hereSince!)}', SaloraColors.green, icon: Icons.check),
                    if (p.awayUntil != null) Pill('On leave until ${shortDay(p.awayUntil!, now)}', SaloraColors.info, icon: Icons.beach_access_outlined),
                    if (licencePill(p, now) case final pill?) pill,
                    if (!p.hasRecord) const Pill('No record yet', SaloraColors.muted, icon: Icons.edit_note),
                  ],
                  onTap: () => widget.onOpen(p.id),
                ),
            ]),
          ];
        },
      );
}

/// Which certificates are missing, and the courses.
class _Training extends StatelessWidget {
  const _Training({super.key, required this.repository, required this.turn, required this.now, required this.go});

  final StaffRepository repository;
  final int turn;
  final DateTime Function() now;
  final Future<void> Function(Future<String?> Function()) go;

  Future<(List<TrainingGap>, List<Course>)> _load() async {
    final gaps = await repository.gaps(), courses = await repository.courses();
    int rank(TrainingGap g) => switch (g.status) { 'expired' => 0, 'missing' => 1, _ => 2 };
    return (gaps..sort((a, b) => rank(a) != rank(b) ? rank(a) - rank(b) : a.name.compareTo(b.name)), courses);
  }

  @override
  Widget build(BuildContext context) => WardPart<(List<TrainingGap>, List<Course>)>(
        turn: turn,
        load: _load,
        builder: (context, v, _) {
          final (gaps, courses) = v;
          return [
            Sides(main: [
              const Heading('Missing or ended'),
              if (gaps.isEmpty) Empty(icon: Icons.verified_outlined, title: courses.any((c) => c.needed && c.active) ? 'Everybody has what they need.' : 'No course is needed by everybody yet.', text: courses.isEmpty ? 'Add the first course, and whoever has not done it is shown here.' : null),
              Rows(titleHead: 'Who', stateHead: 'State', children: [
                for (final g in gaps)
                  RowCard(
                    edge: g.status == 'expiring' ? SaloraColors.amber : SaloraColors.red,
                    title: g.name,
                    text: g.course,
                    pills: [
                      switch (g.status) {
                        'expired' => Pill('Ended ${shortDay(g.ends!, now())}', SaloraColors.red, icon: Icons.error_outline),
                        'missing' => const Pill('Never done', SaloraColors.red, icon: Icons.error_outline),
                        _ => Pill('Ends ${shortDay(g.ends!, now())}', SaloraColors.amber, icon: Icons.event_outlined),
                      },
                    ],
                    actions: [
                      OutlinedButton(
                        onPressed: () => go(() => showDialog<String>(context: context, builder: (_) => TrainingDialog(repository: repository, personId: g.membershipId, name: g.name, courses: courses, courseId: g.courseId, now: now()))),
                        child: Text('Write down', semanticsLabel: 'Write down that ${g.name} did ${g.course}'),
                      ),
                    ],
                  ),
              ]),
            ], side: [
              Panel(children: [
                const PanelTitle('Courses'),
                if (courses.isEmpty) const Text('None yet.'),
                for (final c in courses)
                  LinkLine(
                    c.active ? Icons.school_outlined : Icons.block,
                    [c.name, if (!c.active) 'no longer offered', if (c.active) c.needed ? 'everybody' : 'who wants to', c.months == 0 ? 'does not end' : 'holds ${c.months} months'].join(' · '),
                    tone: c.active ? SaloraColors.brand : SaloraColors.muted,
                    onTap: () => go(() => showDialog<String>(context: context, builder: (_) => CourseDialog(repository: repository, course: c))),
                  ),
              ]),
            ]),
          ];
        },
      );
}

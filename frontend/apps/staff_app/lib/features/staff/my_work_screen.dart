import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../nursing/ward_part.dart' show WardPart, openPage;
import '../wards/ward_repository.dart' show facilityNames;
import 'appraisal_screen.dart';
import 'person_screen.dart' show certificateRows;
import 'staff_forms.dart';
import 'staff_parts.dart';
import 'staff_repository.dart';

/// What everybody who works here has for themselves: clocking in, their shifts, their leave, their training and what was written about their work.
class MyWorkScreen extends StatefulWidget {
  const MyWorkScreen({super.key, this.repository, this.now = DateTime.now});

  final StaffRepository? repository;
  final DateTime Function() now;

  @override
  State<MyWorkScreen> createState() => _MyWorkScreenState();
}

class _MyWorkScreenState extends State<MyWorkScreen> with Busy {
  late final StaffRepository _repo = widget.repository ?? StaffRepository(context.read<Session>().api);
  String? _said;
  int _turn = 0;

  Future<void> _go(Future<String?> Function() open) async {
    String? said;
    await run(() async => said = await open());
    if (!mounted) return;
    setState(() {
      _said = said;
      _turn++;
    });
  }

  Future<String?> _ask() async {
    final now = widget.now(), years = [now.year, now.year + 1];
    final allowances = {for (final y in years) y: await _repo.myAllowances(y)};
    final holidays = [for (final y in years) ...await _repo.holidays(y)];
    return mounted ? showDialog<String>(context: context, builder: (_) => AskLeaveDialog(repository: _repo, allowances: allowances, holidays: holidays, now: now)) : null;
  }

  Future<String?> _takeBack(Leave l) async {
    final now = widget.now();
    if (!await ask(context, title: 'Take it back?', text: '${leaveText(l.kind)}, ${period(l.from, l.to, now)}.${l.status == 'approved' ? ' It is approved already: you can then be planned for shifts again.' : ''}', yes: 'Take it back')) return null;
    await _repo.takeBack(l.id);
    return 'You took back your ${leaveText(l.kind).toLowerCase()}.';
  }

  @override
  Widget build(BuildContext context) {
    final now = widget.now(), year = now.year;
    return WorkScreen(
      title: 'My work',
      icon: Icons.beach_access_outlined,
      label: 'Ask for leave',
      onPressed: busy ? null : () => _go(_ask),
      actions: [
        IconButton(
          tooltip: 'Refresh',
          icon: const Icon(Icons.refresh),
          onPressed: () => setState(() {
            _turn++;
            _said = null;
          }),
        ),
        const SizedBox(width: 12),
      ],
      body: ScreenList(wide: true, underButton: true, onRefresh: () async => setState(() => _turn++), children: [
        if (_said != null) Notice(_said!),
        problemBanner(),
        Sides(main: [
          _Clock(repository: _repo, turn: _turn, now: widget.now),
          const Heading('My next shifts'),
          WardPart<List<Shift>>(turn: _turn, loading: const LoadingLines(), load: _repo.myShifts, builder: (context, list, _) => [
                if (list.isEmpty) const Empty(icon: Icons.event_busy_outlined, title: 'No shifts are planned for you.'),
                shiftRows(list.take(10).toList(), now, places: {for (final s in list) s.facility}.length > 1),
                if (list.length > 10) Padding(padding: const EdgeInsets.only(bottom: 12), child: Text('and ${list.length - 10} more later')),
              ]),
          const Heading('My leave'),
          WardPart<List<Leave>>(turn: _turn, loading: const LoadingLines(), load: _repo.myLeave, builder: (context, list, _) => [
                if (list.isEmpty) const Empty(icon: Icons.beach_access_outlined, title: 'You have not asked for leave yet.'),
                Rows(titleHead: 'When', stateHead: 'State', children: [
                  for (final l in list.take(10))
                    RowCard(
                      title: period(l.from, l.to, now),
                      text: [leaveSize(l), if (l.note.isNotEmpty) '“${l.note}”${l.decidedBy.isEmpty ? '' : ' (${l.decidedBy})'}'].join('\n'),
                      quiet: l.status == 'cancelled',
                      pills: [leavePills(l).first],
                      actions: [
                        if (l.status == 'requested' || (l.status == 'approved' && l.from.isAfter(now)))
                          OutlinedButton(onPressed: busy ? null : () => _go(() => _takeBack(l)), child: Text('Take back', semanticsLabel: 'Take back ${leaveText(l.kind)}, ${period(l.from, l.to, now)}')),
                      ],
                    ),
                ]),
              ]),
        ], side: [
          Panel(children: [
            PanelTitle('Leave in $year'),
            WardPart<List<Allowance>>(turn: _turn, loading: const LoadingLines(bare: true), load: () => _repo.myAllowances(year), builder: (context, list, _) => [Allowances(list, year: year, nothing: 'No limit is written down for you.')]),
          ]),
          const Heading('My appraisals'),
          WardPart<List<Appraisal>>(turn: _turn, loading: const LoadingLines(), load: _repo.myAppraisals, builder: (context, list, _) => [
                if (list.isEmpty)
                  const Text('Nothing to read yet.')
                else
                  Rows(titleHead: 'Period', stateHead: 'State', children: [
                    for (final a in list)
                      RowCard(
                        title: period(a.from, a.to, now),
                        text: a.by.isEmpty ? null : 'by ${a.by}',
                        pills: [appraisalPill(a, mine: true)],
                        onTap: () => _go(() => openPage(context, AppraisalScreen(appraisal: a, name: context.read<Session>().userName ?? 'You', mine: true, repository: widget.repository, now: widget.now))),
                      ),
                  ]),
              ]),
          const Heading('My training'),
          WardPart<List<Certificate>>(turn: _turn, loading: const LoadingLines(), load: _repo.myTraining, builder: (context, list, _) => [
                if (list.isEmpty) const Empty(icon: Icons.school_outlined, title: 'No training is written down for you.'),
                certificateRows(list, now),
              ]),
        ]),
      ]),
    );
  }
}

/// Clocking in and out, and when that was in the last days.
class _Clock extends StatefulWidget {
  const _Clock({required this.repository, required this.turn, required this.now});

  final StaffRepository repository;
  final int turn;
  final DateTime Function() now;

  @override
  State<_Clock> createState() => _ClockState();
}

class _ClockState extends State<_Clock> with Busy {
  String? _place;
  bool _all = false;

  Future<(MyClock, Map<String, String>)> _load() async => (await widget.repository.myClock(), await facilityNames(widget.repository.api));

  @override
  Widget build(BuildContext context) => WardPart<(MyClock, Map<String, String>)>(
        loading: const LoadingLines(),
        turn: widget.turn,
        load: _load,
        builder: (context, v, reload) {
          final (c, places) = v;
          final now = widget.now(), here = c.since != null;
          final place = here ? c.facilityId : places.containsKey(_place) ? _place : places.keys.firstOrNull;
          Future<void> press() => run(() async {
                await widget.repository.clock(place!, come: !here);
                await reload();
              });
          final events = _all ? c.events : c.events.take(4).toList();
          return [
            Panel(children: [
              PanelTitle(here ? 'You are at work' : 'You are not clocked in'),
              problemBanner(),
              if (here) Text('Since ${sameDay(c.since!, now) ? '' : 'yesterday '}${hour(c.since!)}${places.length > 1 && places[c.facilityId] != null ? ', ${places[c.facilityId]}' : ''}', style: Theme.of(context).textTheme.titleLarge?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
              if (!here && places.length > 1) ...[
                const SizedBox(height: 6),
                DropdownButtonFormField<String>(value: place, isExpanded: true, decoration: const InputDecoration(labelText: 'Where'), items: [for (final p in places.entries) DropdownMenuItem(value: p.key, child: Text(p.value, overflow: TextOverflow.ellipsis))], onChanged: (p) => setState(() => _place = p)),
              ],
              const SizedBox(height: 12),
              if (place == null) const Text('You are not assigned to a facility yet. An administrator does that.'),
              if (place != null)
                here
                    ? OutlinedButton.icon(icon: busy ? buttonSpinner : const Icon(Icons.logout), label: const Text('Clock out'), onPressed: busy ? null : press)
                    : FilledButton.icon(icon: busy ? buttonSpinner : const Icon(Icons.login), label: const Text('Clock in'), onPressed: busy ? null : press),
              if (events.isNotEmpty) ...[
                const Divider(height: 28),
                for (final e in events) Amount('${dayWord(e.at, now)}${places.length > 1 && e.facility.isNotEmpty ? ', ${e.facility}' : ''}', '${e.came ? 'In' : 'Out'} ${hour(e.at)}'),
                if (c.events.length > 4) TextButton(onPressed: () => setState(() => _all = !_all), child: Text(_all ? 'Show less' : 'Show the last two weeks')),
              ],
            ]),
          ];
        },
      );
}

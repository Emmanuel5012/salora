import 'package:flutter/material.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../appointments/appointment_list_screen.dart' show TimeTag;
import '../nursing/ward_part.dart' show WardPart;
import 'staff_parts.dart';
import 'staff_repository.dart';

typedef _Week = ({bool more, List<Shift> shifts, List<Leave> leave, List<Person> people, List<Holiday> holidays});

/// A week of shifts: people down, days across. On a phone, one day at a time.
class Roster extends StatefulWidget {
  const Roster({super.key, required this.repository, required this.facilityId, required this.week, required this.turn, required this.now, required this.onWeek, required this.onPlan, required this.onPerson, required this.onCancel});

  final StaffRepository repository;
  final String facilityId;

  /// A Monday.
  final DateTime week;
  final int turn;
  final DateTime Function() now;
  final ValueChanged<DateTime> onWeek;
  final void Function(String? personId, DateTime? day) onPlan;
  final void Function(String id) onPerson;
  final void Function(Shift) onCancel;

  @override
  State<Roster> createState() => _RosterState();
}

class _RosterState extends State<Roster> {
  static const _most = 40;

  final _find = TextEditingController();
  late DateTime _day = sameDay(widget.week, mondayOf(widget.now())) ? dayOf(widget.now()) : widget.week;
  bool _all = false;

  List<DateTime> get _days => [for (var i = 0; i < 7; i++) plusDays(widget.week, i)];

  @override
  void dispose() {
    _find.dispose();
    super.dispose();
  }

  Future<_Week> _load() async {
    final end = plusDays(widget.week, 7);
    final (shifts, more) = await widget.repository.roster(facilityId: widget.facilityId, from: widget.week, until: end);
    final leave = await widget.repository.leave(status: 'approved', from: widget.week), people = await widget.repository.people();
    final years = {widget.week.year, _days.last.year};
    // A night shift that began on Sunday evening belongs to the week before.
    return (
      more: more,
      shifts: [for (final s in shifts) if (!s.starts.isBefore(widget.week) && s.starts.isBefore(end)) s],
      leave: [for (final l in leave) if (l.from.isBefore(end)) l],
      people: people,
      holidays: [for (final y in years) ...await widget.repository.holidays(y)],
    );
  }

  Future<void> _open(Shift s) async {
    final now = widget.now();
    final what = await showDialog<String>(
      context: context,
      builder: (c) => AlertDialog(
        title: Text(s.name),
        content: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text('${shortDay(s.starts, now)}, ${s.hours}', style: Theme.of(c).textTheme.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
          if (s.jobTitle.isNotEmpty) Text(s.jobTitle),
          const SizedBox(height: 10),
          Wrap(spacing: 6, runSpacing: 6, children: [Pill(shiftKindText(s.kind), shiftTone(s.kind), icon: shiftIcon(s.kind)), if (s.onLeave) const Pill('On leave then', SaloraColors.red, icon: Icons.event_busy_outlined)]),
          if (s.onLeave) const Padding(padding: EdgeInsets.only(top: 10), child: Text('Leave was approved after this shift was planned. Plan it for somebody else, then cancel this one.')),
        ]),
        actions: [
          TextButton(onPressed: () => Navigator.pop(c), child: const Text('Back')),
          TextButton(onPressed: () => Navigator.pop(c, 'person'), child: const Text('Open the record')),
          if (s.ends.isAfter(now)) OutlinedButton(onPressed: () => Navigator.pop(c, 'cancel'), child: const Text('Cancel the shift')),
        ],
      ),
    );
    if (!mounted) return;
    if (what == 'person') widget.onPerson(s.membershipId);
    if (what == 'cancel') widget.onCancel(s);
  }

  @override
  Widget build(BuildContext context) {
    final now = widget.now(), first = _days.first, last = _days.last, thisWeek = sameDay(first, mondayOf(now));
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      Padding(
        padding: const EdgeInsets.only(bottom: 10),
        child: Wrap(spacing: 4, runSpacing: 4, crossAxisAlignment: WrapCrossAlignment.center, children: [
          Row(mainAxisSize: MainAxisSize.min, children: [
            IconButton(tooltip: 'The week before', icon: const Icon(Icons.chevron_left), onPressed: () => widget.onWeek(plusDays(first, -7))),
            Flexible(child: Semantics(header: true, liveRegion: true, child: Text(period(first, last, now), style: Theme.of(context).textTheme.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)))),
            IconButton(tooltip: 'The week after', icon: const Icon(Icons.chevron_right), onPressed: () => widget.onWeek(plusDays(first, 7))),
          ]),
          if (!thisWeek) TextButton(onPressed: () => widget.onWeek(mondayOf(now)), child: const Text('This week')),
        ]),
      ),
      WardPart<_Week>(
        turn: widget.turn,
        load: _load,
        builder: (context, w, _) => [
          if (w.more) const Notice('There are more shifts in this week than can be shown. Some are missing here.', icon: Icons.error_outline, tone: SaloraColors.red),
          LayoutBuilder(builder: (context, box) => !Desk.of(context) || box.maxWidth < 860 || largeText(context) ? _list(w) : _table(w)),
        ],
      ),
    ]);
  }

  String? _holiday(_Week w, DateTime d) => w.holidays.where((h) => sameDay(h.day, d)).map((h) => h.name).firstOrNull;
  List<Shift> _on(_Week w, DateTime d) => [for (final s in w.shifts) if (sameDay(s.starts, d)) s];

  // ---------------------------------------------------------------- on a phone

  Widget _list(_Week w) {
    final now = widget.now(), on = _on(w, _day), away = [for (final l in w.leave) if (l.covers(_day)) l], holiday = _holiday(w, _day);
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      Wrap(spacing: 6, runSpacing: 2, children: [
        for (final d in _days) ChoiceChip(label: Text('${shortDay(d, d)} (${_on(w, d).length})', semanticsLabel: '${shortDay(d, now)}, ${shiftsText(_on(w, d).length)}'), selected: sameDay(d, _day), onSelected: (_) => setState(() => _day = d)),
      ]),
      const SizedBox(height: 10),
      if (holiday != null) Notice.info('$holiday: a public holiday.'),
      if (on.isEmpty) Empty(icon: Icons.event_busy_outlined, title: 'No shifts are planned for this day.', action: _day.isBefore(dayOf(now)) ? null : OutlinedButton(onPressed: () => widget.onPlan(null, _day), child: const Text('Plan one'))),
      Rows(leadingHead: 'From', titleHead: 'Who', stateHead: 'Kind', children: [
        for (final s in on)
          RowCard(
            edge: s.onLeave ? SaloraColors.red : null,
            leading: TimeTag(hour(s.starts)),
            title: s.name,
            text: [if (s.jobTitle.isNotEmpty) s.jobTitle, 'until ${hour(s.ends)}'].join(' · '),
            pills: [Pill(shiftKindText(s.kind), shiftTone(s.kind), icon: shiftIcon(s.kind)), if (s.onLeave) const Pill('On leave then', SaloraColors.red, icon: Icons.event_busy_outlined)],
            onTap: () => _open(s),
          ),
      ]),
      if (away.isNotEmpty) IconLine(Icons.beach_access_outlined, 'On leave: ${[for (final l in away) l.name].join(', ')}', tone: SaloraColors.muted),
    ]);
  }

  // ---------------------------------------------------------------- on a computer

  Widget _table(_Week w) {
    final words = _find.text.toLowerCase().trim();
    final busy = {for (final s in w.shifts) s.membershipId};
    bool match(Person p) => '${p.name} ${p.work}'.toLowerCase().contains(words);
    final rows = [for (final p in w.people) if (busy.contains(p.id) && match(p)) p], free = [for (final p in w.people) if (!busy.contains(p.id) && match(p)) p];
    final shown = _all ? rows : rows.take(_most).toList();
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      if (w.people.length > 12)
        Padding(
          padding: const EdgeInsets.only(bottom: 12),
          child: Align(
            alignment: Alignment.centerLeft,
            child: ConstrainedBox(constraints: const BoxConstraints(maxWidth: 420), child: TextField(controller: _find, onChanged: (_) => setState(() {}), decoration: const InputDecoration(labelText: 'Find somebody', prefixIcon: Icon(Icons.search)))),
          ),
        ),
      Card(
        margin: const EdgeInsets.only(bottom: 12),
        clipBehavior: Clip.antiAlias,
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          _heads(w),
          if (rows.isEmpty) Padding(padding: const EdgeInsets.all(24), child: Text(words.isEmpty ? 'No shifts are planned in this week.' : 'Nobody with a shift in this week matches.', textAlign: TextAlign.center)),
          for (final p in shown) ...[const Divider(height: 1), _row(w, p)],
        ]),
      ),
      if (rows.length > shown.length) Align(alignment: Alignment.centerLeft, child: TextButton(onPressed: () => setState(() => _all = true), child: Text('Show all ${rows.length} people'))),
      if (free.isNotEmpty)
        Panel(children: [
          const PanelTitle('No shift in this week'),
          Wrap(spacing: 6, runSpacing: 6, children: [
            for (final p in free.take(_all ? free.length : _most))
              ActionChip(avatar: Icon(p.awayUntil != null ? Icons.beach_access_outlined : Icons.add, size: 18, color: SaloraColors.muted), label: Text(p.name), tooltip: 'Plan shifts for ${p.name}', onPressed: () => widget.onPlan(p.id, null)),
            if (!_all && free.length > _most) TextButton(onPressed: () => setState(() => _all = true), child: Text('and ${free.length - _most} more')),
          ]),
        ]),
    ]);
  }

  static const _names = 190.0;

  Widget _heads(_Week w) {
    final now = widget.now(), small = Theme.of(context).textTheme.bodySmall?.copyWith(color: SaloraColors.muted);
    return Container(
      color: SaloraColors.page,
      child: IntrinsicHeight(
        child: Row(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          SizedBox(width: _names, child: Padding(padding: const EdgeInsets.fromLTRB(16, 10, 8, 10), child: Align(alignment: Alignment.bottomLeft, child: Text('Who', style: small?.copyWith(fontWeight: FontWeight.w600))))),
          for (final d in _days)
            Expanded(
              child: Container(
                decoration: BoxDecoration(color: sameDay(d, now) ? SaloraColors.brandSoft : null, border: const Border(left: BorderSide(color: SaloraColors.line))),
                padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 10),
                child: MergeSemantics(
                  child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    Text(sameDay(d, now) ? 'Today' : shortDay(d, d), style: Theme.of(context).textTheme.labelLarge?.copyWith(color: sameDay(d, now) ? SaloraColors.brandStrong : SaloraColors.ink, fontWeight: FontWeight.w700)),
                    Text(_on(w, d).isEmpty ? 'nobody' : '${_on(w, d).length} planned', style: small),
                    if (_holiday(w, d) case final h?) Text(h, style: small?.copyWith(color: SaloraColors.brandStrong), maxLines: 2, overflow: TextOverflow.ellipsis),
                  ]),
                ),
              ),
            ),
        ]),
      ),
    );
  }

  Widget _row(_Week w, Person p) {
    final mine = [for (final s in w.shifts) if (s.membershipId == p.id) s], leave = [for (final l in w.leave) if (l.membershipId == p.id) l];
    return IntrinsicHeight(
      child: Row(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        SizedBox(
          width: _names,
          child: Semantics(
            button: true,
            child: InkWell(
              onTap: () => widget.onPerson(p.id),
              child: Padding(
                padding: const EdgeInsets.fromLTRB(16, 10, 8, 10),
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisAlignment: MainAxisAlignment.center, children: [
                  Text(p.name, style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
                  if (p.work.isNotEmpty) Text(p.work, style: Theme.of(context).textTheme.bodySmall?.copyWith(color: SaloraColors.muted), maxLines: 2, overflow: TextOverflow.ellipsis),
                ]),
              ),
            ),
          ),
        ),
        for (final d in _days) Expanded(child: _cell(p, d, [for (final s in mine) if (sameDay(s.starts, d)) s], leave.any((l) => l.covers(d)))),
      ]),
    );
  }

  Widget _cell(Person p, DateTime d, List<Shift> shifts, bool away) {
    final now = widget.now(), over = d.isBefore(dayOf(now));
    return Container(
      constraints: const BoxConstraints(minHeight: 60),
      decoration: BoxDecoration(color: sameDay(d, now) ? SaloraColors.brandSoft.withOpacity(0.45) : null, border: const Border(left: BorderSide(color: SaloraColors.line))),
      padding: const EdgeInsets.all(5),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, mainAxisAlignment: MainAxisAlignment.center, children: [
        for (final s in shifts) _shift(s),
        if (shifts.isEmpty && away) Text('On leave', textAlign: TextAlign.center, semanticsLabel: '${p.name} is on leave on ${shortDay(d, now)}', style: Theme.of(context).textTheme.bodySmall?.copyWith(color: SaloraColors.muted)),
        if (shifts.isEmpty && !away && !over) IconButton(tooltip: 'Plan ${p.name} on ${shortDay(d, now)}', icon: const Icon(Icons.add, size: 18, color: SaloraColors.muted), onPressed: () => widget.onPlan(p.id, d)),
      ]),
    );
  }

  Widget _shift(Shift s) {
    final tone = s.onLeave ? SaloraColors.red : shiftTone(s.kind);
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 2),
      child: Semantics(
        button: true,
        label: '${s.name}, ${shortDay(s.starts, widget.now())}, ${shiftKindText(s.kind)}, ${s.hours}${s.onLeave ? ', on leave then' : ''}',
        excludeSemantics: true,
        onTap: () => _open(s),
        child: Material(
          color: tone.withOpacity(0.08),
          borderRadius: BorderRadius.circular(8),
          child: InkWell(
            borderRadius: BorderRadius.circular(8),
            onTap: () => _open(s),
            child: Container(
              padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 6),
              decoration: BoxDecoration(border: Border(left: BorderSide(color: tone, width: 3))),
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text('${hour(s.starts)}–${hour(s.ends)}', style: Theme.of(context).textTheme.bodySmall?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
                Text(s.onLeave ? 'On leave' : shiftKindText(s.kind), style: Theme.of(context).textTheme.bodySmall?.copyWith(color: s.onLeave ? SaloraColors.red : SaloraColors.muted)),
              ]),
            ),
          ),
        ),
      ),
    );
  }
}

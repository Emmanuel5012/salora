import 'package:flutter/material.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../nursing/ward_part.dart' show Said;
import 'staff_parts.dart';
import 'staff_repository.dart';

/// Small forms of the staff office. Each closes with a sentence that says what was done, or with null when nothing was changed.

const _gap = SizedBox(height: 14);

/// The same hours for one person on one day or on several.
class PlanDialog extends StatefulWidget {
  const PlanDialog({super.key, required this.repository, required this.facilityId, required this.people, required this.week, required this.now, this.personId, this.day});

  final StaffRepository repository;
  final String facilityId;
  final List<Person> people;

  /// Monday of the week that is on the screen. Days are offered from there, for two weeks.
  final DateTime week, now;
  final String? personId;
  final DateTime? day;

  @override
  State<PlanDialog> createState() => _PlanDialogState();
}

class _PlanDialogState extends State<PlanDialog> with Busy {
  late String? _person = widget.personId;
  late final Set<DateTime> _days = {if (widget.day != null) dayOf(widget.day!)};
  String _kind = 'day';
  TimeOfDay _from = const TimeOfDay(hour: 8, minute: 0), _to = const TimeOfDay(hour: 16, minute: 0);

  /// Nobody plans a day that is over.
  late final List<List<DateTime>> _weeks = () {
    final today = dayOf(widget.now), first = widget.week.isBefore(mondayOf(today)) ? mondayOf(today) : widget.week;
    return [for (final w in [first, plusDays(first, 7)]) [for (var i = 0; i < 7; i++) if (!plusDays(w, i).isBefore(today)) plusDays(w, i)]];
  }();

  bool get _overnight => _to.hour * 60 + _to.minute <= _from.hour * 60 + _from.minute;
  DateTime _at(DateTime d, TimeOfDay t) => DateTime(d.year, d.month, d.day, t.hour, t.minute);

  void _choose(String kind) => setState(() {
        _kind = kind;
        final (_, _, from, to) = shiftKinds.firstWhere((k) => k.$1 == kind);
        _from = TimeOfDay(hour: from, minute: 0);
        _to = TimeOfDay(hour: to, minute: 0);
      });

  Future<void> _save() => run(() async {
        final days = _days.toList()..sort();
        final (planned, refused) = await widget.repository.plan(facilityId: widget.facilityId, personId: _person!, kind: _kind, times: [for (final d in days) (_at(d, _from), _at(_overnight ? plusDays(d, 1) : d, _to))]);
        final name = widget.people.firstWhere((p) => p.id == _person).name;
        final not = [for (final (t, why) in refused) '${shortDay(t, widget.now)} (${why == 'on_leave' ? 'on leave' : 'has a shift already'})'].join(', ');
        if (!mounted) return;
        if (planned == 0) {
          problem = 'Nothing was planned for $name: $not.';
        } else {
          Navigator.pop(context, '${shiftsText(planned)} planned for $name.${not.isEmpty ? '' : ' Not possible: $not.'}');
        }
      });

  @override
  Widget build(BuildContext context) => FormDialog(
        title: 'Plan shifts',
        yes: _days.isEmpty ? 'Choose a day' : _person == null ? 'Choose a person' : 'Plan ${shiftsText(_days.length)}',
        busy: busy,
        onYes: _person == null || _days.isEmpty ? null : _save,
        children: [
          problemBanner(),
          DropdownButtonFormField<String>(
            value: _person,
            isExpanded: true,
            menuMaxHeight: 400,
            decoration: const InputDecoration(labelText: 'Who'),
            items: [for (final p in widget.people) DropdownMenuItem(value: p.id, child: Text(p.work.isEmpty ? p.name : '${p.name}, ${p.work}', overflow: TextOverflow.ellipsis))],
            onChanged: (v) => setState(() => _person = v),
          ),
          _gap,
          Choices(options: [for (final k in shiftKinds) (k.$1, k.$2)], value: _kind, onChanged: _choose),
          Row(children: [
            Expanded(child: HourField(label: 'From', value: _from, onChanged: (t) => setState(() => _from = t))),
            const SizedBox(width: 12),
            Expanded(child: HourField(label: 'Until', value: _to, onChanged: (t) => setState(() => _to = t))),
          ]),
          if (_overnight) const Padding(padding: EdgeInsets.only(top: 6), child: Text('Ends the next day.', style: TextStyle(color: SaloraColors.muted))),
          for (final w in _weeks)
            if (w.isNotEmpty) ...[
              Padding(
                padding: const EdgeInsets.only(top: 14, bottom: 4),
                child: Row(children: [
                  Expanded(child: Text(sameDay(mondayOf(w.first), mondayOf(widget.now)) ? 'This week' : 'Week of ${shortDay(mondayOf(w.first), widget.now)}', style: Theme.of(context).textTheme.labelLarge)),
                  if (w.where((d) => d.weekday <= 5).length > 1) TextButton(onPressed: () => setState(() => _days.addAll(w.where((d) => d.weekday <= 5))), child: Text('Monday to Friday', semanticsLabel: 'Monday to Friday, week of ${shortDay(mondayOf(w.first), widget.now)}')),
                ]),
              ),
              Wrap(spacing: 6, runSpacing: 2, children: [
                for (final d in w) FilterChip(label: Text(shortDay(d, widget.now)), selected: _days.contains(d), onSelected: (on) => setState(() => on ? _days.add(d) : _days.remove(d))),
              ]),
            ],
        ],
      );
}

/// A request for leave with everything needed to decide it.
class LeaveDialog extends StatefulWidget {
  const LeaveDialog({super.key, required this.repository, required this.leave, required this.now});

  final StaffRepository repository;
  final Leave leave;
  final DateTime now;

  @override
  State<LeaveDialog> createState() => _LeaveDialogState();
}

class _LeaveDialogState extends State<LeaveDialog> with Busy {
  final _note = TextEditingController();
  final _typing = FocusNode();
  bool _declining = false;

  @override
  void dispose() {
    _note.dispose();
    _typing.dispose();
    super.dispose();
  }

  Future<void> _decide(bool approve) => run(() async {
        final l = widget.leave;
        await widget.repository.decide(l.id, approve: approve, note: _note.text);
        if (mounted) Navigator.pop(context, approve ? 'The leave of ${l.name} is approved.${l.clashes > 0 ? ' ${shiftsText(l.clashes)} on the roster ${l.clashes == 1 ? 'needs' : 'need'} somebody else.' : ''}' : 'The leave of ${l.name} was declined.');
      });

  @override
  Widget build(BuildContext context) {
    final l = widget.leave, open = l.status == 'requested', a = l.allowance;
    return AlertDialog(
      scrollable: true,
      title: Text(l.name),
      content: SizedBox(
        width: 440,
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
          problemBanner(),
          Text(period(l.from, l.to, widget.now), style: Theme.of(context).textTheme.titleLarge?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
          Text(leaveSize(l)),
          const SizedBox(height: 10),
          Wrap(spacing: 6, runSpacing: 6, children: leavePills(l)),
          Said('Reason', l.reason),
          if (a != null) Said('After this', '${number(a.left)} of ${days(a.allowed)} left in ${l.from.year}'),
          if (l.clashes > 0) Said('Roster', '${shiftsText(l.clashes)} planned in this time. They stay on the roster, marked, until somebody else takes them.'),
          if (!open && l.decidedBy.isNotEmpty) Said(l.status == 'approved' ? 'Approved by' : 'Decided by', '${l.decidedBy}${l.decidedAt == null ? '' : ', ${shortDay(l.decidedAt!, widget.now)}'}'),
          Said('What was said', open ? '' : l.note),
          if (open && l.mine) const Padding(padding: EdgeInsets.only(top: 14), child: Notice.info('This is your own request. Somebody else who manages staff decides it.')),
          if (open && !l.mine)
            Padding(
              padding: const EdgeInsets.only(top: 14),
              child: TextField(
                controller: _note,
                focusNode: _typing,
                maxLength: 300,
                minLines: 1,
                maxLines: 3,
                onChanged: (_) => setState(() {}),
                decoration: InputDecoration(labelText: 'A note for ${l.name}', helperText: _declining ? 'Write why it is not possible. They will read it.' : 'Needed when you decline.', helperMaxLines: 2),
              ),
            ),
        ]),
      ),
      actions: [
        TextButton(onPressed: busy ? null : () => Navigator.pop(context), child: const Text('Back')),
        if (open && !l.mine) ...[
          OutlinedButton(
            onPressed: busy
                ? null
                : () {
                    if (_note.text.trim().length >= 3) {
                      _decide(false);
                      return;
                    }
                    setState(() => _declining = true);
                    _typing.requestFocus();
                  },
            child: const Text('Decline'),
          ),
          FilledButton(onPressed: busy ? null : () => _decide(true), child: Text(busy ? 'Saving…' : 'Approve')),
        ],
      ],
    );
  }
}

/// Somebody's record of employment.
class RecordDialog extends StatefulWidget {
  const RecordDialog({super.key, required this.repository, required this.person, required this.departments, required this.now});

  final StaffRepository repository;
  final Person person;
  final Map<String, String> departments;
  final DateTime now;

  @override
  State<RecordDialog> createState() => _RecordDialogState();
}

class _RecordDialogState extends State<RecordDialog> with Busy {
  Person get _p => widget.person;
  late final _title = TextEditingController(text: _p.jobTitle), _body = TextEditingController(text: _p.licenceBody), _number = TextEditingController(text: _p.licenceNumber);
  late String _contract = _p.contract.isEmpty ? 'permanent' : _p.contract;
  late String _department = widget.departments.containsKey(_p.departmentId) ? _p.departmentId : '';
  late DateTime? _since = _p.since, _ends = _p.licenceEnds;

  @override
  void dispose() {
    for (final c in [_title, _body, _number]) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _save() => run(() async {
        await widget.repository.saveRecord(_p.id, jobTitle: _title.text, contract: _contract, departmentId: _department, since: _since, body: _body.text, number: _number.text, licenceEnds: _ends);
        if (mounted) Navigator.pop(context, 'The record of ${_p.name} is saved.');
      });

  @override
  Widget build(BuildContext context) => FormDialog(title: 'Record of ${_p.name}', yes: 'Save', busy: busy, onYes: _title.text.trim().isEmpty ? null : _save, children: [
        problemBanner(),
        TextField(controller: _title, autofocus: _p.jobTitle.isEmpty, maxLength: 255, onChanged: (_) => setState(() {}), decoration: const InputDecoration(labelText: 'Job title', counterText: '')),
        _gap,
        Text('Contract', style: Theme.of(context).textTheme.labelLarge),
        const SizedBox(height: 6),
        Choices(options: contracts, value: _contract, onChanged: (v) => setState(() => _contract = v)),
        if (widget.departments.isNotEmpty) ...[
          _gap,
          DropdownButtonFormField<String>(
            value: _department,
            isExpanded: true,
            decoration: const InputDecoration(labelText: 'Department'),
            items: [const DropdownMenuItem(value: '', child: Text('None')), for (final d in widget.departments.entries) DropdownMenuItem(value: d.key, child: Text(d.value, overflow: TextOverflow.ellipsis))],
            onChanged: (v) => _department = v ?? '',
          ),
        ],
        _gap,
        DayField(label: 'Works here since', value: _since, clear: true, first: DateTime(1960), last: dayOf(widget.now), open: widget.now, onChanged: (d) => setState(() => _since = d)),
        const SizedBox(height: 22),
        Text('Licence to practise', style: Theme.of(context).textTheme.labelLarge),
        const SizedBox(height: 10),
        TextField(controller: _body, maxLength: 60, decoration: const InputDecoration(labelText: 'Given by (optional)', helperText: 'For example MDCN, NMCN or PCN', counterText: '')),
        _gap,
        TextField(controller: _number, maxLength: 60, decoration: const InputDecoration(labelText: 'Number (optional)', counterText: '')),
        _gap,
        DayField(label: 'Ends on (optional)', value: _ends, clear: true, first: DateTime(2000), last: DateTime(widget.now.year + 30), open: DateTime(widget.now.year + 1, widget.now.month, widget.now.day), helper: 'It shows under "Needs a look" 60 days before.', onChanged: (d) => setState(() => _ends = d)),
      ]);
}

/// How many working days of each kind of leave somebody has in a year.
class AllowanceDialog extends StatefulWidget {
  const AllowanceDialog({super.key, required this.repository, required this.person, required this.year, required this.current});

  final StaffRepository repository;
  final Person person;
  final int year;
  final List<Allowance> current;

  @override
  State<AllowanceDialog> createState() => _AllowanceDialogState();
}

class _AllowanceDialogState extends State<AllowanceDialog> with Busy {
  late final Map<String, TextEditingController> _fields = {
    for (final (k, _) in leaveKinds) k: TextEditingController(text: widget.current.where((a) => a.kind == k).map((a) => a.allowed == a.allowed.roundToDouble() ? '${a.allowed.round()}' : '${a.allowed}').firstOrNull),
  };

  @override
  void dispose() {
    for (final c in _fields.values) {
      c.dispose();
    }
    super.dispose();
  }

  num? _value(String t) => RegExp(r'^\d{1,3}([.,]5)?$').hasMatch(t.trim()) && double.parse(t.trim().replaceAll(',', '.')) <= 366 ? double.parse(t.trim().replaceAll(',', '.')) : null;
  bool _wrong(String k) => _fields[k]!.text.trim().isEmpty ? widget.current.any((a) => a.kind == k) : _value(_fields[k]!.text) == null;
  Map<String, num> get _given => {for (final e in _fields.entries) if (_value(e.value.text) != null) e.key: _value(e.value.text)!};

  Future<void> _save() => run(() async {
        await widget.repository.setAllowances(widget.person.id, widget.year, _given);
        if (mounted) Navigator.pop(context, 'The leave allowance of ${widget.person.name} for ${widget.year} is saved.');
      });

  @override
  Widget build(BuildContext context) => FormDialog(title: 'Leave in ${widget.year}', yes: 'Save', busy: busy, onYes: _given.isEmpty || _fields.keys.any(_wrong) ? null : _save, children: [
        problemBanner(),
        Text('Working days that ${widget.person.name} may take. A kind that is left empty has no limit.'),
        for (final (k, label) in leaveKinds) ...[
          _gap,
          TextField(
            controller: _fields[k],
            keyboardType: const TextInputType.numberWithOptions(decimal: true),
            onChanged: (_) => setState(() {}),
            decoration: InputDecoration(labelText: label, suffixText: 'days', errorText: _wrong(k) ? (_fields[k]!.text.trim().isEmpty ? 'Write 0 when there is none.' : 'Whole or half days, for example 20.') : null),
          ),
        ],
      ]);
}

/// A course somebody has done.
class TrainingDialog extends StatefulWidget {
  const TrainingDialog({super.key, required this.repository, required this.personId, required this.name, required this.courses, required this.now, this.courseId});

  final StaffRepository repository;
  final String personId, name;
  final List<Course> courses;
  final DateTime now;
  final String? courseId;

  @override
  State<TrainingDialog> createState() => _TrainingDialogState();
}

class _TrainingDialogState extends State<TrainingDialog> with Busy {
  late String? _course = widget.courseId;
  late DateTime? _done = dayOf(widget.now);
  final _number = TextEditingController();

  @override
  void dispose() {
    _number.dispose();
    super.dispose();
  }

  Future<void> _save() => run(() async {
        await widget.repository.addTraining(widget.personId, courseId: _course!, done: _done!, number: _number.text);
        if (mounted) Navigator.pop(context, '${widget.courses.firstWhere((c) => c.id == _course).name} is written down for ${widget.name}.');
      });

  @override
  Widget build(BuildContext context) {
    final c = widget.courses.where((c) => c.id == _course).firstOrNull, d = _done;
    return FormDialog(title: 'Training of ${widget.name}', yes: 'Save', busy: busy, onYes: _course == null || d == null ? null : _save, children: [
      problemBanner(),
      DropdownButtonFormField<String>(
        value: _course,
        isExpanded: true,
        decoration: const InputDecoration(labelText: 'Course'),
        items: [for (final c in widget.courses) if (c.active) DropdownMenuItem(value: c.id, child: Text(c.name, overflow: TextOverflow.ellipsis))],
        onChanged: (v) => setState(() => _course = v),
      ),
      _gap,
      DayField(
        label: 'Done on',
        value: d,
        first: DateTime(2000),
        last: dayOf(widget.now),
        onChanged: (v) => setState(() => _done = v),
        helper: c == null ? null : c.months == 0 ? 'The certificate does not end.' : 'The certificate holds for ${c.months == 1 ? '1 month' : '${c.months} months'}.',
      ),
      _gap,
      TextField(controller: _number, maxLength: 100, decoration: const InputDecoration(labelText: 'Certificate number (optional)', counterText: '')),
    ]);
  }
}

/// A course the hospital wants its staff to do.
class CourseDialog extends StatefulWidget {
  const CourseDialog({super.key, required this.repository, this.course});

  final StaffRepository repository;
  final Course? course;

  @override
  State<CourseDialog> createState() => _CourseDialogState();
}

class _CourseDialogState extends State<CourseDialog> with Busy {
  final _name = TextEditingController();
  late final _months = TextEditingController(text: (widget.course?.months ?? 0) == 0 ? '' : '${widget.course!.months}');
  late bool _needed = widget.course?.needed ?? true, _active = widget.course?.active ?? true;

  @override
  void dispose() {
    _name.dispose();
    _months.dispose();
    super.dispose();
  }

  int? get _hold => int.tryParse(_months.text.trim());
  bool get _monthsOk => _months.text.trim().isEmpty || (_hold != null && _hold! >= 1 && _hold! <= 240);

  Future<void> _save() => run(() async {
        final c = widget.course;
        c == null ? await widget.repository.addCourse(name: _name.text, months: _hold, needed: _needed) : await widget.repository.changeCourse(c.id, months: _hold, needed: _needed, active: _active);
        if (mounted) Navigator.pop(context, c == null ? '${_name.text.trim()} was added.' : '${c.name} is saved.');
      });

  @override
  Widget build(BuildContext context) => FormDialog(title: widget.course?.name ?? 'New course', yes: widget.course == null ? 'Add the course' : 'Save', busy: busy, onYes: !_monthsOk || (widget.course == null && _name.text.trim().isEmpty) ? null : _save, children: [
        problemBanner(),
        if (widget.course == null) ...[
          TextField(controller: _name, autofocus: true, maxLength: 255, onChanged: (_) => setState(() {}), decoration: const InputDecoration(labelText: 'Name', helperText: 'For example Basic life support', counterText: '')),
          _gap,
        ],
        TextField(
          controller: _months,
          keyboardType: TextInputType.number,
          onChanged: (_) => setState(() {}),
          decoration: InputDecoration(labelText: 'A certificate holds for (optional)', suffixText: 'months', helperText: 'Empty when it does not end. A change counts for certificates written down from now on.', helperMaxLines: 3, errorText: _monthsOk ? null : 'A number of months, from 1 to 240.'),
        ),
        SwitchListTile(contentPadding: EdgeInsets.zero, value: _needed, onChanged: (v) => setState(() => _needed = v), title: const Text('Everybody needs it'), subtitle: const Text('Whoever has not done it is shown under "Missing or ended".')),
        if (widget.course != null) SwitchListTile(contentPadding: EdgeInsets.zero, value: _active, onChanged: (v) => setState(() => _active = v), title: const Text('Still offered')),
      ]);
}

class HolidayDialog extends StatefulWidget {
  const HolidayDialog({super.key, required this.repository, required this.now});

  final StaffRepository repository;
  final DateTime now;

  @override
  State<HolidayDialog> createState() => _HolidayDialogState();
}

class _HolidayDialogState extends State<HolidayDialog> with Busy {
  final _name = TextEditingController();
  DateTime? _day;

  @override
  void dispose() {
    _name.dispose();
    super.dispose();
  }

  Future<void> _save() => run(() async {
        await widget.repository.addHoliday(_day!, _name.text);
        if (mounted) Navigator.pop(context, '${_name.text.trim()} was added. It does not count as a day of leave.');
      });

  @override
  Widget build(BuildContext context) => FormDialog(title: 'Public holiday', yes: 'Add', busy: busy, onYes: _day == null || _name.text.trim().isEmpty ? null : _save, children: [
        problemBanner(),
        TextField(controller: _name, autofocus: true, maxLength: 120, onChanged: (_) => setState(() {}), decoration: const InputDecoration(labelText: 'Name', helperText: 'For example Eid-el-Fitr', counterText: '')),
        _gap,
        DayField(label: 'Day', value: _day, first: DateTime(widget.now.year), last: DateTime(widget.now.year + 2, 12, 31), open: widget.now, onChanged: (d) => setState(() => _day = d)),
      ]);
}

/// Asks for leave, and says what it costs before it is sent.
class AskLeaveDialog extends StatefulWidget {
  const AskLeaveDialog({super.key, required this.repository, required this.allowances, required this.holidays, required this.now});

  final StaffRepository repository;

  /// By year, for this year and the next.
  final Map<int, List<Allowance>> allowances;
  final List<Holiday> holidays;
  final DateTime now;

  @override
  State<AskLeaveDialog> createState() => _AskLeaveDialogState();
}

class _AskLeaveDialogState extends State<AskLeaveDialog> with Busy {
  String _kind = 'annual';
  DateTime? _from, _to;
  final _why = TextEditingController();

  @override
  void dispose() {
    _why.dispose();
    super.dispose();
  }

  /// What it takes from the allowance of a year, and what is left of it after that; null when that year has no limit.
  List<(int, int, double?)> get _cost => [
        if (_from != null && _to != null)
          for (var y = _from!.year; y <= _to!.year; y++)
            () {
              final n = workingDays(_from!.year == y ? _from! : DateTime(y), _to!.year == y ? _to! : DateTime(y, 12, 31), widget.holidays);
              return (y, n, (widget.allowances[y] ?? const <Allowance>[]).where((a) => a.kind == _kind).map((a) => a.left - n).firstOrNull);
            }(),
      ];

  Future<void> _send() => run(() async {
        await widget.repository.askLeave(kind: _kind, from: _from!, to: _to!, reason: _why.text);
        if (mounted) Navigator.pop(context, 'You asked for ${leaveText(_kind).toLowerCase()}, ${period(_from!, _to!, widget.now)}. You will be told when it is decided.');
      });

  @override
  Widget build(BuildContext context) {
    final today = dayOf(widget.now), last = DateTime(today.year + 1, 12, 31), cost = _cost, n = cost.fold(0, (s, c) => s + c.$2);
    final short = cost.where((c) => c.$3 != null && c.$3! < 0).firstOrNull;
    return FormDialog(title: 'Ask for leave', yes: 'Send', busy: busy, onYes: _from == null || _to == null || short != null ? null : _send, children: [
      problemBanner(),
      DropdownButtonFormField<String>(value: _kind, isExpanded: true, decoration: const InputDecoration(labelText: 'Kind'), items: [for (final (k, t) in leaveKinds) DropdownMenuItem(value: k, child: Text(t))], onChanged: (v) => setState(() => _kind = v ?? _kind)),
      _gap,
      DayField(
        label: 'First day',
        value: _from,
        first: today,
        last: last,
        open: today,
        onChanged: (d) => setState(() {
          _from = d;
          if (_to == null || _to!.isBefore(d!)) _to = d;
        }),
      ),
      _gap,
      DayField(label: 'Last day', value: _to, first: _from ?? today, last: last, open: _from ?? today, onChanged: (d) => setState(() => _to = d)),
      if (cost.isNotEmpty) ...[
        _gap,
        if (short != null)
          Notice('That is ${days(short.$2)} in ${short.$1}: ${days(-short.$3!)} more than you have left.', icon: Icons.error_outline, tone: SaloraColors.red)
        else
          Notice.info([
            n == 0 ? 'No working days: a weekend or a public holiday.' : '${n == 1 ? '1 working day' : '$n working days'}, without weekends and public holidays.',
            for (final c in cost) if (c.$3 != null) 'After this you have ${days(c.$3!)} left in ${c.$1}.',
          ].join(' ')),
      ],
      _gap,
      TextField(controller: _why, maxLength: 500, minLines: 1, maxLines: 3, decoration: const InputDecoration(labelText: 'Reason (optional)', helperText: 'Those who decide will read it.')),
    ]);
  }
}

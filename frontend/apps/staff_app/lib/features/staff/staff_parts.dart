import 'package:flutter/material.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../appointments/appointment_list_screen.dart' show TimeTag;
import 'staff_repository.dart';

/// Pieces that the staff office and "My work" both show.

String shiftsText(int n) => n == 1 ? '1 shift' : '$n shifts';
Color shiftTone(String kind) => switch (kind) { 'day' => SaloraColors.info, 'night' => SaloraColors.accent, 'on_call' => SaloraColors.amber, _ => SaloraColors.muted };
IconData shiftIcon(String kind) => switch (kind) { 'day' => Icons.light_mode_outlined, 'night' => Icons.nightlight_outlined, 'on_call' => Icons.phone_in_talk_outlined, _ => Icons.schedule };

/// Whether somebody whose shift is today has come.
Pill presencePill(Shift s, DateTime now) {
  if (s.leftAt != null) return Pill('Left ${hour(s.leftAt!)}', SaloraColors.muted, icon: Icons.logout);
  if (s.cameAt != null) return Pill('Here since ${hour(s.cameAt!)}', SaloraColors.green, icon: Icons.check);
  if (s.onLeave) return const Pill('On leave: find somebody else', SaloraColors.red, icon: Icons.event_busy_outlined);
  if (s.starts.isAfter(now)) return Pill('Comes at ${hour(s.starts)}', SaloraColors.muted, icon: Icons.schedule);
  return s.ends.isAfter(now) ? const Pill('Not here yet', SaloraColors.amber, icon: Icons.priority_high) : const Pill('Did not clock in', SaloraColors.muted, icon: Icons.help_outline);
}

List<Pill> leavePills(Leave l) => [
      switch (l.status) {
        'requested' => const Pill('Waiting for a decision', SaloraColors.amber, icon: Icons.hourglass_empty),
        'approved' => const Pill('Approved', SaloraColors.green, icon: Icons.check),
        'rejected' => const Pill('Declined', SaloraColors.red, icon: Icons.close),
        _ => const Pill('Taken back', SaloraColors.muted, icon: Icons.undo),
      },
      if (l.clashes > 0) Pill('${shiftsText(l.clashes)} planned then', SaloraColors.red, icon: Icons.event_busy_outlined),
    ];

/// "Annual leave, 5 working days".
String leaveSize(Leave l) => '${leaveText(l.kind)}, ${l.workingDays} working ${l.workingDays == 1 ? 'day' : 'days'}';

/// How a licence stands. Nothing when somebody has none, or when it is good for long.
Pill? licencePill(Person p, DateTime now) => p.licenceOver
    ? Pill('Licence ended ${shortDay(p.licenceEnds!, now)}', SaloraColors.red, icon: Icons.error_outline)
    : p.licenceSoon
        ? Pill('Licence ends ${shortDay(p.licenceEnds!, now)}', SaloraColors.amber, icon: Icons.event_outlined)
        : null;

Pill certificatePill(Certificate c, DateTime now) => c.ends == null
    ? const Pill('Does not end', SaloraColors.green, icon: Icons.check)
    : c.over
        ? Pill('Ended ${shortDay(c.ends!, now)}', SaloraColors.red, icon: Icons.error_outline)
        : c.soon
            ? Pill('Ends ${shortDay(c.ends!, now)}', SaloraColors.amber, icon: Icons.event_outlined)
            : Pill('Good until ${shortDay(c.ends!, now)}', SaloraColors.green, icon: Icons.check);

Pill appraisalPill(Appraisal a, {bool mine = false}) => switch (a.status) {
      'draft' => const Pill('Still being written', SaloraColors.amber, icon: Icons.edit_outlined),
      'submitted' => Pill(mine ? 'To read' : 'Not read yet', SaloraColors.info, icon: Icons.mark_email_unread_outlined),
      _ => const Pill('Read', SaloraColors.green, icon: Icons.check),
    };

/// Shifts to come, one line each.
Widget shiftRows(List<Shift> shifts, DateTime now, {void Function(Shift)? onTap, bool places = false}) => Rows(leadingHead: 'From', titleHead: 'Day', stateHead: 'Kind', children: [
      for (final s in shifts)
        RowCard(
          leading: TimeTag(hour(s.starts)),
          title: dayWord(s.starts, now),
          text: ['until ${hour(s.ends)}${sameDay(s.starts, s.ends) ? '' : ' the next day'}', if (places && s.facility.isNotEmpty) s.facility].join(' · '),
          pills: [Pill(shiftKindText(s.kind), shiftTone(s.kind), icon: shiftIcon(s.kind)), if (s.onLeave) const Pill('On leave then', SaloraColors.red, icon: Icons.event_busy_outlined)],
          onTap: onTap == null ? null : () => onTap(s),
        ),
    ]);

/// What is left of each kind of leave this year.
class Allowances extends StatelessWidget {
  const Allowances(this.list, {super.key, required this.year, required this.nothing});

  final List<Allowance> list;
  final int year;

  /// Said when nobody has written down how much there is.
  final String nothing;

  @override
  Widget build(BuildContext context) {
    final small = Theme.of(context).textTheme.bodySmall?.copyWith(color: SaloraColors.muted);
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      if (list.isEmpty) Text(nothing),
      for (final a in list)
        MergeSemantics(
          child: Padding(
            padding: const EdgeInsets.symmetric(vertical: 7),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Row(children: [
                Expanded(child: Text(leaveText(a.kind))),
                const SizedBox(width: 12),
                Text('${days(a.left)} left', style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
              ]),
              const SizedBox(height: 5),
              Fraction(a.allowed <= 0 ? 1.0 : ((a.approved + a.pending) / a.allowed).clamp(0.0, 1.0)),
              const SizedBox(height: 4),
              Text('${days(a.approved)} approved${a.pending > 0 ? ', ${days(a.pending)} asked for' : ''}, of ${days(a.allowed)} in $year', style: small),
            ]),
          ),
        ),
    ]);
  }
}

/// A line that leads somewhere, inside a panel.
class LinkLine extends StatelessWidget {
  const LinkLine(this.icon, this.text, {super.key, required this.tone, required this.onTap});

  final IconData icon;
  final String text;
  final Color tone;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) => Semantics(
        button: true,
        child: InkWell(
          onTap: onTap,
          borderRadius: BorderRadius.circular(SaloraRadius.field),
          child: ConstrainedBox(
            constraints: const BoxConstraints(minHeight: 48),
            child: Row(children: [
              Icon(icon, size: 20, color: tone),
              const SizedBox(width: 10),
              Expanded(child: Padding(padding: const EdgeInsets.symmetric(vertical: 6), child: Text(text, style: const TextStyle(color: SaloraColors.ink)))),
              const Icon(Icons.chevron_right, size: 20, color: SaloraColors.muted),
            ]),
          ),
        ),
      );
}

/// A day that is picked from a calendar.
class DayField extends StatelessWidget {
  const DayField({super.key, required this.label, required this.value, required this.onChanged, required this.first, required this.last, this.open, this.helper, this.clear = false});

  final String label;
  final DateTime? value;
  final ValueChanged<DateTime?> onChanged;
  final DateTime first, last;

  /// The day the calendar opens at while none is chosen.
  final DateTime? open;
  final String? helper;

  /// May be left empty, so it can be emptied again.
  final bool clear;

  @override
  Widget build(BuildContext context) {
    final v = value;
    Future<void> pick() async {
      var at = v ?? open ?? DateTime.now();
      if (at.isBefore(first)) at = first;
      if (at.isAfter(last)) at = last;
      final d = await showDatePicker(context: context, initialDate: at, firstDate: first, lastDate: last);
      if (d != null) onChanged(d);
    }

    return Semantics(
      button: true,
      child: InkWell(
        onTap: pick,
        borderRadius: BorderRadius.circular(SaloraRadius.field),
        child: InputDecorator(
          isEmpty: v == null,
          decoration: InputDecoration(
            labelText: label,
            helperText: helper,
            helperMaxLines: 3,
            suffixIcon: clear && v != null ? IconButton(tooltip: 'Empty: $label', icon: const Icon(Icons.close), onPressed: () => onChanged(null)) : const Icon(Icons.calendar_today_outlined),
          ),
          child: v == null ? null : Text('${v.day} ${const ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'][v.month - 1]} ${v.year}'),
        ),
      ),
    );
  }
}

/// A time of the day.
class HourField extends StatelessWidget {
  const HourField({super.key, required this.label, required this.value, required this.onChanged});

  final String label;
  final TimeOfDay value;
  final ValueChanged<TimeOfDay> onChanged;

  @override
  Widget build(BuildContext context) => Semantics(
        button: true,
        child: InkWell(
          onTap: () async {
            final t = await showTimePicker(context: context, initialTime: value, builder: (context, child) => MediaQuery(data: MediaQuery.of(context).copyWith(alwaysUse24HourFormat: true), child: child!));
            if (t != null) onChanged(t);
          },
          borderRadius: BorderRadius.circular(SaloraRadius.field),
          child: InputDecorator(decoration: InputDecoration(labelText: label, suffixIcon: const Icon(Icons.schedule)), child: Text('${two(value.hour)}:${two(value.minute)}')),
        ),
      );
}

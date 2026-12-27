import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../nursing/ward_part.dart' show Said, WardPart, openPage;
import 'appraisal_screen.dart';
import 'staff_forms.dart';
import 'staff_parts.dart';
import 'staff_repository.dart';
import 'staff_screen.dart' show leaveCard;

/// One member of staff: what they do here, their licence, shifts, leave, training and appraisals.
class PersonScreen extends StatefulWidget {
  const PersonScreen({super.key, required this.personId, this.repository, this.now = DateTime.now});

  final String personId;
  final StaffRepository? repository;
  final DateTime Function() now;

  @override
  State<PersonScreen> createState() => _PersonScreenState();
}

class _PersonScreenState extends State<PersonScreen> with Busy {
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

  Future<String?> _dialog(Widget form) => showDialog<String>(context: context, builder: (_) => form);

  Future<String?> _record(Person p) async {
    final departments = await _repo.departments();
    return mounted ? _dialog(RecordDialog(repository: _repo, person: p, departments: departments, now: widget.now())) : null;
  }

  Future<String?> _plan(Person p) async {
    var place = p.places.keys.firstOrNull;
    if (p.places.length > 1) {
      place = await showDialog<String>(context: context, builder: (c) => SimpleDialog(title: const Text('Where?'), children: [for (final f in p.places.entries) SimpleDialogOption(onPressed: () => Navigator.pop(c, f.key), child: Padding(padding: const EdgeInsets.symmetric(vertical: 8), child: Text(f.value)))]));
    }
    return place == null || !mounted ? null : _dialog(PlanDialog(repository: _repo, facilityId: place, people: [p], personId: p.id, week: mondayOf(widget.now()), now: widget.now()));
  }

  Future<String?> _training(Person p) async {
    final courses = await _repo.courses();
    if (!mounted) return null;
    if (!courses.any((c) => c.active)) return 'There is no course yet. Add one under Staff, Training.';
    return _dialog(TrainingDialog(repository: _repo, personId: p.id, name: p.name, courses: courses, now: widget.now()));
  }

  Future<String?> _appraise(Person p) async {
    final a = await showDialog<Appraisal>(context: context, builder: (_) => _PeriodDialog(repository: _repo, person: p, now: widget.now()));
    return a == null || !mounted ? null : openPage(context, AppraisalScreen(appraisal: a, name: p.name, repository: widget.repository, now: widget.now));
  }

  @override
  Widget build(BuildContext context) {
    final now = widget.now(), year = now.year;
    return Scaffold(
      appBar: AppBar(title: const Text('Member of staff'), actions: [IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: () => setState(() => _turn++)), const SizedBox(width: 12)]),
      body: ScreenList(wide: true, children: [
        if (_said != null) Notice(_said!),
        problemBanner(),
        WardPart<Person>(
          turn: _turn,
          load: () => _repo.person(widget.personId),
          builder: (context, p, _) => [
            PatientHeader(name: p.name, lines: [p.work, if (p.jobTitle.isNotEmpty && p.roles.isNotEmpty) 'Signs in as ${p.roles.join(', ')}'], pills: [
              if (p.hereSince != null) Pill('Here since ${hour(p.hereSince!)}', SaloraColors.green, icon: Icons.check),
              if (p.awayUntil != null) Pill('On leave until ${shortDay(p.awayUntil!, now)}', SaloraColors.info, icon: Icons.beach_access_outlined),
              if (licencePill(p, now) case final pill?) pill,
              if (!p.hasRecord) const Pill('No record yet', SaloraColors.muted, icon: Icons.edit_note),
            ]),
            Sides(sideFirst: !p.hasRecord, main: [
              const Heading('Next shifts'),
              WardPart<List<Shift>>(turn: _turn, loading: const LoadingLines(), load: () => _repo.shifts(personId: p.id, from: now), builder: (context, list, _) => [
                    if (list.isEmpty) const Empty(icon: Icons.event_busy_outlined, title: 'No shifts are planned.'),
                    shiftRows(list.take(8).toList(), now, places: p.places.length > 1),
                    if (list.length > 8) Padding(padding: const EdgeInsets.only(bottom: 12), child: Text('and ${list.length - 8} more. The roster shows them all.')),
                  ]),
              const Heading('Leave'),
              WardPart<List<Leave>>(turn: _turn, loading: const LoadingLines(), load: () => _repo.leave(personId: p.id), builder: (context, list, _) => [
                    if (list.isEmpty) const Empty(icon: Icons.beach_access_outlined, title: 'No leave yet.'),
                    Rows(titleHead: 'When', stateHead: 'State', children: [for (final l in list.take(10)) leaveCard(l, now, named: false, onTap: () => _go(() => _dialog(LeaveDialog(repository: _repo, leave: l, now: now))))]),
                  ]),
              const Heading('Training'),
              WardPart<List<Certificate>>(turn: _turn, loading: const LoadingLines(), load: () => _repo.training(p.id), builder: (context, list, _) => [
                    if (list.isEmpty) const Empty(icon: Icons.school_outlined, title: 'No training is written down.'),
                    certificateRows(list, now),
                  ]),
              const Heading('Appraisals'),
              WardPart<List<Appraisal>>(turn: _turn, loading: const LoadingLines(), load: () => _repo.appraisals(personId: p.id), builder: (context, list, _) => [
                    if (list.isEmpty) const Empty(icon: Icons.reviews_outlined, title: 'No appraisals yet.'),
                    Rows(titleHead: 'Period', stateHead: 'State', children: [
                      for (final a in list)
                        RowCard(
                          title: period(a.from, a.to, now),
                          text: [if (a.overall != null) 'Overall ${a.overall!.toStringAsFixed(1)} of 5', if (a.by.isNotEmpty) 'by ${a.by}'].join(' · '),
                          pills: [appraisalPill(a)],
                          onTap: () => _go(() => openPage(context, AppraisalScreen(appraisal: a, name: p.name, repository: widget.repository, now: widget.now))),
                        ),
                    ]),
                  ]),
            ], side: [
              ...nextSteps(context, [
                p.hasRecord
                    ? OutlinedButton.icon(icon: const Icon(Icons.edit_outlined), label: const Text('Change the record'), onPressed: busy ? null : () => _go(() => _record(p)))
                    : FilledButton.icon(icon: const Icon(Icons.edit_note), label: const Text('Write the record'), onPressed: busy ? null : () => _go(() => _record(p))),
                const SizedBox(height: 8),
                OutlinedButton.icon(icon: const Icon(Icons.event_outlined), label: const Text('Plan shifts'), onPressed: busy ? null : () => _go(() => _plan(p))),
                const SizedBox(height: 8),
                OutlinedButton.icon(icon: const Icon(Icons.school_outlined), label: const Text('Write down training'), onPressed: busy ? null : () => _go(() => _training(p))),
                if (!p.isYou) ...[
                  const SizedBox(height: 8),
                  OutlinedButton.icon(icon: const Icon(Icons.reviews_outlined), label: const Text('Start an appraisal'), onPressed: busy ? null : () => _go(() => _appraise(p))),
                ],
              ]),
              const SizedBox(height: 12),
              if (p.hasRecord)
                Panel(children: [
                  const PanelTitle('Record'),
                  Said('Contract', contractText(p.contract)),
                  Said('Department', p.department),
                  Said('Works here since', p.since == null ? '' : shortDay(p.since!, now).substring(4)),
                  Said('Works at', p.places.values.join(', ')),
                  Said('Licence', [if (p.licenceBody.isNotEmpty) p.licenceBody, if (p.licenceNumber.isNotEmpty) p.licenceNumber].join(' ')),
                  Said(p.licenceOver ? 'Licence ended' : 'Licence ends', p.licenceEnds == null ? '' : shortDay(p.licenceEnds!, now)),
                ]),
              Panel(children: [
                PanelTitle('Leave in $year'),
                WardPart<List<Allowance>>(turn: _turn, loading: const LoadingLines(bare: true), load: () => _repo.allowances(p.id, year), builder: (context, list, _) => [
                      Allowances(list, year: year, nothing: 'No limit is written down.'),
                      const SizedBox(height: 6),
                      OutlinedButton(onPressed: busy ? null : () => _go(() => _dialog(AllowanceDialog(repository: _repo, person: p, year: year, current: list))), child: Text(list.isEmpty ? 'Set the allowance' : 'Change the allowance')),
                    ]),
              ]),
            ]),
          ],
        ),
      ]),
    );
  }
}

/// The newest first, as the server sends them. One that was renewed since is only history: it does not say "ended" as if something had to be done.
Widget certificateRows(List<Certificate> list, DateTime now) {
  final newest = <String, Certificate>{};
  for (final c in list) {
    newest.putIfAbsent(c.courseId, () => c);
  }
  bool counts(Certificate c) => identical(newest[c.courseId], c);
  return Rows(titleHead: 'Course', stateHead: 'Certificate', children: [
      for (final c in list) RowCard(quiet: !counts(c), edge: c.over && counts(c) ? SaloraColors.red : null, title: c.course, text: [if (c.done != null) 'done ${shortDay(c.done!, now)}', if (c.number.isNotEmpty) 'no. ${c.number}'].join(' · '), pills: [counts(c) ? certificatePill(c, now) : const Pill('Renewed since', SaloraColors.muted, icon: Icons.history)]),
    ]);
}

/// Which months an appraisal is about.
class _PeriodDialog extends StatefulWidget {
  const _PeriodDialog({required this.repository, required this.person, required this.now});

  final StaffRepository repository;
  final Person person;
  final DateTime now;

  @override
  State<_PeriodDialog> createState() => _PeriodDialogState();
}

class _PeriodDialogState extends State<_PeriodDialog> with Busy {
  late DateTime? _from = DateTime(widget.now.year), _to = DateTime(widget.now.year, 12, 31);

  Future<void> _start() => run(() async {
        final a = await widget.repository.startAppraisal(widget.person.id, _from!, _to!);
        if (mounted) Navigator.pop(context, a);
      });

  @override
  Widget build(BuildContext context) {
    final last = DateTime(widget.now.year + 1, 12, 31), ok = _from != null && _to != null && _to!.isAfter(_from!);
    return FormDialog(title: 'Appraisal of ${widget.person.name}', yes: 'Start', busy: busy, onYes: ok ? _start : null, children: [
      problemBanner(),
      const Text('Nobody else sees it until you hand it over.'),
      const SizedBox(height: 14),
      DayField(label: 'From', value: _from, first: DateTime(2000), last: last, onChanged: (d) => setState(() => _from = d)),
      const SizedBox(height: 14),
      DayField(label: 'Until', value: _to, first: DateTime(2000), last: last, helper: ok ? null : 'The last day comes after the first.', onChanged: (d) => setState(() => _to = d)),
    ]);
  }
}

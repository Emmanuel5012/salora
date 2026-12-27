import 'dart:typed_data';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/files.dart' as files;
import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../appointments/appointment_repository.dart' show AppointmentInfo;
import '../billing/billing_repository.dart' show methodLabel;
import '../billing/money.dart';
import '../emergency/emergency_repository.dart' show outcomeText, triageText;
import '../staff/staff_parts.dart' show DayField;
import '../staff/staff_repository.dart' show dayOf, isoDay, number, plusDays;
import '../wards/ward_repository.dart' show dischargeText, facilityNames;
import 'over_time.dart';
import 'report_repository.dart';

/// How the hospital is doing: what was done, what was treated, what was earned, and whether the books agree. Every look is written to the audit log, so
/// nothing is asked for until someone opens it, and an answer already here is used again.
class ReportsScreen extends StatefulWidget {
  const ReportsScreen({super.key, this.part, this.repository, this.now = DateTime.now, this.save});

  final String? part;
  final ReportRepository? repository;
  final DateTime Function() now;

  /// Gives a file to the person. Only the app in a browser can.
  final void Function(String name, String mime, Uint8List bytes)? save;

  @override
  State<ReportsScreen> createState() => _ReportsScreenState();
}

/// One of the numbers on top of a report. The chosen one is drawn over time below.
typedef _Measure = ({String key, IconData icon, String label, bool money});

class _ReportsScreenState extends State<ReportsScreen> with Busy {
  late final Session _session = context.read<Session>();
  late final ReportRepository _repo = widget.repository ?? ReportRepository(_session.api);
  late final List<(String, String, String)> _parts = reportParts(_session);
  late String _part = _parts.any((p) => p.$1 == widget.part) ? widget.part! : _parts.firstOrNull?.$1 ?? '';
  late String _period = 'days30';
  late DateTime _from = periodDays(_period, widget.now()).$1, _to = periodDays(_period, widget.now()).$2;
  Map<String, String> _places = const {};
  String? _place, _error, _said;

  /// Everything asked for on this page, by what was asked.
  final _answers = <String, Object>{};

  /// What each report showed last. It stays, paler, until the next answer is here.
  final _shown = <String, Object>{};
  final _chosen = <String, String>{};
  String? _asking;

  late final void Function(String, String, Uint8List)? _save = widget.save ?? (files.canUseFiles ? files.openFile : null);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      _ask();
      // Without the names there is simply nothing to choose between: the reports are then about every place this person works for.
      facilityNames(_repo.api).then((n) => mounted ? setState(() => _places = n) : null, onError: (_) => null);
    });
  }

  String get _key => [_part, isoDay(_from), isoDay(_to), if (_part != 'books') _place ?? ''].join('|');

  Future<void> _ask() async {
    if (_part.isEmpty) return;
    final key = _key, part = _part;
    setState(() {
      _error = _said = null;
      if (_answers[key] != null) _shown[part] = _answers[key]!;
      _asking = _answers[key] == null ? key : null;
    });
    if (_asking == null) return;
    try {
      final got = part == 'books' ? await _repo.books(_from, _to) : await _repo.report(_parts.firstWhere((p) => p.$1 == part).$3, _from, _to, facilityId: _place);
      _answers[key] = got;
      if (mounted && key == _key) {
        setState(() {
          _shown[part] = got;
          _asking = null;
        });
      }
    } catch (e) {
      if (mounted && key == _key) {
        setState(() {
          _error = friendlyError(e);
          _asking = null;
          _shown.remove(part);       // numbers of another period must not stand under this one
        });
      }
    }
  }

  Future<void> _refresh() {
    _answers.clear();
    return _ask();
  }

  void _setPeriod(String id) {
    _period = id;
    if (id != 'own') {
      final (from, to) = periodDays(id, widget.now());
      _from = from;
      _to = to;
      _ask();
    } else {
      setState(() {});
    }
  }

  /// The other end follows when the two would be the wrong way round or more than a year apart.
  void _setDays({DateTime? from, DateTime? to}) {
    if (from != null) {
      _from = from;
      if (_to.isBefore(from)) _to = from;
      if (_to.isAfter(plusDays(from, 365))) _to = plusDays(from, 365);
    }
    if (to != null) {
      _to = to;
      if (_from.isAfter(to)) _from = to;
      if (_from.isBefore(plusDays(to, -365))) _from = plusDays(to, -365);
    }
    _ask();
  }

  Future<void> _download() => run(() async {
        final (_, word, name) = _parts.firstWhere((p) => p.$1 == _part);
        final bytes = await _repo.sheet(name, _from, _to, facilityId: _place);
        final file = 'Salora ${word.toLowerCase()} ${isoDay(_from)} to ${isoDay(_to)}.csv';
        _save!(file, 'text/csv', bytes);
        if (mounted) setState(() => _said = '“$file” is in your downloads.');
      });

  @override
  Widget build(BuildContext context) {
    final value = _shown[_part];
    final saves = _save != null && _part != 'books' && value != null;
    return WorkScreen(
      title: 'Reports',
      icon: Icons.download_outlined,
      label: busy ? 'Making the file' : 'Download for a spreadsheet',
      onPressed: saves && !busy && _asking == null ? _download : null,
      actions: [IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: _refresh), const SizedBox(width: 12)],
      body: ScreenList(wide: true, underButton: saves && !Desk.of(context), onRefresh: _refresh, children: [
        if (_parts.isEmpty) const Empty(icon: Icons.insights_outlined, title: 'Your role has no reports.'),
        if (_parts.isNotEmpty) ...[
          if (_parts.length > 1)
            Padding(
              padding: const EdgeInsets.only(bottom: 14),
              child: DefaultTabController(
                length: _parts.length,
                initialIndex: _parts.indexWhere((p) => p.$1 == _part).clamp(0, _parts.length - 1),
                child: TabBar(
                  isScrollable: true,
                  tabAlignment: TabAlignment.start,
                  tabs: [for (final p in _parts) Tab(text: p.$2)],
                  onTap: (i) {
                    _part = _parts[i].$1;
                    _ask();
                  },
                ),
              ),
            ),
          _filters(),
          problemBanner(),
          if (_said != null) Notice(_said!),
          if (_error != null) ...[
            ErrorBanner(_error!),
            Align(alignment: Alignment.centerLeft, child: TextButton(onPressed: _ask, child: const Text('Try again'))),
          ],
          if (value == null && _asking != null) const Placeholders(),
          if (value != null)
            // The answer before stays while the next one is on its way, so the page does not jump. Its own dates stand above it.
            Semantics(
              label: _asking == null ? null : 'Loading',
              child: AnimatedOpacity(
                duration: const Duration(milliseconds: 150),
                opacity: _asking == null ? 1 : 0.45,
                child: IgnorePointer(
                  ignoring: _asking != null,
                  child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: value is Books ? _books(value) : _report(value as Report)),
                ),
              ),
            ),
        ],
      ]),
    );
  }

  Widget _filters() {
    final now = widget.now(), today = dayOf(now);
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      Choices(options: reportPeriods, value: _period, onChanged: _setPeriod),
      if (_period == 'own')
        Align(
          alignment: Alignment.centerLeft,
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 520),
            child: Padding(
              padding: const EdgeInsets.only(top: 4, bottom: 12),
              child: Pair(
                DayField(label: 'First day', value: _from, first: DateTime(today.year - 5), last: today, onChanged: (d) => _setDays(from: d)),
                DayField(label: 'Last day', value: _to, first: DateTime(today.year - 5), last: today, onChanged: (d) => _setDays(to: d)),
                below: 12,
              ),
            ),
          ),
        ),
      if (_places.length > 1 && _part != 'books')
        Align(
          alignment: Alignment.centerLeft,
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 520),
            child: Padding(
              padding: const EdgeInsets.only(top: 4, bottom: 12),
              child: DropdownButtonFormField<String?>(
                value: _place,
                isExpanded: true,
                decoration: const InputDecoration(labelText: 'Facility', prefixIcon: Icon(Icons.apartment_outlined)),
                items: [
                  const DropdownMenuItem(child: Text('All of them together')),
                  for (final p in _places.entries) DropdownMenuItem(value: p.key, child: Text(p.value, overflow: TextOverflow.ellipsis)),
                ],
                onChanged: (v) {
                  _place = v;
                  _ask();
                },
              ),
            ),
          ),
        ),
    ]);
  }

  // ------------------------------------------------------------------ the three reports

  List<_Measure> get _measures => switch (_part) {
        'activity' => [
            if (_session.has('scheduling')) (key: 'appointments', icon: Icons.event_available_outlined, label: 'Appointments', money: false),
            (key: 'visits', icon: Icons.medical_information_outlined, label: 'Visits', money: false),
            if (_session.has('admissions')) (key: 'admitted', icon: Icons.bed_outlined, label: 'Admitted', money: false),
            if (_session.has('emergency')) (key: 'emergency', icon: Icons.emergency_outlined, label: 'Emergency visits', money: false),
            if (_session.has('theatre')) (key: 'operations', icon: Icons.content_cut, label: 'Operations', money: false),
          ],
        'care' => [
            (key: 'prescriptions', icon: Icons.medication_outlined, label: 'Prescriptions', money: false),
            if (_session.has('laboratory')) (key: 'tests_ordered', icon: Icons.science_outlined, label: 'Laboratory tests', money: false),
            (key: 'referrals', icon: Icons.forward_to_inbox_outlined, label: 'Referrals', money: false),
          ],
        _ => [
            (key: 'invoiced_minor', icon: Icons.receipt_long_outlined, label: 'Invoiced', money: true),
            (key: 'collected_minor', icon: Icons.payments_outlined, label: 'Received', money: true),
            (key: 'refunded_minor', icon: Icons.undo, label: 'Paid back', money: true),
          ],
      };

  static String _naira(num n) => formatNaira(n.round());

  List<Widget> _report(Report r) {
    final now = widget.now(), measures = _measures;
    if (measures.isEmpty) return const [];
    final m = measures.firstWhere((x) => x.key == _chosen[_part], orElse: () => measures.first);
    final (main, side) = switch (_part) { 'activity' => _activity(r), 'care' => _care(r), _ => _money(r) };
    return [
      _Dates('${spanName(r.from, r.to, now)}, compared with ${spanName(r.beforeFrom, r.beforeTo, now)}'),
      Figures([
        for (final x in measures)
          _Total(measure: x, now: r.total(x.key), before: r.before(x.key), chosen: x.key == m.key, onTap: () => setState(() => _chosen[_part] = x.key)),
      ], least: 158),
      Sides(
        main: [
          OverTime(key: ValueKey('$_part ${m.key}'), label: m.label, money: m.money, now: now, show: m.money ? _naira : number, points: [for (final s in r.steps) (from: s.from, to: s.to, value: s[m.key])]),
          ...main,
        ],
        side: side,
      ),
    ];
  }

  /// A titled card with bars in it.
  Widget _bars(String title, List<(String, num)> rows, {String none = 'None in this period.', String Function(num)? show, String? under}) =>
      Panel(children: [PanelTitle(title), if (rows.isEmpty) Text(none) else Bars(rows, show: show), if (under != null && rows.isNotEmpty) _Small(under)]);

  (List<Widget>, List<Widget>) _activity(Report r) {
    final beds = r.part('beds'), stays = r.part('admissions'), er = r.part('emergency'), or = r.part('theatre');
    int n(Map<String, dynamic> m, String key) => (m[key] as num? ?? 0).round();
    final triage = r.rows('by_triage', 'triage', (c) => c == 'unknown' ? 'Not triaged' : triageText(c), inside: 'emergency');
    return (
      [
        Pair(
          gap: 20,
          from: 560,
          _bars('How appointments went', r.rows('appointments_by_status', 'status', AppointmentInfo.statusText)),
          _bars('Kinds of visit', r.rows('encounters_by_type', 'type', visitKind)),
        ),
        if (_session.has('emergency') && n(er, 'visits') > 0)
          Pair(gap: 20, from: 560, _bars('How urgent emergencies were', triage), _bars('How emergency visits ended', _ended(r))),
      ],
      [
        if (_session.has('admissions'))
          Panel(children: [
            const PanelTitle('Wards'),
            Amount('Admitted', '${n(stays, 'admitted')}'),
            Amount('Discharged', '${n(stays, 'discharged')}'),
            if (stays['average_length_of_stay_hours'] != null) Amount('Average stay', stayLength(stays['average_length_of_stay_hours'] as num)),
            for (final (word, count) in r.rows('discharges_by_type', 'type', dischargeText, inside: 'admissions')) Amount('  $word', '${count.round()}'),
            if (n(beds, 'total') > 0) ...[
              const Divider(height: 24),
              Amount('Beds in use now', '${r.rows('by_status', 'status', (s) => s, inside: 'beds').where((b) => b.$1 == 'occupied').fold<num>(0, (a, b) => a + b.$2).round()} of ${n(beds, 'total')}'),
              if (beds['occupancy_percent'] != null) ...[
                const SizedBox(height: 6),
                Fraction((beds['occupancy_percent'] as num) / 100),
                _Small('${number(beds['occupancy_percent'] as num)}% of the beds that can be used'),
              ],
            ],
          ]),
        if (_session.has('emergency'))
          Panel(children: [
            const PanelTitle('Emergency department'),
            Amount('Visits', '${n(er, 'visits')}'),
            if (er['average_wait_to_treatment_minutes'] != null) Amount('Average wait for treatment', minutesText(er['average_wait_to_treatment_minutes'] as num)),
          ]),
        if (_session.has('theatre'))
          Panel(children: [
            const PanelTitle('Operating theatre'),
            if (n(or, 'cases') == 0) const Text('No operations in this period.'),
            for (final (word, count) in r.rows('by_status', 'status', operationState, inside: 'theatre')) Amount(word, '${count.round()}'),
            if (or['average_operation_minutes'] != null) Amount('Average length', minutesText(or['average_operation_minutes'] as num)),
          ]),
      ],
    );
  }

  /// Those still in the department have not ended yet: they are one line, however far they are.
  List<(String, num)> _ended(Report r) {
    const open = ['waiting_triage', 'waiting', 'in_treatment'];
    return r.rows('by_outcome', 'status', (s) => open.contains(s) ? 'Still there' : outcomeText(s), inside: 'emergency');
  }

  (List<Widget>, List<Widget>) _care(Report r) {
    final lab = r.part('laboratory');
    final verified = (lab['tests_verified'] as num? ?? 0).round(), late = (lab['verified_after_due_time'] as num? ?? 0).round(), ordered = (lab['tests_ordered'] as num? ?? 0).round();
    return (
      [
        _bars(
          'Most frequent diagnoses',
          [for (final d in r.lines('top_diagnoses')) ('${d['description']} (${d['code']})', d['count'] as num? ?? 0)],
          under: 'Counted by visit: someone who came twice with the same illness is counted twice. Diagnoses without a code are not counted.',
        ),
      ],
      [
        if (_session.has('laboratory')) ...[
          Panel(children: [
            const PanelTitle('Laboratory'),
            Amount('Tests ordered', '$ordered'),
            Amount('Results released', '$verified'),
            if (verified > 0) Amount('Released later than promised', '$late'),
          ]),
          if (ordered > 0) _bars('Tests asked for most', r.rows('top_tests', 'test', (t) => t, inside: 'laboratory')),
        ],
        _bars('Prescriptions', r.rows('prescriptions_by_status', 'status', prescriptionState)),
        _bars('Referrals', r.rows('referrals', 'status', referralState)),
      ],
    );
  }

  (List<Widget>, List<Widget>) _money(Report r) {
    final counter = r.part('pharmacy_counter_sales'), claims = r.lines('claims_by_status');
    int kobo(Map<String, dynamic> m, String key) => (m[key] as num? ?? 0).round();
    return (
      [
        Pair(
          gap: 20,
          from: 560,
          _bars('Invoiced, by kind of service', r.rows('revenue_by_category_minor', 'category', serviceKind, count: 'total_minor'), show: _naira),
          _bars('Received, by way of paying', r.rows('collected_by_method_minor', 'method', methodLabel, count: 'total_minor'), show: _naira, none: 'Nothing was received in this period.'),
        ),
      ],
      [
        Panel(children: [
          const PanelTitle('In all'),
          Amount('Invoices sent', '${kobo(r.part('invoices'), 'issued')}'),
          Amount('Received', _naira(r.amount('collected_minor'))),
          Amount('Paid back', _naira(r.amount('refunded_minor'))),
          const Divider(height: 20),
          Amount('Received after paying back', _naira(r.amount('net_collected_minor')), strong: true),
        ]),
        if (_session.has('insurance'))
          Panel(children: [
            const PanelTitle('Insurance claims made'),
            if (claims.isEmpty) const Text('None in this period.'),
            for (final (i, c) in claims.indexed) ...[
              if (i > 0) const Divider(height: 20),
              Text('${claimState('${c['status']}')}: ${kobo(c, 'count')}', style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
              Amount('Claimed', _naira(kobo(c, 'claimed_minor'))),
              if (const ['adjudicated', 'settled'].contains(c['status'])) Amount('Approved', _naira(kobo(c, 'approved_minor'))),
              if (c['status'] == 'settled') Amount('Paid by the insurer', _naira(kobo(c, 'settled_minor'))),
            ],
          ]),
        if (_session.has('pharmacy'))
          Panel(children: [
            const PanelTitle('Pharmacy counter'),
            Amount('Sales', '${kobo(counter, 'count')}'),
            Amount('Taken', _naira(kobo(counter, 'taken_minor'))),
            if (kobo(counter, 'voided_refunded_minor') > 0) Amount('Given back for cancelled sales', _naira(kobo(counter, 'voided_refunded_minor'))),
          ]),
      ],
    );
  }

  // ------------------------------------------------------------------ the books

  List<Widget> _books(Books b) {
    final now = widget.now(), used = b.ledger.where((l) => l.debit > 0 || l.credit > 0).toList();
    return [
      Sides(
        main: [
          Panel(children: [
            PanelTitle('Trial balance, ${spanName(b.from, b.to, now)}'),
            if (used.isEmpty) const Text('Nothing was entered in the ledger in this period.') else _Trial(lines: used, debit: b.debit, credit: b.credit),
          ]),
        ],
        side: [
          if (b.check != null) _check(b),
          Panel(children: [
            const PanelTitle('Owed by patients today'),
            Amount(b.invoices == 1 ? '1 invoice' : '${b.invoices} invoices', _naira(b.owed), strong: true),
            if (b.owed > 0) ...[const SizedBox(height: 8), Bars(b.ages, show: _naira), const _Small('By the time since the invoice was sent. What an insurer owes is not in here.')],
          ]),
        ],
        sideFirst: true,
      ),
    ];
  }

  Widget _check(Books b) {
    final c = b.check!, waits = Map<String, dynamic>.from(c['unresolved_gateway_payments'] as Map? ?? const {});
    int kobo(String part, String key) => ((c[part] as Map?)?[key] as num? ?? 0).round();
    final wrong = (c['unbalanced_entries'] as List? ?? const []).length, waiting = (waits['count'] as num? ?? 0).round();
    return Panel(children: [
      const PanelTitle('Do the books agree?'),
      if (b.agree)
        const Notice('The ledger agrees with the invoices and the claims.')
      else
        const Notice('The ledger does not agree with the invoices or the claims. Your administrator should look into it.', icon: Icons.error_outline, tone: SaloraColors.red),
      for (final (word, part, other) in const [('Owed by patients', 'patient_receivables', 'invoices_minor'), ('Owed by insurers', 'insurer_receivables', 'claims_minor')])
        if ((c[part] as Map?)?['matches'] == false) ...[
          Amount('$word, in the ledger', _naira(kobo(part, 'ledger_minor'))),
          Amount('$word, ${part == 'patient_receivables' ? 'on the invoices' : 'on the claims'}', _naira(kobo(part, other))),
        ],
      if (wrong > 0) Amount('Entries that do not balance', '$wrong'),
      if (waiting > 0)
        Notice('${waiting == 1 ? 'One online payment' : '$waiting online payments'} of ${_naira((waits['amount_minor'] as num? ?? 0))} could not be matched and is not in the books yet.', icon: Icons.schedule, tone: SaloraColors.amber),
    ]);
  }
}

/// "31 hours", and days once there are more than two.
String stayLength(num hours) => hours < 48 ? '${hours.round()} hours' : '${number(num.parse((hours / 24).toStringAsFixed(1)))} days';

String minutesText(num minutes) {
  final m = minutes.round();
  return m < 60 ? '$m min' : '${m ~/ 60} h${m % 60 == 0 ? '' : ' ${m % 60} min'}';
}

class _Dates extends StatelessWidget {
  const _Dates(this.text);

  final String text;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(bottom: 12),
        child: Semantics(header: true, child: Text(text, style: Theme.of(context).textTheme.titleSmall?.copyWith(color: SaloraColors.text, fontWeight: FontWeight.w600))),
      );
}

class _Small extends StatelessWidget {
  const _Small(this.text);

  final String text;

  @override
  Widget build(BuildContext context) => Padding(padding: const EdgeInsets.only(top: 8), child: Text(text, style: Theme.of(context).textTheme.bodySmall?.copyWith(color: SaloraColors.muted)));
}

/// A number of this period and how it differs from the one before. More is not said to be better or worse: more emergencies are neither.
class _Total extends StatelessWidget {
  const _Total({required this.measure, required this.now, required this.before, required this.chosen, required this.onTap});

  final _Measure measure;
  final num now, before;
  final bool chosen;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final style = Theme.of(context).textTheme, change = now - before;
    String say(num n) => measure.money ? formatNaira(n.round()) : number(n);
    final (icon, note) = change == 0 ? (Icons.trending_flat, before == 0 ? 'None before either' : 'The same as before') : (change > 0 ? Icons.arrow_upward : Icons.arrow_downward, '${say(change.abs())} ${change > 0 ? 'more' : 'less'} than before');
    return Card(
      margin: EdgeInsets.zero,
      clipBehavior: Clip.antiAlias,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(SaloraRadius.card), side: BorderSide(color: chosen ? SaloraColors.brand : Colors.transparent, width: 2)),
      child: MergeSemantics(
        child: Semantics(
          button: true,
          selected: chosen,
          child: InkWell(
            onTap: onTap,
            child: Padding(
              padding: const EdgeInsets.all(14),
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Icon(measure.icon, size: 20, color: chosen ? SaloraColors.brandStrong : SaloraColors.muted),
                  const SizedBox(width: 8),
                  Expanded(child: Text(measure.label, style: style.bodyMedium?.copyWith(color: chosen ? SaloraColors.brandStrong : SaloraColors.muted, fontWeight: FontWeight.w600))),
                ]),
                const SizedBox(height: 6),
                FittedBox(fit: BoxFit.scaleDown, child: Text(say(now), style: style.headlineSmall?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700))),
                const SizedBox(height: 2),
                Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Padding(padding: const EdgeInsets.only(top: 2, right: 4), child: Icon(icon, size: 15, color: SaloraColors.muted)),
                  Expanded(child: Text(note, style: style.bodySmall?.copyWith(color: SaloraColors.text))),
                ]),
              ]),
            ),
          ),
        ),
      ),
    );
  }
}

/// The accounts with what was entered on each side. On a narrow screen the amounts go under the name.
class _Trial extends StatelessWidget {
  const _Trial({required this.lines, required this.debit, required this.credit});

  final List<LedgerLine> lines;
  final int debit, credit;

  static String _side(int kobo) => kobo == 0 ? '–' : formatNaira(kobo);

  @override
  Widget build(BuildContext context) => LayoutBuilder(builder: (context, box) {
        const strong = TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w700);
        if (box.maxWidth < 520 || largeText(context)) {
          return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            for (final l in lines) ...[
              Text('${l.code} ${l.name}', style: strong),
              if (l.debit > 0) Amount('Debit', formatNaira(l.debit)),
              if (l.credit > 0) Amount('Credit', formatNaira(l.credit)),
              const Divider(height: 20),
            ],
            const Text('In all', style: strong),
            Amount('Debit', formatNaira(debit), strong: true),
            Amount('Credit', formatNaira(credit), strong: true),
          ]);
        }
        final head = Theme.of(context).textTheme.labelMedium?.copyWith(color: SaloraColors.muted, fontWeight: FontWeight.w600);
        const figures = TextStyle(color: SaloraColors.ink, fontFeatures: [FontFeature.tabularFigures()]);
        TableRow row(String code, String name, String debit, String credit, {TextStyle? words, TextStyle? amounts}) => TableRow(
              decoration: const BoxDecoration(border: Border(bottom: BorderSide(color: SaloraColors.line))),
              children: [
                for (final (text, right) in [(code, false), (name, false), (debit, true), (credit, true)])
                  Padding(
                    padding: EdgeInsets.fromLTRB(right ? 16 : 0, 10, 0, 10),
                    child: Text(text, textAlign: right ? TextAlign.right : TextAlign.left, style: right ? amounts ?? words : words),
                  ),
              ],
            );
        return Table(columnWidths: const {0: FixedColumnWidth(64), 1: FlexColumnWidth(), 2: IntrinsicColumnWidth(), 3: IntrinsicColumnWidth()}, defaultVerticalAlignment: TableCellVerticalAlignment.middle, children: [
          row('Account', 'Name', 'Debit', 'Credit', words: head),
          for (final l in lines) row(l.code, l.name, _side(l.debit), _side(l.credit), amounts: figures),
          row('', 'In all', formatNaira(debit), formatNaira(credit), words: strong, amounts: strong.copyWith(fontFeatures: const [FontFeature.tabularFigures()])),
        ]);
      });
}

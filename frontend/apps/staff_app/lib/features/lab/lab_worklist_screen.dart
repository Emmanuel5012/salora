import 'dart:async';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../vitals/vitals_screen.dart' show stamp;
import 'lab_qc_screen.dart';
import 'lab_repository.dart';
import 'lab_request_screen.dart';
import 'lab_screens.dart' show labPriorityPill, labStatusPill;

/// How long something has been waiting, in the largest unit that says it.
String waited(DateTime since, DateTime now) {
  final d = now.difference(since);
  if (d.inMinutes < 1) return 'just now';
  if (d.inMinutes < 60) return 'waiting ${d.inMinutes} min';
  if (d.inHours < 24) return 'waiting ${d.inHours} h${d.inMinutes % 60 == 0 ? '' : ' ${d.inMinutes % 60} min'}';
  return 'waiting ${d.inDays} ${d.inDays == 1 ? 'day' : 'days'}';
}

Pill _step(String step) => Pill(labStepText(step), SaloraColors.info, icon: switch (step) { 'collect' => Icons.vaccines_outlined, 'receive' => Icons.move_to_inbox_outlined, 'enter' => Icons.edit_note, _ => Icons.fact_check_outlined });

/// Everything the laboratory still has to do, for every patient: the most urgent first, then the longest waiting. Each request says what it waits for.
class LabWorklistScreen extends StatefulWidget {
  const LabWorklistScreen({super.key, this.repository, this.lookEvery = const Duration(minutes: 1), this.now = DateTime.now});

  final LabRepository? repository;

  /// How often to look for new work. The list on screen never moves by itself: a line says that there is something new.
  final Duration? lookEvery;
  final DateTime Function() now;

  @override
  State<LabWorklistScreen> createState() => _LabWorklistScreenState();
}

typedef _Page = ({List<LabRequestSummary> rows, String? next, Map<String, int> counts});

class _LabWorklistScreenState extends State<LabWorklistScreen> {
  final _find = TextEditingController();
  Timer? _timer;
  late String _show;

  /// The number being looked for, or null while the list shows a step of the work.
  String? _finding;
  List<LabRequestSummary>? _rows;
  Map<String, int> _counts = const {};
  String? _next, _error;
  _Page? _newer;
  bool _more = false;
  int _loadId = 0;

  LabRepository get _repo => widget.repository ?? LabRepository(context.read<Session>().api);

  /// The parts of the work this person does. Someone who only takes samples starts with those.
  static List<(String, String)> _steps(Session s) {
    final bench = const ['lab-samples.manage', 'lab-results.enter', 'lab-results.verify'].any(s.can);
    return [
      if (bench) ('open', 'All open'),
      if (s.can('lab-samples.collect')) ('collect', 'To collect'),
      if (s.can('lab-samples.manage')) ('receive', 'To receive'),
      if (s.can('lab-results.enter')) ('enter', 'To enter'),
      if (s.can('lab-results.verify')) ('verify', 'To verify'),
      if (!bench) ('open', 'All open'),
      ('overdue', 'Overdue'),
    ];
  }

  @override
  void initState() {
    super.initState();
    _show = _steps(context.read<Session>()).first.$1;
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
    if (widget.lookEvery != null) _timer = Timer.periodic(widget.lookEvery!, (_) => _look());
  }

  @override
  void dispose() {
    _timer?.cancel();
    _find.dispose();
    super.dispose();
  }

  Future<_Page> _ask({String? page}) => _finding != null ? _repo.worklist(find: _finding, page: page) : _repo.worklist(needs: _show == 'overdue' ? null : _show, overdue: _show == 'overdue', page: page, counts: page == null);

  void _take(_Page p) {
    _rows = p.rows;
    _next = p.next;
    if (p.counts.isNotEmpty) _counts = p.counts;
    _newer = null;
    _error = null;
  }

  Future<void> _load({bool keep = false}) async {
    final mine = ++_loadId;
    setState(() {
      _error = null;
      _newer = null;
      if (!keep) _rows = null;
    });
    try {
      final p = await _ask();
      if (!mounted || mine != _loadId) return;
      setState(() => _take(p));
      // A barcode scanner types the number and presses Enter: one answer is opened straight away.
      if (_finding != null && p.rows.length == 1) await _open(p.rows.first);
    } catch (e) {
      if (mounted && mine == _loadId) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _loadMore() async {
    final mine = _loadId;
    setState(() => _more = true);
    try {
      final p = await _ask(page: _next);
      if (mounted && mine == _loadId) {
        setState(() {
          _rows = [...?_rows, ...p.rows];
          _next = p.next;
        });
      }
    } catch (e) {
      if (mounted && mine == _loadId) setState(() => _error = friendlyError(e));
    } finally {
      if (mounted) setState(() => _more = false);
    }
  }

  /// Rows that move while someone reaches for one lead to the wrong patient, so a change is announced and the list waits to be asked.
  Future<void> _look() async {
    if (_finding != null || _rows == null || !mounted || !(ModalRoute.of(context)?.isCurrent ?? true)) return;
    final mine = _loadId;
    try {
      final p = await _ask();
      if (!mounted || mine != _loadId) return;
      String sign(Iterable<LabRequestSummary> rows) => [for (final r in rows) '${r.id}${r.needs}${r.overdue}'].join();
      final same = sign(p.rows) == sign(_rows!.take(p.rows.length)) && (p.next != null || p.rows.length == _rows!.length) && '${p.counts}' == '$_counts';
      setState(() => _newer = same ? null : p);
    } catch (_) {
      // Nobody asked for this look; the next one, or a refresh, will say what is wrong.
    }
  }

  Future<void> _open(LabRequestSummary r) async {
    await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => LabRequestScreen(requestId: r.id, repository: widget.repository)));
    if (!mounted) return;
    if (_finding != null) {
      _find.clear();
      _finding = null;
    }
    await _load(keep: true);
  }

  void _search(String words) {
    final w = words.trim();
    if (w.isEmpty && _finding == null) return;
    _finding = w.isEmpty ? null : w;
    _load();
  }

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    final rows = _rows;
    return Scaffold(
      appBar: AppBar(title: const Text('Laboratory'), actions: [
        if (session.can('lab-qc.manage'))
          Desk.of(context)
              ? TextButton.icon(icon: const Icon(Icons.rule), label: const Text('Quality control'), onPressed: _quality)
              : IconButton(tooltip: 'Quality control', icon: const Icon(Icons.rule), onPressed: _quality),
        IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: () => _load(keep: true)),
        const SizedBox(width: 12),
      ]),
      body: ScreenList(wide: true, onRefresh: () => _load(keep: true), children: [
        Align(
          alignment: Alignment.centerLeft,
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 440),
            child: TextField(
              controller: _find,
              textInputAction: TextInputAction.search,
              autocorrect: false,
              decoration: InputDecoration(
                labelText: 'Request or tube number',
                hintText: 'Type it or scan the tube',
                prefixIcon: const Icon(Icons.search),
                suffixIcon: _finding == null
                    ? null
                    : IconButton(
                        tooltip: 'Clear',
                        icon: const Icon(Icons.close),
                        onPressed: () {
                          _find.clear();
                          _search('');
                        }),
              ),
              onSubmitted: _search,
            ),
          ),
        ),
        const SizedBox(height: 12),
        Choices(
          options: [for (final (step, words) in _steps(session)) (step, _counts[step] == null ? words : '$words (${_counts[step]})')],
          value: _finding == null ? _show : null,
          onChanged: (v) {
            _find.clear();
            _finding = null;
            _show = v;
            _load();
          },
        ),
        if (_newer != null)
          Padding(
            padding: const EdgeInsets.only(bottom: 12),
            child: Semantics(liveRegion: true, child: OutlinedButton.icon(icon: const Icon(Icons.update), label: const Text('The work has changed. Show the new list'), onPressed: () => setState(() => _take(_newer!)))),
          ),
        if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
        if (rows == null && _error == null) const Placeholders(),
        if (rows != null && rows.isEmpty)
          _finding != null
              ? Empty(icon: Icons.search_off, title: 'Nothing has the number "$_finding".', text: 'Check it against the tube or the request form.')
              : Empty(icon: Icons.science_outlined, title: switch (_show) {
                  'collect' => 'No samples are waiting to be collected.',
                  'receive' => 'No samples are on their way.',
                  'enter' => 'No results are waiting to be entered.',
                  'verify' => 'No results are waiting to be verified.',
                  'overdue' => 'Nothing is overdue.',
                  _ => 'No laboratory requests are open.',
                }),
        Rows(titleHead: 'Patient and tests', stateHead: 'Waiting for', children: [
          for (final r in rows ?? const <LabRequestSummary>[])
            RowCard(
              edge: r.priority == 'stat' ? SaloraColors.red : r.priority == 'urgent' ? SaloraColors.amber : null,
              title: r.patientName ?? r.number ?? 'Request',
              text: [
                if (r.tests.isNotEmpty) r.tests.join(', '),
                [if (r.mrn != null) r.mrn!, if (r.patientName != null && r.number != null) r.number!, if (r.createdAt != null) r.needs.isEmpty ? stamp(r.createdAt!) : waited(r.createdAt!, widget.now())].join(' · '),
              ].join('\n'),
              pills: [
                if (r.priority != 'routine') labPriorityPill(r.priority),
                if (r.overdue) const Pill('Overdue', SaloraColors.red, icon: Icons.alarm),
                if (r.needs.isEmpty) labStatusPill(r.status),
                for (final s in r.needs) _step(s),
              ],
              onTap: () => _open(r),
            ),
        ]),
        if (_next != null && rows != null) Center(child: Padding(padding: const EdgeInsets.only(top: 4), child: OutlinedButton(onPressed: _more ? null : _loadMore, child: Text(_more ? 'Loading…' : 'Show more')))),
      ]),
    );
  }

  Future<void> _quality() async {
    await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => LabQcScreen(repository: widget.repository)));
    if (mounted) await _load(keep: true);
  }
}

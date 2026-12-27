import 'dart:async';

import 'package:flutter/material.dart';
import 'package:salora_core/ui.dart';

import 'parts.dart';

typedef WorkPage<T> = ({List<T> rows, String? next, Map<String, int> counts});

/// A department's work, one step at a time: the choices on top say how much waits at each step, and more is loaded when it is asked for.
///
/// It looks for new work by itself, but the list on screen never moves on its own. Rows that move while someone reaches for one lead to the wrong
/// patient, so a line says that something changed and waits to be pressed.
class WorkList<T> extends StatefulWidget {
  const WorkList({super.key, required this.steps, required this.ask, required this.sign, required this.rows, required this.empty, this.first, this.lookEvery = const Duration(minutes: 1), this.above = const [], this.underButton = false});

  /// What can be chosen: the word for the server and the words on the screen.
  final List<(String, String)> steps;

  /// The step to begin with. Without it, the first.
  final String? first;
  final Future<WorkPage<T>> Function(String step, {String? page}) ask;

  /// What makes a row different from how it was, to notice a change.
  final String Function(T row) sign;
  final Widget Function(List<T> rows, Future<void> Function() reload) rows;
  final Widget Function(String step) empty;
  final Duration? lookEvery;
  final List<Widget> above;

  /// Leaves room for the round button of the page on a phone.
  final bool underButton;

  @override
  State<WorkList<T>> createState() => WorkListState<T>();
}

class WorkListState<T> extends State<WorkList<T>> {
  Timer? _timer;
  late String _step = widget.first ?? widget.steps.first.$1;
  List<T>? _rows;
  Map<String, int> _counts = const {};
  String? _next, _error;
  WorkPage<T>? _newer;
  bool _more = false;
  int _loadId = 0;

  @override
  void initState() {
    super.initState();
    _load();
    if (widget.lookEvery != null) _timer = Timer.periodic(widget.lookEvery!, (_) => _look());
  }

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }

  void _take(WorkPage<T> p) {
    _rows = p.rows;
    _next = p.next;
    if (p.counts.isNotEmpty) _counts = p.counts;
    _newer = null;
    _error = null;
  }

  /// Asks again and keeps what is on the screen until the answer is there.
  Future<void> refresh() {
    setState(() => _error = null);
    return _load();
  }

  Future<void> _load() async {
    final mine = ++_loadId;
    try {
      final p = await widget.ask(_step);
      if (mounted && mine == _loadId) setState(() => _take(p));
    } catch (e) {
      if (mounted && mine == _loadId) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _loadMore() async {
    final mine = _loadId;
    setState(() => _more = true);
    try {
      final p = await widget.ask(_step, page: _next);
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

  Future<void> _look() async {
    if (_rows == null || !mounted || !(ModalRoute.of(context)?.isCurrent ?? true)) return;
    final mine = _loadId;
    try {
      final p = await widget.ask(_step);
      if (!mounted || mine != _loadId) return;
      String all(Iterable<T> rows) => rows.map(widget.sign).join('|');
      final same = all(p.rows) == all(_rows!.take(p.rows.length)) && (p.next != null || p.rows.length == _rows!.length) && (p.counts.isEmpty || '${p.counts}' == '$_counts');
      setState(() => _newer = same ? null : p);
    } catch (_) {
      // Nobody asked for this look; the next one, or a refresh, will say what is wrong.
    }
  }

  @override
  Widget build(BuildContext context) {
    final rows = _rows;
    return ScreenList(wide: true, underButton: widget.underButton, onRefresh: refresh, children: [
      ...widget.above,
      if (widget.steps.length > 1)
        Choices(
          options: [for (final (step, words) in widget.steps) (step, _counts[step] == null ? words : '$words (${_counts[step]})')],
          value: _step,
          onChanged: (v) {
            setState(() {
              _step = v;
              _rows = null;
              _next = _error = null;
              _newer = null;
            });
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
      if (rows != null && rows.isEmpty) widget.empty(_step),
      if (rows != null && rows.isNotEmpty) widget.rows(rows, refresh),
      if (_next != null && rows != null) Center(child: Padding(padding: const EdgeInsets.only(top: 4), child: OutlinedButton(onPressed: _more ? null : _loadMore, child: Text(_more ? 'Loading…' : 'Show more')))),
    ]);
  }
}

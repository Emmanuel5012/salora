import 'dart:math' as math;

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import 'report_repository.dart';

typedef Point = ({DateTime from, DateTime to, num value});

/// One number over the days of a period, a column for each step. What a column stands for is written above the chart: for the one under the pointer or
/// the finger, or the one chosen with the arrow keys. The same numbers can be read as a table.
class OverTime extends StatefulWidget {
  const OverTime({super.key, required this.label, required this.points, required this.show, required this.now, this.money = false});

  final String label;
  final List<Point> points;
  final String Function(num) show;
  final DateTime now;

  /// The values are kobo: the scale beside the chart is then in naira.
  final bool money;

  @override
  State<OverTime> createState() => _OverTimeState();
}

class _OverTimeState extends State<OverTime> {
  bool _table = false, _focused = false;
  int? _at;

  @override
  void didUpdateWidget(OverTime old) {
    super.didUpdateWidget(old);
    if (old.points.length != widget.points.length || old.label != widget.label) _at = null;
  }

  String get _step {
    final p = widget.points;
    if (p.every((x) => x.from == x.to)) return 'day by day';
    // The first and the last step may be cut short by the period, so the longest one tells.
    return p.any((x) => x.to.difference(x.from).inDays > 7) ? 'month by month' : 'week by week';
  }

  String _when(Point p) => _step == 'month by month' && p.from.day == 1 && p.to.day == DateTime(p.to.year, p.to.month + 1, 0).day
      ? '${monthName(p.from)}${p.from.year == widget.now.year ? '' : ' ${p.from.year}'}'
      : spanName(p.from, p.to, widget.now);

  KeyEventResult _key(FocusNode node, KeyEvent e) {
    if (e is KeyUpEvent || widget.points.isEmpty) return KeyEventResult.ignored;
    final last = widget.points.length - 1;
    final at = switch (e.logicalKey) {
      LogicalKeyboardKey.arrowLeft => _at == null ? last : math.max(0, _at! - 1),
      LogicalKeyboardKey.arrowRight => _at == null ? 0 : math.min(last, _at! + 1),
      LogicalKeyboardKey.home => 0,
      LogicalKeyboardKey.end => last,
      _ => null,
    };
    if (at == null) return KeyEventResult.ignored;
    setState(() => _at = at);
    return KeyEventResult.handled;
  }

  @override
  Widget build(BuildContext context) {
    final points = widget.points, style = Theme.of(context).textTheme;
    final most = points.fold<num>(0, (m, p) => p.value > m ? p.value : m);
    final top = points.where((p) => p.value == most).toList();
    final at = _at == null || _at! >= points.length ? null : points[_at!];
    final says = at != null
        ? '${_when(at)}: ${widget.show(at.value)}'
        : most == 0
            ? 'None in this period'
            : 'Most: ${widget.show(most)}, ${_when(top.last)}${top.length > 1 ? ' and ${top.length - 1} more ${top.length == 2 ? 'time' : 'times'}' : ''}';
    return Panel(children: [
      Wrap(alignment: WrapAlignment.spaceBetween, crossAxisAlignment: WrapCrossAlignment.center, spacing: 12, children: [
        PanelTitle('${widget.label}, ${_step == 'day by day' && points.length == 1 ? 'that day' : _step}'),
        if (most > 0) TextButton(onPressed: () => setState(() => _table = !_table), child: Text(_table ? 'Show as a chart' : 'Show as a table')),
      ]),
      if (_table && most > 0)
        ConstrainedBox(
          constraints: const BoxConstraints(maxWidth: 460),
          child: Column(children: [for (final p in points) Amount(_when(p), widget.show(p.value))]),
        )
      else ...[
        // Its place and height never change, so nothing moves while the pointer runs along the columns.
        Semantics(
          liveRegion: _focused,
          child: Text(says, style: style.bodyMedium?.copyWith(color: at == null ? SaloraColors.text : SaloraColors.ink, fontWeight: at == null ? FontWeight.w400 : FontWeight.w700)),
        ),
        const SizedBox(height: 10),
        LayoutBuilder(builder: (context, box) {
          final scale = MediaQuery.textScalerOf(context).clamp(maxScaleFactor: 1.5);
          final chart = _Columns(points: points, at: _at, money: widget.money, scale: scale, monthly: _step == 'month by month', style: style.labelMedium ?? const TextStyle(fontSize: 12));
          void pick(Offset o) {
            final i = chart.columnAt(o.dx, box.maxWidth);
            if (i != _at) setState(() => _at = i);
          }

          return Semantics(
            label: '${widget.label}, $_step. $says. “Show as a table” has every number.',
            excludeSemantics: true,
            child: Focus(
              canRequestFocus: most > 0,
              onKeyEvent: _key,
              onFocusChange: (f) => setState(() {
                _focused = f;
                if (!f) _at = null;
              }),
              child: MouseRegion(
                onHover: (e) => pick(e.localPosition),
                onExit: (_) => setState(() => _at = null),
                child: GestureDetector(
                  behavior: HitTestBehavior.opaque,
                  onTapDown: (d) => pick(d.localPosition),
                  onHorizontalDragUpdate: (d) => pick(d.localPosition),
                  child: DecoratedBox(
                    decoration: BoxDecoration(borderRadius: BorderRadius.circular(8), border: Border.all(color: _focused ? SaloraColors.brand : Colors.transparent, width: 2)),
                    child: CustomPaint(size: Size(box.maxWidth, scale.scale(190)), painter: chart),
                  ),
                ),
              ),
            ),
          );
        }),
      ],
    ]);
  }
}

/// The next round number (1, 2, 5, 10, 20, …) that [steps] of reach [most].
num roundStep(num most, int steps) {
  final need = most / steps;
  if (need <= 1) return 1;
  var size = 1;
  while (size * 10 <= need) {
    size *= 10;
  }
  return size * [1, 2, 5, 10].firstWhere((m) => need <= size * m);
}

/// "8,000", but "20K" and "1.5M" on a scale that goes that far.
String scaleText(num n, num top) {
  String tidy(num x) => x == x.roundToDouble() ? '${x.round()}' : x.toStringAsFixed(1);
  if (top >= 1000000) return n == 0 ? '0' : '${tidy(n / 1000000)}M';
  if (top >= 10000) return n == 0 ? '0' : '${tidy(n / 1000)}K';
  return tidy(n).replaceAllMapped(RegExp(r'\B(?=(\d{3})+(?!\d))'), (_) => ',');
}

class _Columns extends CustomPainter {
  _Columns({required this.points, required this.at, required this.money, required this.scale, required this.monthly, required this.style}) {
    final most = points.fold<num>(0, (m, p) => p.value > m ? p.value : m) / (money ? 100 : 1);
    _step = roundStep(most, 4);
    _lines = math.max(1, (most / _step).ceil());
    _left = [for (var i = 0; i <= _lines; i++) _words(_scaleText(i)).width].reduce(math.max) + 10;
  }

  final List<Point> points;
  final int? at;
  final bool money, monthly;
  final TextScaler scale;
  final TextStyle style;
  late final num _step;
  late final int _lines;
  late final double _left;

  String _scaleText(int i) => '${money && i > 0 ? '₦' : ''}${scaleText(_step * i, _step * _lines)}';

  TextPainter _words(String t) => TextPainter(text: TextSpan(text: t, style: style.copyWith(color: SaloraColors.muted)), textDirection: TextDirection.ltr, textScaler: scale)..layout();

  int? columnAt(double x, double width) => x < _left || points.isEmpty ? null : ((x - _left) / ((width - _left) / points.length)).floor().clamp(0, points.length - 1);

  @override
  void paint(Canvas canvas, Size size) {
    final below = scale.scale(24), above = scale.scale(8), base = size.height - below, high = base - above;
    final line = Paint()..color = SaloraColors.line;
    for (var i = 0; i <= _lines; i++) {
      final y = base - high * i / _lines, t = _words(_scaleText(i));
      canvas.drawRect(Rect.fromLTRB(_left, y.roundToDouble(), size.width, y.roundToDouble() + 1), line);
      t.paint(canvas, Offset(_left - 10 - t.width, y - t.height / 2));
    }
    if (points.isEmpty) return;
    final slot = (size.width - _left) / points.length, wide = math.min(24.0, math.max(2.0, slot - 2));
    for (final (i, p) in points.indexed) {
      final x = _left + slot * i;
      if (i == at) canvas.drawRect(Rect.fromLTRB(x, above, x + slot, base), Paint()..color = SaloraColors.brandSoft);
      if (p.value <= 0) continue;
      final h = high * (p.value / (money ? 100 : 1)) / (_step * _lines), r = Radius.circular(math.min(4, wide / 2));
      canvas.drawRRect(RRect.fromRectAndCorners(Rect.fromLTWH(x + (slot - wide) / 2, base - h, wide, h), topLeft: r, topRight: r), Paint()..color = i == at ? SaloraColors.brandPress : SaloraColors.brand);
    }
    // As many dates as fit, always starting with the first.
    final names = [for (final p in points) _words(monthly ? monthName(p.from) : '${p.from.day} ${monthName(p.from)}')];
    final every = math.max(1, ((names.fold<double>(0, (m, t) => math.max(m, t.width)) + 14) / slot).ceil());
    for (var i = 0; i < points.length; i += every) {
      final x = _left + slot * (i + 0.5) - names[i].width / 2;
      names[i].paint(canvas, Offset(x.clamp(0, math.max(0, size.width - names[i].width)).toDouble(), base + 6));
    }
  }

  @override
  bool shouldRepaint(_Columns old) => old.points != points || old.at != at || old.scale != scale || old.money != money;
}

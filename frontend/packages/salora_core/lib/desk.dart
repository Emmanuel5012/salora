import 'package:flutter/material.dart';

import 'parts.dart';
import 'theme.dart';

/// Says that the app is laid out for a computer: a menu at the side, lists with lined-up columns, buttons at the top of the page.
/// Only the staff app's workspace turns it on. Without it (every phone, and the patient app) nothing here changes how a screen looks.
class Desk extends InheritedWidget {
  const Desk({super.key, required this.on, required super.child});

  final bool on;

  static bool of(BuildContext context) => context.dependOnInheritedWidgetOfExactType<Desk>()?.on ?? false;

  @override
  bool updateShouldNotify(Desk oldWidget) => on != oldWidget.on;
}

/// How long things take to move. Clinical content does not move at all; these are for menus, panels and pages.
abstract final class SaloraMotion {
  static const quick = Duration(milliseconds: 160);
  static const steady = Duration(milliseconds: 280);

  /// No time at all for someone who has asked their device for less movement.
  static Duration of(BuildContext context, Duration d) => MediaQuery.maybeDisableAnimationsOf(context) ?? false ? Duration.zero : d;
}

/// Changing page in the workspace is a short fade: nothing slides or grows across a patient's record.
class FadePages extends PageTransitionsBuilder {
  const FadePages();

  @override
  Widget buildTransitions<T>(PageRoute<T> route, BuildContext context, Animation<double> animation, Animation<double> secondary, Widget child) =>
      MediaQuery.maybeDisableAnimationsOf(context) ?? false ? child : FadeTransition(opacity: CurvedAnimation(parent: animation, curve: const Interval(0, 0.55, curve: Curves.easeOut)), child: child);
}

/// The one main action of a screen: a round button within reach of the thumb on a phone, an ordinary button at the top of the page on a computer.
class WorkScreen extends StatelessWidget {
  const WorkScreen({super.key, required this.title, required this.body, this.actions = const [], this.icon, this.label, this.onPressed});

  final String title;
  final Widget body;
  final List<Widget> actions;
  final IconData? icon;
  final String? label;

  /// Null when this person may not do it: then no button is shown.
  final VoidCallback? onPressed;

  @override
  Widget build(BuildContext context) {
    final desk = Desk.of(context);
    final main = onPressed != null && label != null;
    return Scaffold(
      appBar: AppBar(title: Text(title), actions: [
        ...actions,
        if (main && desk) Padding(padding: const EdgeInsets.only(left: 12, right: 28), child: FilledButton.icon(onPressed: onPressed, icon: Icon(icon), label: Text(label!))),
      ]),
      floatingActionButton: main && !desk ? FloatingActionButton.extended(onPressed: onPressed, icon: Icon(icon), label: Text(label!)) : null,
      body: body,
    );
  }
}

/// What someone reads or does ([main]) with what belongs beside it ([side]). On a phone the side simply follows.
class Sides extends StatelessWidget {
  const Sides({super.key, required this.main, required this.side, this.sideFirst = false});

  final List<Widget> main, side;

  /// On a phone, show the side part first.
  final bool sideFirst;

  @override
  Widget build(BuildContext context) => LayoutBuilder(builder: (context, box) {
        if (side.isEmpty || main.isEmpty || !Desk.of(context) || box.maxWidth < 820 || largeText(context)) {
          return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: sideFirst ? [...side, ...main] : [...main, ...side]);
        }
        return Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Expanded(flex: 8, child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: main)),
          const SizedBox(width: 20),
          Expanded(flex: 5, child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: side)),
        ]);
      });
}

/// A list of [RowCard]s. On a phone they are cards, one under the other. On a computer they become one table with lined-up columns, so a long list
/// can be read down a column.
class Rows extends StatelessWidget {
  const Rows({super.key, required this.children, this.leadingHead = '', this.titleHead = '', this.stateHead = '', this.trailingHead = ''});

  final List<RowCard> children;
  final String leadingHead, titleHead, stateHead, trailingHead;

  @override
  Widget build(BuildContext context) => LayoutBuilder(builder: (context, box) {
        if (children.isEmpty) return const SizedBox();
        if (!Desk.of(context) || box.maxWidth < 640 || largeText(context)) return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: children);
        final columns = RowColumns(
          leading: children.any((c) => c.leading != null),
          state: children.any((c) => c.pills.isNotEmpty),
          trailing: children.any((c) => c.trailing != null),
          // Three buttons fit beside each other when the table is wide enough for them.
          actions: switch (children.fold(0, (most, c) => c.actions.length > most ? c.actions.length : most)) { 0 => 0.0, 1 => 200.0, 2 => 260.0, _ => box.maxWidth < 900 ? 220.0 : 310.0 },
          opens: children.any((c) => c.onTap != null),
        );
        final style = Theme.of(context).textTheme.labelMedium?.copyWith(color: SaloraColors.muted, fontWeight: FontWeight.w600);
        final heads = titleHead.isEmpty && stateHead.isEmpty
            ? null
            : Semantics(
                header: true,
                child: Container(
                  color: SaloraColors.page,
                  padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 10),
                  child: columns.line(leading: Text(leadingHead, style: style), title: Text(titleHead, style: style), state: Text(stateHead, style: style), trailing: Text(trailingHead, style: style)),
                ),
              );
        return Card(
          margin: const EdgeInsets.only(bottom: 16),
          clipBehavior: Clip.antiAlias,
          child: RowTable(
            columns: columns,
            child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
              if (heads != null) heads,
              for (final (i, c) in children.indexed) ...[if (i > 0 || heads != null) const Divider(height: 1), c],
            ]),
          ),
        );
      });
}

/// Which columns a table has. Every row leaves the same room for them, so they line up.
class RowColumns {
  const RowColumns({required this.leading, required this.state, required this.trailing, required this.actions, required this.opens});

  final bool leading, state, trailing, opens;

  /// How wide the column with buttons is; 0 is none.
  final double actions;

  Widget line({Widget? leading, required Widget title, Widget? state, Widget? trailing, Widget? actions, bool arrow = false}) => Row(children: [
        if (this.leading) SizedBox(width: 72, child: Align(alignment: Alignment.centerLeft, child: leading)),
        Expanded(flex: 5, child: title),
        if (this.state) ...[const SizedBox(width: 16), Expanded(flex: 4, child: Align(alignment: Alignment.centerLeft, child: state))],
        if (this.trailing) ...[const SizedBox(width: 16), SizedBox(width: 130, child: Align(alignment: Alignment.centerRight, child: trailing))],
        if (this.actions > 0) ...[const SizedBox(width: 16), SizedBox(width: this.actions, child: actions)],
        if (opens) SizedBox(width: 32, child: arrow ? const Align(alignment: Alignment.centerRight, child: Icon(Icons.chevron_right, color: SaloraColors.muted)) : null),
      ]);
}

/// Tells the [RowCard]s inside it to draw themselves as lines of one table.
class RowTable extends InheritedWidget {
  const RowTable({super.key, required this.columns, required super.child});

  final RowColumns columns;

  static RowColumns? of(BuildContext context) => context.dependOnInheritedWidgetOfExactType<RowTable>()?.columns;

  @override
  bool updateShouldNotify(RowTable oldWidget) => columns != oldWidget.columns;
}

/// How much of each thing there is: one bar each, longest first as given, with its number written beside it so nothing has to be read off a scale.
class Bars extends StatelessWidget {
  const Bars(this.rows, {super.key, this.show});

  final List<(String, num)> rows;

  /// How a number is written, for example as an amount of money.
  final String Function(num)? show;

  @override
  Widget build(BuildContext context) {
    final most = rows.fold<num>(0, (m, r) => r.$2 > m ? r.$2 : m);
    final style = Theme.of(context).textTheme.bodyMedium;
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      for (final (label, value) in rows)
        Padding(
          padding: const EdgeInsets.symmetric(vertical: 6),
          child: MergeSemantics(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Row(children: [
                Expanded(child: Text(label, style: style?.copyWith(color: SaloraColors.text))),
                const SizedBox(width: 12),
                Text(show?.call(value) ?? '$value', style: style?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
              ]),
              const SizedBox(height: 5),
              Fraction(most == 0 ? 0 : value / most),
            ]),
          ),
        ),
    ]);
  }
}

/// A bar filled up to [part] of its length (0 to 1). Always shown next to the numbers it stands for.
class Fraction extends StatelessWidget {
  const Fraction(this.part, {super.key, this.tone = SaloraColors.brand});

  final double part;
  final Color tone;

  @override
  Widget build(BuildContext context) => ExcludeSemantics(
        child: Container(
          height: 8,
          alignment: Alignment.centerLeft,
          decoration: BoxDecoration(color: SaloraColors.soft(tone), borderRadius: BorderRadius.circular(4)),
          child: part <= 0 ? null : FractionallySizedBox(widthFactor: part.clamp(0.0, 1.0), child: Container(decoration: BoxDecoration(color: tone, borderRadius: BorderRadius.circular(4)))),
        ),
      );
}

/// Asks before typed words are thrown away: when going back, and when another part of the menu is chosen (see [LeaveGuards]).
class KeepTyping extends StatefulWidget {
  const KeepTyping({super.key, required this.fields, required this.child, this.also});

  final List<TextEditingController> fields;

  /// Something else that would be lost, such as a choice that has been made.
  final bool Function()? also;
  final Widget child;

  @override
  State<KeepTyping> createState() => _KeepTypingState();
}

class _KeepTypingState extends State<KeepTyping> {
  late final List<String> _before;
  LeaveGuards? _guards;

  @override
  void initState() {
    super.initState();
    _before = [for (final f in widget.fields) f.text];
  }

  bool get _typed => (widget.also?.call() ?? false) || widget.fields.indexed.any((f) => f.$2.text.trim() != _before[f.$1].trim());

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    _guards?._asks.remove(_mayLeave);
    _guards = LeaveGuards.of(context);
    _guards?._asks.add(_mayLeave);
  }

  @override
  void dispose() {
    _guards?._asks.remove(_mayLeave);
    super.dispose();
  }

  Future<bool> _mayLeave() async => !mounted || !_typed || await ask(context, title: 'Leave without saving?', text: 'What you typed here has not been saved. It will be lost.', yes: 'Leave', no: 'Stay');

  @override
  Widget build(BuildContext context) => ListenableBuilder(
        listenable: Listenable.merge(widget.fields),
        builder: (context, child) => PopScope(
          canPop: !_typed,
          onPopInvoked: (gone) async {
            if (gone) return;
            final page = Navigator.of(context);
            if (await _mayLeave() && page.mounted) page.pop();
          },
          child: child!,
        ),
        child: widget.child,
      );
}

/// Everything on screen that wants to be asked before the page is left.
class LeaveGuards extends InheritedWidget {
  LeaveGuards({super.key, required super.child, required List<Future<bool> Function()> asks}) : _asks = asks;

  final List<Future<bool> Function()> _asks;

  static LeaveGuards? of(BuildContext context) => context.dependOnInheritedWidgetOfExactType<LeaveGuards>();

  @override
  bool updateShouldNotify(LeaveGuards oldWidget) => !identical(_asks, oldWidget._asks);
}

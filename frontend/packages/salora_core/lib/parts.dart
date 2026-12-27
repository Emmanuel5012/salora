import 'package:flutter/material.dart';

import 'desk.dart';
import 'theme.dart';
import 'ui.dart';

export 'desk.dart';

/// Loads something, shows it, and lets the person pull down or press a button to try again.
class LoadView<T> extends StatefulWidget {
  const LoadView({super.key, required this.load, required this.builder, this.top, this.waiting = const Placeholders()});

  /// Shown above everything from the first moment, for what is already known before the answer comes.
  final Widget? top;

  /// What stands where the answer will be.
  final Widget waiting;

  final Future<T> Function() load;
  final List<Widget> Function(BuildContext context, T value, Future<void> Function() reload) builder;

  @override
  State<LoadView<T>> createState() => _LoadViewState<T>();
}

class _LoadViewState<T> extends State<LoadView<T>> {
  T? _value;
  bool _loaded = false;
  Object? _error;
  int _turn = 0;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final mine = ++_turn;                 // only the newest answer counts
    try {
      final v = await widget.load();
      if (mounted && mine == _turn) {
        setState(() {
          _value = v;
          _loaded = true;
          _error = null;
        });
      }
    } catch (e) {
      if (mounted && mine == _turn) setState(() => _error = e);
    }
  }

  void _retry() {
    setState(() => _error = null);
    _load();
  }

  @override
  Widget build(BuildContext context) => RefreshIndicator(
        onRefresh: _load,
        child: ListView(
          physics: const AlwaysScrollableScrollPhysics(),
          padding: const EdgeInsets.all(16),
          children: [
            if (widget.top != null) widget.top!,
            if (_error != null) ...[ErrorBanner(friendlyError(_error!)), Align(alignment: Alignment.centerLeft, child: TextButton(onPressed: _retry, child: const Text('Try again')))],
            if (!_loaded && _error == null) widget.waiting,
            if (_loaded) ...widget.builder(context, _value as T, _load),
          ],
        ),
      );
}

/// A coloured word or two: the colour repeats what the words say, it never replaces them.
class Pill extends StatelessWidget {
  const Pill(this.text, this.tone, {super.key, this.icon});

  final String text;
  final Color tone;
  final IconData? icon;

  @override
  Widget build(BuildContext context) => Container(
        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
        decoration: BoxDecoration(color: SaloraColors.soft(tone), borderRadius: BorderRadius.circular(20)),
        child: Row(mainAxisSize: MainAxisSize.min, children: [
          if (icon != null) Padding(padding: const EdgeInsets.only(right: 5), child: Icon(icon, size: 15, color: tone)),
          Flexible(child: Text(text, style: TextStyle(color: tone, fontWeight: FontWeight.w600, fontSize: 13))),
        ]),
      );
}

class Panel extends StatelessWidget {
  const Panel({super.key, required this.children, this.onTap, this.color});

  final List<Widget> children;
  final Color? color;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) => Card(
        color: color,
        margin: const EdgeInsets.only(bottom: 12),
        clipBehavior: Clip.antiAlias,
        child: InkWell(onTap: onTap, child: Padding(padding: const EdgeInsets.all(16), child: SizedBox(width: double.infinity, child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: children)))),
      );
}

class Fact extends StatelessWidget {
  const Fact(this.label, this.value, {super.key});

  final String label, value;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(top: 10),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [Text(label, style: Theme.of(context).textTheme.labelMedium), Text(value, style: Theme.of(context).textTheme.bodyLarge)]),
      );
}

class Heading extends StatelessWidget {
  const Heading(this.text, {super.key});

  final String text;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(top: 16, bottom: 8),
        child: Semantics(header: true, child: Text(text, style: Theme.of(context).textTheme.titleLarge?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700))),
      );
}

/// Grey shapes where the answer will be, so the screen does not jump when it arrives.
class Placeholders extends StatelessWidget {
  const Placeholders({super.key});

  @override
  Widget build(BuildContext context) => Semantics(
        label: 'Loading',
        liveRegion: true,
        child: Column(children: [
          for (var i = 0; i < 3; i++)
            Panel(children: [
              for (final w in const [0.7, 0.45, 0.9]) FractionallySizedBox(widthFactor: w, child: Container(height: 14, margin: const EdgeInsets.symmetric(vertical: 6), decoration: BoxDecoration(color: SaloraColors.line, borderRadius: BorderRadius.circular(7)))),
            ]),
        ]),
      );
}

/// The first letters of a name. Listings have no photos, and a made-up picture would look like a real one.
class Initials extends StatelessWidget {
  const Initials(this.name, {super.key, this.person = false});

  final String name;
  final bool person;

  static String of(String name) => name.split(RegExp(r'\s+')).map((w) => w.replaceAll(RegExp(r'[^\p{L}\p{N}]', unicode: true), '')).where((w) => w.isNotEmpty).take(2).map((w) => w.characters.first.toUpperCase()).join();

  @override
  Widget build(BuildContext context) => ExcludeSemantics(
        child: Container(
          width: 52,
          height: 52,
          alignment: Alignment.center,
          decoration: BoxDecoration(color: person ? SaloraColors.infoSoft : SaloraColors.brandSoft, borderRadius: BorderRadius.circular(person ? 26 : 14)),
          child: Text(of(name), textScaler: TextScaler.noScaling, style: TextStyle(fontSize: 17, fontWeight: FontWeight.w700, color: person ? SaloraColors.info : SaloraColors.brandStrong)),
        ),
      );
}

/// Who or what a card is about: letters, name, and a line under it.
class TitleRow extends StatelessWidget {
  const TitleRow({super.key, required this.leading, required this.title, this.subtitle});

  final Widget leading;
  final String title;
  final String? subtitle;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    return Row(children: [
      leading,
      const SizedBox(width: 12),
      Expanded(
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(title, style: text.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
          if (subtitle != null) Text(subtitle!, style: text.bodyMedium?.copyWith(color: SaloraColors.muted)),
        ]),
      ),
    ]);
  }
}

/// A small icon and a line of text.
class IconLine extends StatelessWidget {
  const IconLine(this.icon, this.text, {super.key, this.tone = SaloraColors.brand});

  final IconData icon;
  final Color tone;
  final String text;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(top: 8),
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [Icon(icon, size: 19, color: tone), const SizedBox(width: 8), Expanded(child: Text(text))]),
      );
}

/// Nothing to show, said plainly, with what to do about it.
class Empty extends StatelessWidget {
  const Empty({super.key, required this.icon, required this.title, this.text, this.action});

  final IconData icon;
  final String title;
  final String? text;
  final Widget? action;

  @override
  Widget build(BuildContext context) => Card(
        margin: const EdgeInsets.only(bottom: 12),
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: SizedBox(
            width: double.infinity,
            child: Column(children: [
              CircleAvatar(radius: 28, backgroundColor: SaloraColors.brandSoft, child: Icon(icon, color: SaloraColors.brandStrong)),
              const SizedBox(height: 12),
              Text(title, textAlign: TextAlign.center, style: Theme.of(context).textTheme.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
              if (text != null) Padding(padding: const EdgeInsets.only(top: 4), child: Text(text!, textAlign: TextAlign.center)),
              if (action != null) Padding(padding: const EdgeInsets.only(top: 16), child: action),
            ]),
          ),
        ),
      );
}

/// Runs something the person asked for: shows it is busy, stops a second tap, and keeps the error on the screen.
mixin Busy<W extends StatefulWidget> on State<W> {
  bool busy = false;
  String? problem;

  Future<void> run(Future<void> Function() action) async {
    if (busy) return;
    setState(() {
      busy = true;
      problem = null;
    });
    try {
      await action();
    } catch (e) {
      if (mounted) setState(() => problem = friendlyError(e));
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Widget problemBanner() => problem == null ? const SizedBox() : Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(problem!));
}

Future<bool> ask(BuildContext context, {required String title, required String text, required String yes, String no = 'Back'}) async =>
    await showDialog<bool>(
      context: context,
      builder: (c) => AlertDialog(
        title: Text(title),
        content: Text(text),
        actions: [TextButton(onPressed: () => Navigator.of(c).pop(false), child: Text(no)), FilledButton(onPressed: () => Navigator.of(c).pop(true), child: Text(yes))],
      ),
    ) ??
    false;

/// A password box whose text can be shown while typing.
class PasswordField extends StatefulWidget {
  const PasswordField({super.key, required this.controller, required this.label, this.helper, this.validator, this.isNew = false, this.onDone});

  final TextEditingController controller;
  final String label;
  final String? helper;
  final String? Function(String?)? validator;
  final bool isNew;
  final VoidCallback? onDone;

  @override
  State<PasswordField> createState() => _PasswordFieldState();
}

class _PasswordFieldState extends State<PasswordField> {
  bool _shown = false;

  @override
  Widget build(BuildContext context) => TextFormField(
        controller: widget.controller,
        obscureText: !_shown,
        autocorrect: false,
        enableSuggestions: false,
        autofillHints: [widget.isNew ? AutofillHints.newPassword : AutofillHints.password],
        validator: widget.validator,
        onFieldSubmitted: widget.onDone == null ? null : (_) => widget.onDone!(),
        decoration: InputDecoration(
          labelText: widget.label,
          helperText: widget.helper,
          helperMaxLines: 2,
          errorMaxLines: 3,
          suffixIcon: IconButton(icon: Icon(_shown ? Icons.visibility_off_outlined : Icons.visibility_outlined), tooltip: _shown ? 'Hide password' : 'Show password', onPressed: () => setState(() => _shown = !_shown)),
        ),
      );
}

/// A screen's content: scrolls, can be pulled down to refresh, and stays a comfortable width on a tablet. On a computer it lines up with the page's
/// title on the left; [wide] lets lists and records use the room there.
class ScreenList extends StatelessWidget {
  const ScreenList({super.key, required this.children, this.onRefresh, this.underButton = false, this.wide = false});

  final List<Widget> children;
  final Future<void> Function()? onRefresh;

  /// Leaves room at the end so a floating button never covers the last entry.
  final bool underButton;
  final bool wide;

  /// The space at the left of a page on a computer; its title starts there too.
  static const deskEdge = 28.0;

  @override
  Widget build(BuildContext context) {
    final desk = Desk.of(context);
    final list = LayoutBuilder(builder: (context, box) {
      final side = box.maxWidth > 752 ? (box.maxWidth - 720) / 2 : 16.0;
      final right = box.maxWidth - deskEdge - (wide ? 1360 : 760);
      return ListView(
        physics: const AlwaysScrollableScrollPhysics(),
        padding: desk ? EdgeInsets.fromLTRB(deskEdge, 8, right < deskEdge ? deskEdge : right, 32) : EdgeInsets.fromLTRB(side, 16, side, underButton ? 96 : 24),
        children: children,
      );
    });
    return onRefresh == null ? list : RefreshIndicator(onRefresh: onRefresh!, child: list);
  }
}

/// Text is enlarged so much that things side by side no longer fit.
bool largeText(BuildContext context) => MediaQuery.textScalerOf(context).scale(14) > 19;

/// Two things side by side, or one under the other when there is no room for both.
class Pair extends StatelessWidget {
  const Pair(this.first, this.second, {super.key, this.gap = 12, this.below = 0, this.from = 280});

  final Widget first, second;
  final double gap;

  /// The space between them when one is under the other, for things that bring none of their own.
  final double below;

  /// The width from which they are side by side. Names and addresses need more room than numbers do.
  final double from;

  @override
  Widget build(BuildContext context) => LayoutBuilder(
        builder: (context, box) => largeText(context) || box.maxWidth < from
            ? Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [first, if (below > 0) SizedBox(height: below), second])
            : Row(crossAxisAlignment: CrossAxisAlignment.start, children: [Expanded(child: first), SizedBox(width: gap), Expanded(child: second)]),
      );
}

/// One entry in a list: who or what it is, its state in coloured words, and what can be done with it.
class RowCard extends StatelessWidget {
  const RowCard({super.key, this.leading, required this.title, this.text, this.pills = const [], this.trailing, this.actions = const [], this.onTap, this.edge, this.quiet = false});

  final Widget? leading;
  final String title;
  final String? text;
  final List<Widget> pills;
  final Widget? trailing;
  final List<Widget> actions;
  final VoidCallback? onTap;

  /// A coloured outline for an entry that must stand out; a pill must say why in words.
  final Color? edge;

  /// For a line about nothing in particular, such as an empty bed, so that the lines about somebody stand out.
  final bool quiet;

  TextStyle? _name(TextStyle? base) => base?.copyWith(color: quiet ? SaloraColors.muted : SaloraColors.ink, fontWeight: quiet ? FontWeight.w400 : FontWeight.w700);

  @override
  Widget build(BuildContext context) {
    final style = Theme.of(context).textTheme;
    final columns = RowTable.of(context);
    if (columns != null) return _line(style, columns);
    final below = trailing != null && largeText(context);
    return Card(
      margin: const EdgeInsets.only(bottom: 10),
      clipBehavior: Clip.antiAlias,
      shape: edge == null ? null : RoundedRectangleBorder(borderRadius: BorderRadius.circular(16), side: BorderSide(color: edge!, width: 1.5)),
      child: InkWell(
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            Row(children: [
              if (leading != null) ...[leading!, const SizedBox(width: 12)],
              Expanded(
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text(title, style: _name(style.titleMedium)),
                  if ((text ?? '').isNotEmpty) Padding(padding: const EdgeInsets.only(top: 2), child: Text(text!, style: style.bodyMedium?.copyWith(color: SaloraColors.muted))),
                  if (pills.isNotEmpty) Padding(padding: const EdgeInsets.only(top: 8), child: Wrap(spacing: 6, runSpacing: 6, children: pills)),
                  if (below) Padding(padding: const EdgeInsets.only(top: 8), child: trailing),
                ]),
              ),
              if (trailing != null && !below) ...[const SizedBox(width: 8), trailing!],
              if (onTap != null) const Padding(padding: EdgeInsets.only(left: 4), child: Icon(Icons.chevron_right, color: SaloraColors.muted)),
            ]),
            if (actions.isNotEmpty) Padding(padding: const EdgeInsets.only(top: 12), child: Wrap(alignment: WrapAlignment.end, crossAxisAlignment: WrapCrossAlignment.center, spacing: 8, runSpacing: 4, children: actions)),
          ]),
        ),
      ),
    );
  }

  /// The same entry as one line of a table (see [Rows]).
  Widget _line(TextTheme style, RowColumns columns) => InkWell(
        onTap: onTap,
        focusColor: SaloraColors.brandSoft,
        hoverColor: SaloraColors.page,
        child: Container(
          decoration: BoxDecoration(border: Border(left: BorderSide(color: edge ?? Colors.transparent, width: 4))),
          padding: const EdgeInsets.fromLTRB(12, 10, 16, 10),
          child: columns.line(
            leading: leading == null ? null : SizedBox(height: 40, child: FittedBox(child: leading)),
            title: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(title, style: _name(style.titleSmall?.copyWith(fontSize: 15))),
              if ((text ?? '').isNotEmpty) Text(text!, style: style.bodyMedium?.copyWith(color: SaloraColors.muted)),
            ]),
            state: pills.isEmpty ? null : Wrap(spacing: 6, runSpacing: 6, children: pills),
            trailing: trailing,
            actions: actions.isEmpty ? null : Wrap(alignment: WrapAlignment.end, crossAxisAlignment: WrapCrossAlignment.center, spacing: 8, runSpacing: 4, children: actions),
            arrow: onTap != null,
          ),
        ),
      );
}

/// Pick one of a few. The choices wrap onto the next line instead of being squeezed.
class Choices<T> extends StatelessWidget {
  const Choices({super.key, required this.options, required this.value, required this.onChanged});

  final List<(T, String)> options;
  final T? value;
  final ValueChanged<T> onChanged;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(bottom: 8),
        child: Wrap(spacing: 8, children: [for (final (v, label) in options) ChoiceChip(label: Text(label), selected: v == value, onSelected: (_) => onChanged(v))]),
      );
}

/// What just happened, or something to know before going on. Errors use [ErrorBanner].
class Notice extends StatelessWidget {
  const Notice(this.text, {super.key, this.icon = Icons.check_circle_outline, this.tone = SaloraColors.green});

  const Notice.info(this.text, {super.key}) : icon = Icons.info_outline, tone = SaloraColors.info;

  final String text;
  final IconData icon;
  final Color tone;

  @override
  Widget build(BuildContext context) => Semantics(
        liveRegion: true,
        child: Container(
          width: double.infinity,
          margin: const EdgeInsets.only(bottom: 12),
          padding: const EdgeInsets.all(12),
          decoration: BoxDecoration(color: SaloraColors.soft(tone), borderRadius: BorderRadius.circular(12)),
          child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [Icon(icon, size: 20, color: tone), const SizedBox(width: 10), Expanded(child: Text(text, style: const TextStyle(color: SaloraColors.text)))]),
        ),
      );
}

/// A label and its amount or value on one line. The value drops below when there is no room.
class Amount extends StatelessWidget {
  const Amount(this.label, this.value, {super.key, this.strong = false});

  final String label, value;
  final bool strong;

  @override
  Widget build(BuildContext context) {
    final style = strong ? Theme.of(context).textTheme.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700) : Theme.of(context).textTheme.bodyMedium;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 4),
      child: SizedBox(width: double.infinity, child: Wrap(alignment: WrapAlignment.spaceBetween, spacing: 12, children: [Text(label, style: style), Text(value, style: style)])),
    );
  }
}

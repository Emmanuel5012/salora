import 'package:flutter/material.dart';
import 'package:salora_core/theme.dart';
import 'package:salora_core/ui.dart';

import 'app.dart';
import 'words.dart';

/// Loads something, shows it, and lets the person pull down or press a button to try again.
class LoadView<T> extends StatefulWidget {
  const LoadView({super.key, required this.load, required this.builder});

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
            if (_error != null) ...[ErrorBanner(friendlyError(_error!)), Align(alignment: Alignment.centerLeft, child: TextButton(onPressed: _retry, child: const Text('Try again')))],
            if (!_loaded && _error == null) const Placeholders(),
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
        decoration: BoxDecoration(color: Color.alphaBlend(tone.withOpacity(0.12), Colors.white), borderRadius: BorderRadius.circular(20)),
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
        child: Semantics(header: true, child: Text(text, style: Theme.of(context).textTheme.titleLarge?.copyWith(color: SaloraColors.navy, fontWeight: FontWeight.w700))),
      );
}

class EmergencyNote extends StatelessWidget {
  const EmergencyNote({super.key});

  @override
  Widget build(BuildContext context) => Card(
        color: SaloraColors.redSoft,
        margin: const EdgeInsets.only(bottom: 12),
        clipBehavior: Clip.antiAlias,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16), side: const BorderSide(color: Color(0xFFF7D5D1))),
        child: ListTile(
          textColor: const Color(0xFF8C1B12),
          iconColor: SaloraColors.red,
          leading: const Icon(Icons.warning_amber_rounded),
          title: const Text('In an emergency, call 112', style: TextStyle(fontWeight: FontWeight.w700)),
          subtitle: const Text('Or go to the nearest emergency department. Do not use online booking for emergencies.'),
          trailing: const Icon(Icons.call),
          onTap: () => openOutside(Uri(scheme: 'tel', path: '112')),
        ),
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
          decoration: BoxDecoration(color: person ? SaloraColors.blueSoft : SaloraColors.tealSoft, borderRadius: BorderRadius.circular(person ? 26 : 14)),
          child: Text(of(name), textScaler: TextScaler.noScaling, style: TextStyle(fontSize: 17, fontWeight: FontWeight.w700, color: person ? SaloraColors.blue : SaloraColors.tealDeep)),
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
          Text(title, style: text.titleMedium?.copyWith(color: SaloraColors.navy, fontWeight: FontWeight.w700)),
          if (subtitle != null) Text(subtitle!, style: text.bodyMedium?.copyWith(color: SaloraColors.muted)),
        ]),
      ),
    ]);
  }
}

/// A small icon and a line of text.
class IconLine extends StatelessWidget {
  const IconLine(this.icon, this.text, {super.key});

  final IconData icon;
  final String text;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(top: 8),
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [Icon(icon, size: 19, color: SaloraColors.teal), const SizedBox(width: 8), Expanded(child: Text(text))]),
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
              CircleAvatar(radius: 28, backgroundColor: SaloraColors.tealSoft, child: Icon(icon, color: SaloraColors.tealDeep)),
              const SizedBox(height: 12),
              Text(title, textAlign: TextAlign.center, style: Theme.of(context).textTheme.titleMedium?.copyWith(color: SaloraColors.navy, fontWeight: FontWeight.w700)),
              if (text != null) Padding(padding: const EdgeInsets.only(top: 4), child: Text(text!, textAlign: TextAlign.center)),
              if (action != null) Padding(padding: const EdgeInsets.only(top: 16), child: action),
            ]),
          ),
        ),
      );
}

/// Where a booking has got to. The state is also said in words to a screen reader, not left to colour.
class StepsLine extends StatelessWidget {
  const StepsLine(this.steps, {super.key});

  final List<BookingStep> steps;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(bottom: 14),
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [for (final (n, s) in steps.indexed) Expanded(child: _step(n, s))]),
      );

  Widget _step(int n, BookingStep s) {
    final (fill, ink) = switch (s.state) {
      StepIs.done => (SaloraColors.teal, Colors.white),
      StepIs.now => (SaloraColors.tealSoft, SaloraColors.tealDeep),
      StepIs.stopped => (SaloraColors.red, Colors.white),
      StepIs.todo => (Colors.white, SaloraColors.muted),
    };
    Widget half(bool shown, bool reached) => Expanded(child: Container(height: 3, color: !shown ? Colors.transparent : reached ? SaloraColors.teal : SaloraColors.line));
    return MergeSemantics(
      child: Column(children: [
        Row(children: [
          half(n > 0, s.state == StepIs.done || s.state == StepIs.now),
          Container(
            width: 30,
            height: 30,
            alignment: Alignment.center,
            decoration: BoxDecoration(color: fill, shape: BoxShape.circle, border: Border.all(color: switch (s.state) { StepIs.todo => SaloraColors.line, StepIs.stopped => SaloraColors.red, _ => SaloraColors.teal }, width: 2)),
            child: switch (s.state) {
              StepIs.done => Icon(Icons.check, size: 17, color: ink),
              StepIs.stopped => Icon(Icons.close, size: 17, color: ink),
              _ => ExcludeSemantics(child: Text('${n + 1}', textScaler: TextScaler.noScaling, style: TextStyle(color: ink, fontWeight: FontWeight.w700, fontSize: 13))),
            },
          ),
          half(n < steps.length - 1, s.state == StepIs.done),
        ]),
        Padding(
          padding: const EdgeInsets.only(top: 6, left: 2, right: 2),
          child: Text(s.label, semanticsLabel: '${s.label}, ${s.said}', textAlign: TextAlign.center, style: TextStyle(fontSize: 13, fontWeight: s.state == StepIs.now ? FontWeight.w700 : FontWeight.w500)),
        ),
      ]),
    );
  }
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

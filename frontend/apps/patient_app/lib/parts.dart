import 'package:flutter/material.dart';
import 'package:salora_core/theme.dart';
import 'package:salora_core/ui.dart';

import 'app.dart';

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
            if (!_loaded && _error == null) const Padding(padding: EdgeInsets.all(32), child: Center(child: CircularProgressIndicator())),
            if (_loaded) ...widget.builder(context, _value as T, _load),
          ],
        ),
      );
}

/// A coloured word or two: the colour repeats what the words say, it never replaces them.
class Pill extends StatelessWidget {
  const Pill(this.text, this.tone, {super.key});

  final String text;
  final Color tone;

  @override
  Widget build(BuildContext context) => Container(
        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
        decoration: BoxDecoration(color: Color.alphaBlend(tone.withOpacity(0.12), Colors.white), borderRadius: BorderRadius.circular(20)),
        child: Text(text, style: TextStyle(color: tone, fontWeight: FontWeight.w600, fontSize: 13)),
      );
}

class Panel extends StatelessWidget {
  const Panel({super.key, required this.children, this.onTap});

  final List<Widget> children;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) => Card(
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
        padding: const EdgeInsets.only(top: 12, bottom: 8),
        child: Semantics(header: true, child: Text(text, style: Theme.of(context).textTheme.titleMedium?.copyWith(color: SaloraColors.teal, fontWeight: FontWeight.w700))),
      );
}

class EmergencyNote extends StatelessWidget {
  const EmergencyNote({super.key});

  @override
  Widget build(BuildContext context) => Card(
        color: SaloraColors.coralSoft,
        margin: const EdgeInsets.only(bottom: 12),
        child: ListTile(
          leading: const Icon(Icons.emergency_outlined, color: SaloraColors.coral),
          title: const Text('In an emergency call 112'),
          subtitle: const Text('Or go straight to the nearest emergency department.'),
          onTap: () => openOutside(Uri(scheme: 'tel', path: '112')),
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
          border: const OutlineInputBorder(),
          suffixIcon: IconButton(icon: Icon(_shown ? Icons.visibility_off_outlined : Icons.visibility_outlined), tooltip: _shown ? 'Hide password' : 'Show password', onPressed: () => setState(() => _shown = !_shown)),
        ),
      );
}

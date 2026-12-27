import 'package:flutter/material.dart';
import 'package:salora_core/parts.dart';
import 'package:salora_core/theme.dart';

export 'package:salora_core/parts.dart';

/// Whose record this is. It opens every screen where something is recorded, given or charged, so a mix-up is seen before it happens.
class PatientHeader extends StatelessWidget {
  const PatientHeader({super.key, required this.name, this.lines = const [], this.pills = const [], this.known = true});

  final String name;
  final List<String> lines;
  final List<Widget> pills;

  /// False for somebody nobody has identified: a description has no initials.
  final bool known;

  @override
  Widget build(BuildContext context) {
    final style = Theme.of(context).textTheme;
    return Panel(children: [
      Row(children: [
        known ? Initials(name, person: true) : const ToneIcon(Icons.question_mark, SaloraColors.amber),
        const SizedBox(width: 14),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(name, style: style.titleLarge?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
            for (final l in lines) if (l.isNotEmpty) Text(l, style: style.bodyMedium?.copyWith(color: SaloraColors.muted)),
          ]),
        ),
      ]),
      if (pills.isNotEmpty) Padding(padding: const EdgeInsets.only(top: 12), child: Wrap(spacing: 6, runSpacing: 6, children: pills)),
    ]);
  }
}

/// A heading inside a panel.
class PanelTitle extends StatelessWidget {
  const PanelTitle(this.text, {super.key});

  final String text;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(bottom: 8),
        child: Semantics(header: true, child: Text(text, style: Theme.of(context).textTheme.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700))),
      );
}

/// Shown on a button while it works.
const buttonSpinner = SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2));

/// The two screens before someone is signed in: the brand on top, the form in a card.
class SignInFrame extends StatelessWidget {
  const SignInFrame({super.key, required this.subtitle, required this.children});

  final String subtitle;
  final List<Widget> children;

  @override
  Widget build(BuildContext context) {
    final style = Theme.of(context).textTheme;
    return Scaffold(
      body: SingleChildScrollView(
        child: Stack(children: [
          Container(height: 300, decoration: const BoxDecoration(gradient: SaloraColors.band, borderRadius: BorderRadius.vertical(bottom: Radius.circular(32)))),
          SafeArea(
            child: Center(
              child: ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 440),
                child: Padding(
                  padding: const EdgeInsets.fromLTRB(16, 36, 16, 24),
                  child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                    Center(child: Container(width: 60, height: 60, decoration: BoxDecoration(color: Colors.white, borderRadius: BorderRadius.circular(18)), child: const Icon(Icons.add_rounded, size: 44, color: SaloraColors.brand))),
                    const SizedBox(height: 14),
                    Text('Salora', textAlign: TextAlign.center, style: style.headlineMedium?.copyWith(color: Colors.white, fontWeight: FontWeight.w700)),
                    Text(subtitle, textAlign: TextAlign.center, style: style.titleMedium?.copyWith(color: Colors.white)),
                    const SizedBox(height: 24),
                    Card(margin: EdgeInsets.zero, child: Padding(padding: const EdgeInsets.all(20), child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: children))),
                  ]),
                ),
              ),
            ),
          ),
        ]),
      ),
    );
  }
}

/// A heading with a way to the full list beside it.
class SectionTitle extends StatelessWidget {
  const SectionTitle(this.text, {super.key, this.onAll});

  final String text;
  final VoidCallback? onAll;

  @override
  Widget build(BuildContext context) => Row(children: [
        Expanded(child: Heading(text)),
        if (onAll != null) TextButton(onPressed: onAll, child: Text('See all', semanticsLabel: 'See all: $text')),
      ]);
}

/// Number cards side by side, as many as fit, all the same height.
class Figures extends StatelessWidget {
  const Figures(this.cards, {super.key, this.least = 196});

  final List<Widget> cards;

  /// The narrowest a card may become before the next one goes below.
  final double least;

  @override
  Widget build(BuildContext context) => LayoutBuilder(builder: (context, box) {
        if (cards.isEmpty) return const SizedBox();
        final fit = ((box.maxWidth + 14) / ((largeText(context) ? 320 : least) + 14)).floor().clamp(1, 6);
        final across = cards.length <= fit ? cards.length : (cards.length / (cards.length / fit).ceil()).ceil();       // 7 cards become 4 and 3, not 6 and 1
        return Column(children: [
          for (var i = 0; i < cards.length; i += across)
            Padding(
              padding: const EdgeInsets.only(bottom: 14),
              child: IntrinsicHeight(
                child: Row(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                  for (var j = i; j < i + across; j++) ...[if (j > i) const SizedBox(width: 14), Expanded(child: j < cards.length ? cards[j] : const SizedBox())],
                ]),
              ),
            ),
        ]);
      });
}

/// Grey lines where a small part of a page will be.
class LoadingLines extends StatelessWidget {
  const LoadingLines({super.key, this.bare = false});

  /// Already inside a card.
  final bool bare;

  @override
  Widget build(BuildContext context) {
    final lines = [
      for (final w in const [0.8, 0.5, 0.65])
        FractionallySizedBox(widthFactor: w, child: Container(height: 12, margin: const EdgeInsets.symmetric(vertical: 8), decoration: BoxDecoration(color: SaloraColors.line, borderRadius: BorderRadius.circular(6)))),
    ];
    return Semantics(label: 'Loading', child: bare ? Column(crossAxisAlignment: CrossAxisAlignment.start, children: lines) : Panel(children: lines));
  }
}

/// What can be done next. On a computer it gets a card of its own beside the work; on a phone the buttons follow the content as they are.
List<Widget> nextSteps(BuildContext context, List<Widget> buttons, {String title = 'What to do next'}) =>
    buttons.isEmpty || !Desk.of(context) ? buttons : [Panel(children: [PanelTitle(title), const SizedBox(height: 4), Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: buttons)])];

/// A small form over the page: a title, the fields, and the button that saves.
class FormDialog extends StatelessWidget {
  const FormDialog({super.key, required this.title, required this.yes, required this.busy, required this.onYes, required this.children});

  final String title, yes;
  final bool busy;

  /// Null while something is still missing.
  final VoidCallback? onYes;
  final List<Widget> children;

  @override
  Widget build(BuildContext context) => AlertDialog(
        scrollable: true,
        title: Text(title),
        content: SizedBox(width: 420, child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: children)),
        actions: [TextButton(onPressed: busy ? null : () => Navigator.pop(context), child: const Text('Back')), FilledButton(onPressed: busy ? null : onYes, child: Text(busy ? 'Saving…' : yes))],
      );
}

/// Asks why, and closes with the answer or with null. The reason is kept in the record, so the button waits for one.
class ReasonDialog extends StatefulWidget {
  const ReasonDialog({super.key, required this.title, required this.text, required this.yes, this.label = 'Reason', this.min = 3, this.max = 500, this.common = const []});

  final String title, text, yes, label;
  final int min, max;

  /// Usual answers, to pick instead of typing.
  final List<String> common;

  @override
  State<ReasonDialog> createState() => _ReasonDialogState();
}

class _ReasonDialogState extends State<ReasonDialog> {
  final _why = TextEditingController();

  @override
  void dispose() {
    _why.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
        scrollable: true,
        title: Text(widget.title),
        content: SizedBox(
          width: 420,
          child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(widget.text),
            const SizedBox(height: 12),
            if (widget.common.isNotEmpty) Choices(options: [for (final c in widget.common) (c, c)], value: widget.common.contains(_why.text) ? _why.text : null, onChanged: (c) => setState(() => _why.text = c)),
            TextField(controller: _why, maxLength: widget.max, minLines: 1, maxLines: 3, decoration: InputDecoration(labelText: widget.label), onChanged: (_) => setState(() {})),
          ]),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(context), child: const Text('Back')),
          FilledButton(onPressed: _why.text.trim().length < widget.min ? null : () => Navigator.pop(context, _why.text.trim()), child: Text(widget.yes)),
        ],
      );
}

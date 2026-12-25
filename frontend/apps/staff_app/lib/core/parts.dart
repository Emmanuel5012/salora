import 'package:flutter/material.dart';
import 'package:salora_core/parts.dart';
import 'package:salora_core/theme.dart';

export 'package:salora_core/parts.dart';

/// Whose record this is. It opens every screen where something is recorded, given or charged, so a mix-up is seen before it happens.
class PatientHeader extends StatelessWidget {
  const PatientHeader({super.key, required this.name, this.lines = const [], this.pills = const []});

  final String name;
  final List<String> lines;
  final List<Widget> pills;

  @override
  Widget build(BuildContext context) {
    final style = Theme.of(context).textTheme;
    return Panel(children: [
      Row(children: [
        Initials(name, person: true),
        const SizedBox(width: 14),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(name, style: style.titleLarge?.copyWith(color: SaloraColors.navy, fontWeight: FontWeight.w700)),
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
        child: Semantics(header: true, child: Text(text, style: Theme.of(context).textTheme.titleMedium?.copyWith(color: SaloraColors.navy, fontWeight: FontWeight.w700))),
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
                    Center(child: Container(width: 60, height: 60, decoration: BoxDecoration(color: Colors.white, borderRadius: BorderRadius.circular(18)), child: const Icon(Icons.add_rounded, size: 44, color: SaloraColors.teal))),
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

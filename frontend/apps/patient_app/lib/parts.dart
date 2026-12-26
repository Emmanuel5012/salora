import 'package:flutter/material.dart';
import 'package:salora_core/theme.dart';

import 'app.dart';
import 'words.dart';

export 'package:salora_core/parts.dart';

class EmergencyNote extends StatelessWidget {
  const EmergencyNote({super.key});

  @override
  Widget build(BuildContext context) => Card(
        color: SaloraColors.redSoft,
        margin: const EdgeInsets.only(bottom: 12),
        clipBehavior: Clip.antiAlias,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16), side: const BorderSide(color: SaloraColors.redLine)),
        child: ListTile(
          textColor: SaloraColors.redPress,
          iconColor: SaloraColors.red,
          leading: const Icon(Icons.warning_amber_rounded),
          title: const Text('In an emergency, call 112', style: TextStyle(fontWeight: FontWeight.w700)),
          subtitle: const Text('Or go to the nearest emergency department. Do not use online booking for emergencies.'),
          trailing: const Icon(Icons.call),
          onTap: () => openOutside(Uri(scheme: 'tel', path: '112')),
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
      StepIs.done => (SaloraColors.brand, Colors.white),
      StepIs.now => (SaloraColors.brandSoft, SaloraColors.brandStrong),
      StepIs.stopped => (SaloraColors.red, Colors.white),
      StepIs.todo => (Colors.white, SaloraColors.muted),
    };
    Widget half(bool shown, bool reached) => Expanded(child: Container(height: 3, color: !shown ? Colors.transparent : reached ? SaloraColors.brand : SaloraColors.line));
    return MergeSemantics(
      child: Column(children: [
        Row(children: [
          half(n > 0, s.state == StepIs.done || s.state == StepIs.now),
          Container(
            width: 30,
            height: 30,
            alignment: Alignment.center,
            decoration: BoxDecoration(color: fill, shape: BoxShape.circle, border: Border.all(color: switch (s.state) { StepIs.todo => SaloraColors.line, StepIs.stopped => SaloraColors.red, _ => SaloraColors.brand }, width: 2)),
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

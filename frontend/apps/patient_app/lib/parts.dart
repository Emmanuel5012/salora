import 'package:flutter/material.dart';
import 'package:salora_core/parts.dart';
import 'package:salora_core/theme.dart';

import 'app.dart';
import 'motion.dart';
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
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [for (final (n, s) in steps.indexed) Expanded(child: _step(n, s, stillness(context)))]),
      );

  Widget _step(int n, BookingStep s, bool still) {
    final (fill, ink) = switch (s.state) {
      StepIs.done => (SaloraColors.brand, Colors.white),
      StepIs.now => (SaloraColors.brandSoft, SaloraColors.brandStrong),
      StepIs.stopped => (SaloraColors.red, Colors.white),
      StepIs.todo => (Colors.white, SaloraColors.muted),
    };
    Widget half(bool shown, bool reached) => Expanded(child: AnimatedContainer(duration: still ? Duration.zero : steady, height: 3, color: !shown ? Colors.transparent : reached ? SaloraColors.brand : SaloraColors.line));
    return MergeSemantics(
      child: Column(children: [
        Row(children: [
          half(n > 0, s.state == StepIs.done || s.state == StepIs.now),
          AnimatedContainer(
            duration: still ? Duration.zero : steady,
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

/// One of the app's own pictures, always of a kind of care. It says nothing the words beside it do not, so a screen reader passes over it.
/// Never on a listing, a profile or a record: it would look like that hospital, doctor or patient.
class Photo extends StatelessWidget {
  const Photo(this.name, {super.key, this.align = Alignment.center});

  final String name;
  final Alignment align;

  @override
  Widget build(BuildContext context) => Image.asset('assets/photos/$name.webp',
      fit: BoxFit.cover, alignment: align, cacheWidth: 720, excludeFromSemantics: true, errorBuilder: (_, __, ___) => const ColoredBox(color: SaloraColors.brandSoft));
}

/// Day and month beside a visit. The full date is always written in words too, so a screen reader passes over it.
class DateTile extends StatelessWidget {
  const DateTile(this.iso, {super.key, this.quiet = false});

  final String iso;

  /// For a visit that is over.
  final bool quiet;

  @override
  Widget build(BuildContext context) {
    final d = lagos(iso);
    final ink = quiet ? SaloraColors.muted : SaloraColors.brandStrong;
    return ExcludeSemantics(
      child: Container(
        width: 52,
        padding: const EdgeInsets.symmetric(vertical: 7),
        decoration: BoxDecoration(color: quiet ? SaloraColors.off : SaloraColors.brandSoft, borderRadius: BorderRadius.circular(14)),
        child: Column(children: [
          Text('${d.day}', textScaler: TextScaler.noScaling, style: TextStyle(fontSize: 20, height: 1.1, fontWeight: FontWeight.w800, color: ink)),
          Text(shortMonth(d), textScaler: TextScaler.noScaling, style: TextStyle(fontSize: 12, fontWeight: FontWeight.w600, color: ink)),
        ]),
      ),
    );
  }
}

/// A heading, and the way to everything that belongs under it.
class HeadingWith extends StatelessWidget {
  const HeadingWith(this.text, {super.key, required this.more, required this.onMore});

  final String text, more;
  final VoidCallback onMore;

  @override
  Widget build(BuildContext context) => Wrap(alignment: WrapAlignment.spaceBetween, crossAxisAlignment: WrapCrossAlignment.center, children: [Heading(text), Padding(padding: const EdgeInsets.only(top: 8), child: TextButton(onPressed: onMore, child: Text(more)))]);
}

/// The one thing to do next, always within reach of a thumb.
class BottomBar extends StatelessWidget {
  const BottomBar({super.key, required this.child});

  final Widget child;

  @override
  Widget build(BuildContext context) => DecoratedBox(
        decoration: const BoxDecoration(color: Colors.white, border: Border(top: BorderSide(color: SaloraColors.line)), boxShadow: [BoxShadow(color: Color(0x142D2C72), blurRadius: 16, offset: Offset(0, -4))]),
        child: SafeArea(top: false, child: LayoutBuilder(builder: (context, box) => Padding(padding: EdgeInsets.fromLTRB(sideOf(box), 12, sideOf(box), 12), child: child))),
      );
}

/// Keeps a page at a comfortable width on a tablet.
class Reading extends StatelessWidget {
  const Reading({super.key, required this.child});

  final Widget child;

  @override
  Widget build(BuildContext context) => Align(alignment: Alignment.topCenter, child: ConstrainedBox(constraints: const BoxConstraints(maxWidth: 752), child: child));
}

/// The grey shapes of a page that is on its way.
const waiting = Breathing(child: Placeholders());

/// One step of an explanation: its number in a circle, and what to do.
class NumberedLine extends StatelessWidget {
  const NumberedLine(this.number, this.text, {super.key});

  final int number;
  final String text;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(top: 12),
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Container(
            width: 28,
            height: 28,
            alignment: Alignment.center,
            decoration: const BoxDecoration(color: SaloraColors.brandSoft, shape: BoxShape.circle),
            child: Text('$number', textScaler: TextScaler.noScaling, style: const TextStyle(fontWeight: FontWeight.w700, color: SaloraColors.brandStrong)),
          ),
          const SizedBox(width: 12),
          Expanded(child: Padding(padding: const EdgeInsets.only(top: 3), child: Text(text))),
        ]),
      );
}

/// The space at the sides: 16 on a phone, and on a tablet what keeps the lines at a comfortable length.
double sideOf(BoxConstraints box) => box.maxWidth > 752 ? (box.maxWidth - 720) / 2 : 16;

Future<T?> open<T>(BuildContext context, Widget screen) => Navigator.of(context).push(MaterialPageRoute<T>(builder: (_) => screen));

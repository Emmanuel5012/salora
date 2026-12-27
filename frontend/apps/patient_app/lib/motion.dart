import 'package:flutter/material.dart';

// The same times as the website (documentation/DESIGN_SYSTEM.md, "Movement"). Movement shows where something came from or that a press was noticed.
// Results, medicines, bills, names and visit times never move.
const quick = Duration(milliseconds: 160);
const steady = Duration(milliseconds: 280);

/// The person asked their phone for less movement: nothing moves, and nothing is missing.
bool stillness(BuildContext context) => MediaQuery.disableAnimationsOf(context) || View.of(context).platformDispatcher.accessibilityFeatures.reduceMotion;

/// A page rises a little and fades in over the one before it. An iPhone keeps its own way, because people swipe back there.
class CalmPages extends PageTransitionsBuilder {
  const CalmPages();

  @override
  Widget buildTransitions<T>(PageRoute<T> route, BuildContext context, Animation<double> animation, Animation<double> secondaryAnimation, Widget child) {
    if (stillness(context)) return child;
    final a = CurvedAnimation(parent: animation, curve: Curves.easeOutCubic, reverseCurve: Curves.easeInCubic);
    return FadeTransition(opacity: a, child: SlideTransition(position: Tween(begin: const Offset(0, 0.04), end: Offset.zero).animate(a), child: child));
  }
}

const calmPages = PageTransitionsTheme(builders: {
  TargetPlatform.android: CalmPages(),
  TargetPlatform.iOS: CupertinoPageTransitionsBuilder(),
  TargetPlatform.macOS: CupertinoPageTransitionsBuilder(),
  TargetPlatform.windows: CalmPages(),
  TargetPlatform.linux: CalmPages(),
});

/// Settles in once, when a listing first appears. Only for what is public, never for a person's own records.
class Arrive extends StatefulWidget {
  const Arrive({super.key, required this.child, this.place = 0});

  /// Its place in the list: each starts a little after the one before, and from the fifth on nothing moves.
  final int place;
  final Widget child;

  @override
  State<Arrive> createState() => _ArriveState();
}

class _ArriveState extends State<Arrive> with SingleTickerProviderStateMixin {
  late final AnimationController _c = AnimationController(vsync: this, duration: Duration(milliseconds: 280 + 60 * widget.place));
  late final _a = CurvedAnimation(parent: _c, curve: Interval(60 * widget.place / (280 + 60 * widget.place), 1, curve: Curves.easeOutCubic));
  bool _started = false;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (_started) return;
    _started = true;
    stillness(context) || widget.place > 3 ? _c.value = 1 : _c.forward();
  }

  @override
  void dispose() {
    _a.dispose();
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => FadeTransition(opacity: _a, child: SlideTransition(position: Tween(begin: const Offset(0, 0.06), end: Offset.zero).animate(_a), child: widget.child));
}

/// Grey shapes that grow a little lighter and darker, so waiting does not look like a frozen screen.
class Breathing extends StatefulWidget {
  const Breathing({super.key, required this.child});

  final Widget child;

  @override
  State<Breathing> createState() => _BreathingState();
}

class _BreathingState extends State<Breathing> with SingleTickerProviderStateMixin {
  late final AnimationController _c = AnimationController(vsync: this, duration: const Duration(milliseconds: 900), value: 1, lowerBound: 0.55);

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (stillness(context)) {
      _c.value = 1;
    } else if (!_c.isAnimating) {
      _c.repeat(reverse: true);
    }
  }

  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => FadeTransition(opacity: _c, child: widget.child);
}

/// Gives way a little under a finger.
class Gives extends StatefulWidget {
  const Gives({super.key, required this.child});

  final Widget child;

  @override
  State<Gives> createState() => _GivesState();
}

class _GivesState extends State<Gives> {
  bool _down = false;

  void _set(bool down) {
    if (down != _down) setState(() => _down = down);
  }

  @override
  Widget build(BuildContext context) => Listener(
        onPointerDown: (_) => _set(true),
        onPointerUp: (_) => _set(false),
        onPointerCancel: (_) => _set(false),
        child: AnimatedScale(scale: _down && !stillness(context) ? 0.975 : 1, duration: quick, curve: Curves.easeOut, child: widget.child),
      );
}

/// One part of a page gives way to the next.
class Changes extends StatelessWidget {
  const Changes({super.key, required this.child});

  /// Needs a key that differs for each part.
  final Widget child;

  @override
  Widget build(BuildContext context) => AnimatedSwitcher(
        duration: stillness(context) ? Duration.zero : steady,
        switchInCurve: Curves.easeOutCubic,
        switchOutCurve: const Threshold(0),            // the old part leaves at once: two forms are never on top of each other
        transitionBuilder: (child, a) => FadeTransition(opacity: a, child: child),
        layoutBuilder: (now, _) => now ?? const SizedBox(),
        child: child,
      );
}

/// A tick that is drawn once, when something the person asked for has been done.
class DoneMark extends StatelessWidget {
  const DoneMark({super.key, required this.color, required this.icon});

  final Color color;
  final IconData icon;

  @override
  Widget build(BuildContext context) => ExcludeSemantics(
        child: TweenAnimationBuilder<double>(
          tween: Tween(begin: stillness(context) ? 1 : 0.6, end: 1),
          duration: const Duration(milliseconds: 420),
          curve: Curves.easeOutBack,
          builder: (_, v, child) => Transform.scale(scale: v, child: child),
          child: Container(width: 64, height: 64, decoration: BoxDecoration(color: color, shape: BoxShape.circle), child: Icon(icon, size: 36, color: Colors.white)),
        ),
      );
}

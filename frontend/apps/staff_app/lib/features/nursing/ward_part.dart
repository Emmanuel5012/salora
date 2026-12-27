import 'package:flutter/material.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../wards/ward_board_screen.dart' show BedTag;
import 'nursing_repository.dart';

/// One section of the ward page. It loads for itself, keeps what it has while it looks again, and says what went wrong in its own place.
class WardPart<T> extends StatefulWidget {
  const WardPart({super.key, required this.load, required this.builder, this.turn = 0, this.loading = const Placeholders()});

  final Future<T> Function() load;
  final List<Widget> Function(BuildContext context, T value, Future<void> Function() reload) builder;

  /// Looks again whenever this changes: the page's refresh button counts it up.
  final int turn;

  /// Stands here until the first answer: something smaller where a page has several of these.
  final Widget loading;

  @override
  State<WardPart<T>> createState() => _WardPartState<T>();
}

class _WardPartState<T> extends State<WardPart<T>> {
  T? _value;
  Object? _error;
  int _asked = 0;

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void didUpdateWidget(WardPart<T> old) {
    super.didUpdateWidget(old);
    if (old.turn != widget.turn) _load();
  }

  Future<void> _load() async {
    final mine = ++_asked;
    try {
      final v = await widget.load();
      if (mounted && mine == _asked) {
        setState(() {
          _value = v;
          _error = null;
        });
      }
    } catch (e) {
      if (mounted && mine == _asked) setState(() => _error = e);
    }
  }

  @override
  Widget build(BuildContext context) => Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        if (_error != null) ...[
          ErrorBanner(friendlyError(_error!)),
          Align(
            alignment: Alignment.centerLeft,
            child: TextButton(
              onPressed: () {
                setState(() => _error = null);
                _load();
              },
              child: const Text('Try again'),
            ),
          ),
        ],
        if (_value == null && _error == null) widget.loading,
        if (_value != null) ...widget.builder(context, _value as T, _load),
      ]);
}

/// Whose line this is on a ward list: the bed, the name, and what the name is checked against.
class OnWardTitle extends StatelessWidget {
  const OnWardTitle(this.who, {super.key, required this.now, this.pills = const [], this.trailing});

  final OnWard who;
  final DateTime now;
  final List<Widget> pills;
  final Widget? trailing;

  @override
  Widget build(BuildContext context) {
    final style = Theme.of(context).textTheme;
    final tag = who.bed.isNotEmpty && who.bed.length <= 6;          // a bed with a longer name ("Side room 4") is written out instead
    final below = trailing != null && (!Desk.of(context) || largeText(context));
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      Row(children: [
        if (tag) ...[BedTag(who.bed), const SizedBox(width: 12)],
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(who.name, style: style.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
            if (!tag && who.bed.isNotEmpty) Text(who.bed, style: style.titleSmall?.copyWith(color: SaloraColors.brandStrong)),
            Text(who.who(now), style: style.bodyMedium?.copyWith(color: SaloraColors.muted)),
            if (pills.isNotEmpty) Padding(padding: const EdgeInsets.only(top: 6), child: Wrap(spacing: 6, runSpacing: 6, children: pills)),
          ]),
        ),
        if (trailing != null && !below) ...[const SizedBox(width: 12), trailing!],
      ]),
      if (below) Padding(padding: const EdgeInsets.only(top: 8), child: Align(alignment: Alignment.centerLeft, child: trailing)),
    ]);
  }
}

/// A heading for a few words of text, and the text. Nothing at all when there is no text.
class Said extends StatelessWidget {
  const Said(this.label, this.text, {super.key});

  final String label, text;

  @override
  Widget build(BuildContext context) => text.isEmpty
      ? const SizedBox()
      : Padding(
          padding: const EdgeInsets.only(top: 10),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(label, style: Theme.of(context).textTheme.labelMedium?.copyWith(color: SaloraColors.muted, fontWeight: FontWeight.w600)),
            Text(text, style: const TextStyle(color: SaloraColors.ink)),
          ]),
        );
}

/// Opens a page, and gives back what it says was done. [place] is the part of the menu it belongs to, when that is another one than where it is opened.
Future<String?> openPage(BuildContext context, Widget page, {String? place}) async {
  final said = await Navigator.of(context).push(MaterialPageRoute<Object?>(settings: place == null ? null : RouteSettings(name: place), builder: (_) => page));
  return said is String ? said : null;
}

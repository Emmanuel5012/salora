import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import 'package:salora_core/theme.dart';

import '../models.dart';
import '../motion.dart';
import '../parts.dart';
import '../patient_api.dart';
import '../session.dart';
import '../words.dart';
import 'find.dart';
import 'visits.dart';

/// Where the app opens: the next visit, a search, the main kinds of care, and places the Salora team has checked. Nothing here needs an account.
class HomeScreen extends StatefulWidget {
  const HomeScreen({super.key, required this.shown, required this.onRecords, required this.onVisits, required this.onAccount});

  /// False while another tab is open. Coming back asks again for the next visit.
  final bool shown;
  final ValueChanged<int> onRecords;
  final VoidCallback onVisits, onAccount;

  @override
  State<HomeScreen> createState() => _HomeScreenState();
}

class _HomeScreenState extends State<HomeScreen> {
  List<Facility>? _places;
  bool _placesFailed = false;

  String? _token;
  Visit? _next;
  bool _asking = false, _failed = false;
  int _turn = 0;

  PatientApi get _api => context.read<PatientApi>();

  @override
  void initState() {
    super.initState();
    _loadPlaces();
  }

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    final token = context.watch<PatientSession>().api.token;
    if (token == _token) return;
    _token = token;
    _next = null;                        // never somebody else's visit
    _loadNext();
  }

  @override
  void didUpdateWidget(HomeScreen old) {
    super.didUpdateWidget(old);
    if (widget.shown && !old.shown) _loadNext();
  }

  Future<void> _loadPlaces() async {
    try {
      final r = await _api.search(only: const {'verified'});
      if (mounted) {
        setState(() {
          _places = r.items.take(3).toList();
          _placesFailed = false;
        });
      }
    } catch (_) {
      if (mounted) setState(() => _placesFailed = true);
    }
  }

  Future<void> _loadNext() async {
    final mine = ++_turn;
    if (_token == null) {
      _asking = _failed = false;
      return;
    }
    _asking = true;
    try {
      final r = await _api.visits();
      if (mounted && mine == _turn) {
        setState(() {
          _next = comingUp(r.items).firstOrNull;
          _asking = _failed = false;
        });
      }
    } catch (_) {
      if (mounted && mine == _turn) {
        setState(() {
          _asking = false;
          _failed = true;
        });
      }
    }
  }

  Future<void> _find({FindKind kind = FindKind.places, bool typing = false, Set<String> only = const {}}) async {
    await open<void>(context, FindScreen(kind: kind, typing: typing, only: only));
    if (mounted) await _loadNext();      // a time may have been booked on the way
  }

  @override
  Widget build(BuildContext context) {
    final signedIn = _token != null;
    final places = _places;
    return AnnotatedRegion<SystemUiOverlayStyle>(
      value: SystemUiOverlayStyle.light,
      child: LayoutBuilder(builder: (context, box) {
        final side = sideOf(box);
        Widget inset(Widget w) => Padding(padding: EdgeInsets.symmetric(horizontal: side), child: w);
        return UnderStatusBar(child: RefreshIndicator(
          onRefresh: () => Future.wait([_loadPlaces(), _loadNext()]),
          child: ListView(physics: const AlwaysScrollableScrollPhysics(), padding: const EdgeInsets.only(bottom: 24), children: [
            _Top(side: side, onSearch: () => _find(typing: true)),
            const SizedBox(height: 16),
            if (signedIn && _next == null && _asking) inset(const _Waiting()),
            if (_next case final next?) ...[
              inset(HeadingWith('Your next visit', more: 'See all', onMore: widget.onVisits)),
              inset(VisitCard(next, _loadNext, first: true, discreet: true)),
            ],
            if (signedIn && _failed && _next == null) inset(_Again('Your next visit could not be loaded.', _loadNext)),
            if (signedIn) ...[inset(_Records(widget.onRecords)), const SizedBox(height: 12)],
            inset(const EmergencyNote()),
            inset(const Heading('What do you need today?')),
            inset(_Kinds(onChosen: (k) => _find(kind: k))),
            if (places == null && !_placesFailed) ...[inset(const Heading('Verified places')), inset(const Breathing(child: Placeholders()))],
            if (_placesFailed) inset(_Again('Places could not be loaded.', _loadPlaces)),
            if (places != null && places.isNotEmpty) ...[
              inset(HeadingWith('Verified places', more: 'See all', onMore: () => _find(only: const {'verified'}))),
              inset(const Padding(padding: EdgeInsets.only(bottom: 12), child: Text('The Salora team has checked these listings.'))),
              for (final (n, f) in places.indexed) inset(Arrive(key: ValueKey(f.slug), place: n, child: PlaceCard(f, from: 'home', onBack: _loadNext))),
            ],
            inset(const Heading('How booking works')),
            inset(const _How()),
            if (!signedIn) inset(Padding(padding: const EdgeInsets.only(top: 4), child: OutlinedButton(onPressed: widget.onAccount, child: const Text('Sign in or create an account')))),
          ]),
        ));
      }),
    );
  }
}

/// Keeps the phone's clock and battery readable: once the page is scrolled, what slides under them is covered with the colour of the top.
class UnderStatusBar extends StatefulWidget {
  const UnderStatusBar({super.key, required this.child});

  final Widget child;

  @override
  State<UnderStatusBar> createState() => _UnderStatusBarState();
}

class _UnderStatusBarState extends State<UnderStatusBar> {
  bool _covered = false;

  @override
  Widget build(BuildContext context) => NotificationListener<ScrollUpdateNotification>(
        onNotification: (n) {
          final covered = n.metrics.pixels > 0;
          if (n.depth == 0 && n.metrics.axis == Axis.vertical && covered != _covered) setState(() => _covered = covered);
          return false;
        },
        child: Stack(children: [
          widget.child,
          if (_covered) Positioned(top: 0, left: 0, right: 0, height: MediaQuery.paddingOf(context).top, child: const ColoredBox(key: ValueKey('status bar'), color: SaloraColors.indigo)),
        ]),
      );
}

class _Top extends StatelessWidget {
  const _Top({required this.side, required this.onSearch});

  final double side;
  final VoidCallback onSearch;

  @override
  Widget build(BuildContext context) => Container(
        decoration: const BoxDecoration(gradient: SaloraColors.band, borderRadius: BorderRadius.vertical(bottom: Radius.circular(24))),
        child: SafeArea(
          bottom: false,
          child: Padding(
            padding: EdgeInsets.fromLTRB(side, 20, side, 22),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Semantics(header: true, child: Text('Find the right healthcare, wherever you are.', style: Theme.of(context).textTheme.headlineSmall?.copyWith(color: Colors.white, fontWeight: FontWeight.w800, height: 1.2))),
              const SizedBox(height: 16),
              // Looks like the search box it opens: the real one, with its suggestions and filters, has a screen to itself.
              Gives(
                child: Semantics(
                  button: true,
                  child: Material(
                    color: Colors.white,
                    borderRadius: BorderRadius.circular(16),
                    clipBehavior: Clip.antiAlias,
                    child: InkWell(
                      onTap: onSearch,
                      child: const Padding(
                        padding: EdgeInsets.symmetric(horizontal: 16, vertical: 16),
                        child: Row(children: [Icon(Icons.search, color: SaloraColors.brand), SizedBox(width: 12), Expanded(child: Text('Hospital, doctor, medicine or test', style: TextStyle(color: SaloraColors.muted, fontSize: 16)))]),
                      ),
                    ),
                  ),
                ),
              ),
            ]),
          ),
        ),
      );
}

/// The four kinds of care, with the website's pictures. Two and two on a phone, four in a row on a tablet.
class _Kinds extends StatelessWidget {
  const _Kinds({required this.onChosen});

  final ValueChanged<FindKind> onChosen;

  static const _tiles = [
    (FindKind.places, 'reception', 'Hospitals and clinics'),
    (FindKind.doctors, 'doctor', 'Doctors'),
    (FindKind.medicines, 'pharmacy', 'Medicines'),
    (FindKind.tests, 'laboratory', 'Tests and scans'),
  ];

  @override
  Widget build(BuildContext context) => LayoutBuilder(builder: (context, box) {
        final inRow = box.maxWidth >= 600 ? 4 : 2;
        return Column(children: [
          for (var i = 0; i < _tiles.length; i += inRow)
            Padding(
              padding: const EdgeInsets.only(bottom: 12),
              child: IntrinsicHeight(
                child: Row(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                  for (final (n, (kind, photo, label)) in _tiles.skip(i).take(inRow).indexed) ...[
                    if (n > 0) const SizedBox(width: 12),
                    Expanded(child: _tile(context, kind, photo, label)),
                  ],
                ]),
              ),
            ),
        ]);
      });

  Widget _tile(BuildContext context, FindKind kind, String photo, String label) => Gives(
        child: Semantics(
          button: true,
          child: Card(
            margin: EdgeInsets.zero,
            clipBehavior: Clip.antiAlias,
            child: InkWell(
              onTap: () => onChosen(kind),
              child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                SizedBox(height: 92, child: Photo(photo)),
                Padding(padding: const EdgeInsets.all(12), child: Text(label, style: const TextStyle(fontSize: 15, fontWeight: FontWeight.w700, color: SaloraColors.ink))),
              ]),
            ),
          ),
        ),
      );
}

/// The three lists of My records, one press away.
class _Records extends StatelessWidget {
  const _Records(this.onRecords);

  final ValueChanged<int> onRecords;

  @override
  Widget build(BuildContext context) => LayoutBuilder(builder: (context, box) {
        final width = largeText(context) ? box.maxWidth : (box.maxWidth - 16) / 3;
        return Wrap(spacing: 8, runSpacing: 8, children: [
          for (final (n, (icon, label)) in const [(Icons.medication_outlined, 'Prescriptions'), (Icons.receipt_long_outlined, 'Bills'), (Icons.science_outlined, 'Lab results')].indexed)
            SizedBox(
              width: width,
              child: Semantics(
                button: true,
                child: Card(
                  margin: EdgeInsets.zero,
                  clipBehavior: Clip.antiAlias,
                  child: InkWell(
                    onTap: () => onRecords(n),
                    child: Padding(
                      padding: const EdgeInsets.symmetric(vertical: 14, horizontal: 6),
                      child: Column(children: [Icon(icon, color: SaloraColors.brand), const SizedBox(height: 6), Text(label, textAlign: TextAlign.center, style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w600, color: SaloraColors.ink))]),
                    ),
                  ),
                ),
              ),
            ),
        ]);
      });
}

class _How extends StatelessWidget {
  const _How();

  @override
  Widget build(BuildContext context) => Card(
        margin: const EdgeInsets.only(bottom: 12),
        clipBehavior: Clip.antiAlias,
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          const SizedBox(height: 160, child: Photo('phone', align: Alignment(0, -0.7))),
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 4, 16, 16),
            child: Column(children: [
              for (final (n, text) in const ['Find a place and pick a free time.', 'The hospital confirms your booking. You see it here.', 'Go to your visit. Bring your ID.'].indexed) NumberedLine(n + 1, text),
            ]),
          ),
        ]),
      );
}

class _Waiting extends StatelessWidget {
  const _Waiting();

  @override
  Widget build(BuildContext context) => Semantics(
        label: 'Loading your next visit',
        child: Breathing(child: Container(height: 148, margin: const EdgeInsets.only(bottom: 12), decoration: BoxDecoration(color: SaloraColors.brandSoft, borderRadius: BorderRadius.circular(16)))),
      );
}

class _Again extends StatelessWidget {
  const _Again(this.text, this.onAgain);

  final String text;
  final VoidCallback onAgain;

  @override
  Widget build(BuildContext context) => Panel(children: [Text(text), TextButton(onPressed: onAgain, child: const Text('Try again'))]);
}

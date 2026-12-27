import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import 'package:salora_core/money.dart';
import 'package:salora_core/theme.dart';
import 'package:salora_core/ui.dart';

import '../app.dart';
import '../models.dart';
import '../motion.dart';
import '../parts.dart';
import '../patient_api.dart';
import '../words.dart';
import 'facility.dart';

enum FindKind {
  places('Places', Icons.local_hospital_outlined, 'Hospital, town or service', 'place'),
  doctors('Doctors', Icons.medical_services_outlined, 'Doctor or specialty', 'doctor'),
  medicines('Medicines', Icons.medication_outlined, 'Name of the medicine', 'result'),
  tests('Tests', Icons.science_outlined, 'Test, scan or service', 'result');

  const FindKind(this.label, this.icon, this.hint, this.one);

  final String label, hint, one;
  final IconData icon;
}

const _types = {'hospital': 'Hospitals', 'clinic': 'Clinics', 'pharmacy': 'Pharmacies', 'laboratory': 'Laboratories', 'diagnostic': 'Diagnostic centres', 'dental': 'Dental'};
const _only = {
  'bookable': ('Can be booked here', 'Pick a free time in the app'),
  'verified': ('Verified', 'The Salora team has checked the listing'),
  'emergency': ('Emergency services', 'The place says it treats emergencies'),
};
const _categories = {'laboratory': 'Laboratory tests', 'imaging': 'Imaging and scans', 'consultation': 'Consultation', 'maternity': 'Maternity', 'dental': 'Dental', 'surgery': 'Surgery'};

/// Search for places, doctors, medicines and tests. No account is needed.
class FindScreen extends StatefulWidget {
  const FindScreen({super.key, this.kind = FindKind.places, this.typing = false, this.only = const {}});

  final FindKind kind;

  /// Opens with the keyboard up.
  final bool typing;
  final Set<String> only;

  @override
  State<FindScreen> createState() => _FindScreenState();
}

class _FindScreenState extends State<FindScreen> {
  final _text = TextEditingController();
  final _focus = FocusNode();
  Timer? _pause;
  List<Suggestion> _ideas = const [];
  int _ideaTurn = 0;
  List<String> _states = const [];
  late FindKind _kind = widget.kind;
  String? _state, _type, _category;
  late Set<String> _wanted = widget.only;
  List<Object>? _found;
  int _total = 0, _page = 1, _turn = 0;
  String? _error;
  bool _busy = false;

  PatientApi get _api => context.read<PatientApi>();

  @override
  void initState() {
    super.initState();
    _search();
    _loadStates();
  }

  @override
  void dispose() {
    _pause?.cancel();
    _focus.dispose();
    _text.dispose();
    super.dispose();
  }

  Future<void> _loadStates() async {
    try {
      final s = await _api.states();
      if (mounted) setState(() => _states = s);
    } catch (_) {
      // Only the filter is missing; the search itself says what is wrong.
    }
  }

  /// Medicines and tests have no "show everything": the server needs a word, or a kind of test.
  bool get _enough => switch (_kind) {
        FindKind.places || FindKind.doctors => true,
        FindKind.medicines => _text.text.trim().length >= 2,
        FindKind.tests => _text.text.trim().length >= 2 || _category != null,
      };

  Future<Found<Object>> _ask(int page) => switch (_kind) {
        FindKind.places => _api.search(text: _text.text, state: _state, type: _type, only: _wanted, page: page),
        FindKind.doctors => _api.doctors(text: _text.text, state: _state, page: page),
        FindKind.medicines => _api.medicines(text: _text.text, state: _state, page: page),
        FindKind.tests => _api.services(text: _text.text, state: _state, category: _category, page: page),
      };

  /// Asks for suggestions when the typing pauses. Any trouble means no suggestions: the search itself still works.
  void _typed(String text) {
    _pause?.cancel();
    final mine = ++_ideaTurn;
    if (text.trim().length < 2) {
      if (_ideas.isNotEmpty) setState(() => _ideas = const []);
      return;
    }
    _pause = Timer(const Duration(milliseconds: 300), () async {
      try {
        final ideas = await _api.suggest(text, state: _state);
        if (mounted && mine == _ideaTurn) setState(() => _ideas = ideas);
      } catch (_) {
        if (mounted && mine == _ideaTurn) setState(() => _ideas = const []);
      }
    });
  }

  void _doneTyping() {
    _pause?.cancel();
    _ideaTurn++;
    _ideas = const [];
    _focus.unfocus();
  }

  void _submit() {
    setState(_doneTyping);
    _search();
  }

  void _take(Suggestion s) {
    if (s.kind == Suggests.place && s.slug != null) {
      setState(_doneTyping);
      open<void>(context, FacilityScreen(slug: s.slug!, name: s.label));
      return;
    }
    _change(() {
      _doneTyping();
      _kind = switch (s.kind) { Suggests.doctor || Suggests.specialty => FindKind.doctors, Suggests.medicine => FindKind.medicines, Suggests.service => FindKind.tests, _ => FindKind.places };
      _category = null;
      if (s.kind == Suggests.town) {
        _state = s.state;
        _text.text = s.label == s.state ? '' : s.label;
      } else {
        _text.text = s.label;
      }
    }, fresh: true);
  }

  Future<void> _pickState() async {
    final chosen = await showModalBottomSheet<String>(
      context: context,
      showDragHandle: true,
      isScrollControlled: true,
      useSafeArea: true,
      builder: (c) => DraggableScrollableSheet(
        expand: false,
        initialChildSize: 0.7,
        maxChildSize: 0.95,
        builder: (c, scroll) => ListView(controller: scroll, children: [
          const Padding(padding: EdgeInsets.symmetric(horizontal: 16), child: Heading('Where?')),
          for (final s in ['', ..._states])
            ListTile(title: Text(s.isEmpty ? 'All of Nigeria' : s), selected: s == (_state ?? ''), trailing: s == (_state ?? '') ? const Icon(Icons.check) : null, onTap: () => Navigator.of(c).pop(s)),
        ]),
      ),
    );
    if (chosen != null && mounted) _change(() => _state = chosen.isEmpty ? null : chosen);
  }

  Future<void> _pickWanted() async {
    var wanted = _wanted;
    final chosen = await showModalBottomSheet<Set<String>>(
      context: context,
      showDragHandle: true,
      isScrollControlled: true,
      useSafeArea: true,
      builder: (c) => StatefulBuilder(
        builder: (c, change) => SafeArea(
          child: SingleChildScrollView(
            padding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
            child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
              const Heading('Show only places that are'),
              for (final MapEntry(:key, value: (label, about)) in _only.entries)
                SwitchListTile(contentPadding: EdgeInsets.zero, title: Text(label), subtitle: Text(about), value: wanted.contains(key), onChanged: (on) => change(() => wanted = on ? {...wanted, key} : wanted.difference({key}))),
              const SizedBox(height: 12),
              FilledButton(onPressed: () => Navigator.of(c).pop(wanted), child: const Text('Show places')),
              if (wanted.isNotEmpty) TextButton(onPressed: () => Navigator.of(c).pop(const <String>{}), child: const Text('Clear these')),
            ]),
          ),
        ),
      ),
    );
    if (chosen != null && mounted) _change(() => _wanted = chosen);
  }

  Future<void> _search({bool more = false}) async {
    final mine = ++_turn;
    if (!_enough) {
      setState(() {
        _found = null;
        _busy = false;
        _error = null;
      });
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final page = more ? _page + 1 : 1;
      final r = await _ask(page);
      if (!mounted || mine != _turn) return;
      setState(() {
        _found = [if (more) ...?_found, ...r.items];
        _total = r.total;
        _page = page;
      });
    } catch (e) {
      if (mounted && mine == _turn) setState(() => _error = friendlyError(e));
    } finally {
      if (mounted && mine == _turn) setState(() => _busy = false);
    }
  }

  void _change(VoidCallback what, {bool fresh = false}) {
    setState(() {
      what();
      if (fresh) _found = null;             // another kind of thing: the old answers would be wrong
    });
    _search();
  }

  @override
  Widget build(BuildContext context) {
    final found = _found;
    return AnnotatedRegion<SystemUiOverlayStyle>(
      value: SystemUiOverlayStyle.light,
      child: Scaffold(
        body: LayoutBuilder(builder: (context, box) {
          final side = sideOf(box);
          Widget inset(Widget w) => Padding(padding: EdgeInsets.symmetric(horizontal: side), child: w);
          return Column(children: [
            _header(side),
            Expanded(
              child: _ideas.isNotEmpty
                  ? _Ideas(ideas: _ideas, side: side, typed: _text.text.trim(), onTyped: _submit, onTaken: _take)
                  : RefreshIndicator(
                      onRefresh: _search,
                      child: ListView(
                        physics: const AlwaysScrollableScrollPhysics(),
                        keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag,
                        padding: const EdgeInsets.only(top: 12, bottom: 24),
                        children: [
                          inset(_KindBar(chosen: _kind, onChosen: (k) => _change(() => _kind = k, fresh: true))),
                          const SizedBox(height: 8),
                          _filters(side),
                          if (_kind == FindKind.places && _wanted.contains('emergency')) inset(const Padding(padding: EdgeInsets.only(top: 8), child: EmergencyNote())),
                          SizedBox(height: 8, child: _busy && found != null ? inset(const Align(alignment: Alignment.center, child: LinearProgressIndicator())) : null),
                          if (_busy && found == null) inset(const Breathing(child: Placeholders())),
                          if (_error != null) ...[inset(ErrorBanner(_error!)), inset(Align(alignment: Alignment.centerLeft, child: TextButton(onPressed: _search, child: const Text('Try again'))))],
                          if (!_enough)
                            inset(Empty(
                              icon: _kind.icon,
                              title: _kind == FindKind.medicines ? 'Which medicine do you need?' : 'Which test or service do you need?',
                              text: _kind == FindKind.medicines ? 'Type its name above to see which pharmacies report having it.' : 'Type its name above, or choose a kind.',
                            )),
                          if (found != null && _error == null) ...[
                            if (found.isEmpty && !_busy)
                              inset(Empty(icon: Icons.search_off, title: 'Nothing found', text: 'Try another word${_state == null ? '' : ', or all of Nigeria'}.', action: _narrowed ? OutlinedButton(onPressed: _widen, child: const Text('Remove the filters')) : null))
                            else
                              inset(Padding(padding: const EdgeInsets.only(bottom: 8), child: Semantics(liveRegion: true, child: Text('$_total ${_kind.one}${_total == 1 ? '' : 's'}', style: const TextStyle(fontWeight: FontWeight.w600))))),
                            if (_kind == FindKind.medicines && found.isNotEmpty) inset(const Padding(padding: EdgeInsets.only(bottom: 12), child: Text('This is what each pharmacy last reported. Call to confirm before you travel.'))),
                            for (final (n, f) in found.indexed)
                              inset(Arrive(
                                key: ValueKey('${_kind.name}-${f is Facility ? f.slug : n}'),
                                place: n,
                                child: switch (f) {
                                  Facility() => PlaceCard(f, from: 'find'),
                                  Hit(what: final Doctor d) => _DoctorHit(d, f.at),
                                  Hit(what: final Medicine m) => _MedicineHit(m, f.at),
                                  Hit(what: final Service s) => _ServiceHit(s, f.at),
                                  _ => const SizedBox(),
                                },
                              )),
                            if (found.length < _total) inset(OutlinedButton(onPressed: _busy ? null : () => _search(more: true), child: const Text('Show more'))),
                          ],
                        ],
                      ),
                    ),
            ),
          ]);
        }),
      ),
    );
  }

  bool get _narrowed => _state != null || (_kind == FindKind.places && (_type != null || _wanted.isNotEmpty)) || (_kind == FindKind.tests && _category != null);

  void _widen() => _change(() {
        _state = _type = _category = null;
        _wanted = const {};
      });

  Widget _header(double side) => Container(
        decoration: const BoxDecoration(gradient: SaloraColors.band, borderRadius: BorderRadius.vertical(bottom: Radius.circular(20))),
        child: SafeArea(
          bottom: false,
          child: Padding(
            padding: EdgeInsets.fromLTRB(side - 12, 10, side, 14),
            child: Row(children: [
              const BackButton(color: Colors.white),
              const SizedBox(width: 4),
              Expanded(
                child: TextField(
                  controller: _text,
                  focusNode: _focus,
                  autofocus: widget.typing,
                  textInputAction: TextInputAction.search,
                  onChanged: _typed,
                  onSubmitted: (_) => _submit(),
                  decoration: InputDecoration(
                    hintText: _kind.hint,
                    filled: true,
                    fillColor: Colors.white,
                    suffixIcon: ListenableBuilder(
                      listenable: _text,
                      builder: (_, __) => _text.text.isEmpty
                          ? IconButton(icon: const Icon(Icons.search), color: SaloraColors.brand, tooltip: 'Search', onPressed: _submit)
                          : IconButton(
                              icon: const Icon(Icons.close),
                              tooltip: 'Clear',
                              onPressed: () {
                                _text.clear();
                                _submit();
                              }),
                    ),
                  ),
                ),
              ),
            ]),
          ),
        ),
      );

  /// Where, and what narrows this kind of thing, in one row that slides sideways.
  Widget _filters(double side) => SingleChildScrollView(
        scrollDirection: Axis.horizontal,
        padding: EdgeInsets.symmetric(horizontal: side),
        child: Row(children: [
          for (final chip in [
            if (_states.isNotEmpty) ActionChip(avatar: const Icon(Icons.location_on_outlined, size: 18), label: Text(_state ?? 'All of Nigeria'), onPressed: _pickState),
            if (_kind == FindKind.places) ...[
              ActionChip(avatar: const Icon(Icons.tune, size: 18), label: Text(_wanted.isEmpty ? 'Filters' : 'Filters: ${_wanted.length} on'), onPressed: _pickWanted),
              for (final MapEntry(:key, :value) in _types.entries) FilterChip(label: Text(value), selected: _type == key, onSelected: (_) => _change(() => _type = _type == key ? null : key)),
            ],
            if (_kind == FindKind.tests)
              for (final MapEntry(:key, :value) in _categories.entries) FilterChip(label: Text(value), selected: _category == key, onSelected: (_) => _change(() => _category = _category == key ? null : key)),
          ])
            Padding(padding: const EdgeInsets.only(right: 8), child: chip),
        ]),
      );
}

/// What the words typed so far could mean. Choosing one searches for exactly that.
class _Ideas extends StatelessWidget {
  const _Ideas({required this.ideas, required this.side, required this.typed, required this.onTyped, required this.onTaken});

  final List<Suggestion> ideas;
  final double side;
  final String typed;
  final VoidCallback onTyped;
  final ValueChanged<Suggestion> onTaken;

  @override
  Widget build(BuildContext context) => ListView(
        keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag,
        padding: EdgeInsets.symmetric(vertical: 8, horizontal: side - 16),
        children: [
          ListTile(leading: const Icon(Icons.search, color: SaloraColors.brand), title: Text('Search for "$typed"'), onTap: onTyped),
          for (final s in ideas)
            ListTile(
              leading: Icon(switch (s.kind) { Suggests.place => Icons.local_hospital_outlined, Suggests.doctor || Suggests.specialty => Icons.medical_services_outlined, Suggests.medicine => Icons.medication_outlined, Suggests.service => Icons.science_outlined, Suggests.town => Icons.location_on_outlined }, color: SaloraColors.brand),
              title: Text(s.label),
              subtitle: s.detail.isEmpty ? null : Text(s.detail),
              onTap: () => onTaken(s),
            ),
        ],
      );
}

/// Four in a row, or two and two when the phone's text is large.
class _KindBar extends StatelessWidget {
  const _KindBar({required this.chosen, required this.onChosen});

  final FindKind chosen;
  final ValueChanged<FindKind> onChosen;

  @override
  Widget build(BuildContext context) => LayoutBuilder(builder: (context, box) {
        final inRow = MediaQuery.textScalerOf(context).scale(13) > 16 || box.maxWidth < 320 ? 2 : 4;
        final width = (box.maxWidth - 8 * (inRow - 1)) / inRow;
        return Wrap(spacing: 8, runSpacing: 8, children: [
          for (final k in FindKind.values)
            SizedBox(
              width: width,
              child: Semantics(
                button: true,
                selected: k == chosen,
                child: Material(
                  color: k == chosen ? SaloraColors.brand : Colors.white,
                  shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16), side: BorderSide(color: k == chosen ? SaloraColors.brand : SaloraColors.line)),
                  clipBehavior: Clip.antiAlias,
                  child: InkWell(
                    onTap: k == chosen ? null : () => onChosen(k),
                    child: Padding(
                      padding: const EdgeInsets.symmetric(vertical: 10, horizontal: 4),
                      child: Column(children: [
                        Icon(k.icon, color: k == chosen ? Colors.white : SaloraColors.brand),
                        const SizedBox(height: 6),
                        Text(k.label, textAlign: TextAlign.center, style: TextStyle(fontSize: 13, fontWeight: FontWeight.w600, color: k == chosen ? Colors.white : SaloraColors.ink)),
                      ]),
                    ),
                  ),
                ),
              ),
            ),
        ]);
      });
}

Future<void> _open(BuildContext context, Facility f, {String? hero}) => open<void>(context, FacilityScreen(slug: f.slug, name: f.name, seen: f, hero: hero));

class PlaceCard extends StatelessWidget {
  const PlaceCard(this.f, {super.key, required this.from, this.onBack});

  final Facility f;

  /// The list it is in: the letters travel from there to the place's own page.
  final String from;
  final VoidCallback? onBack;

  @override
  Widget build(BuildContext context) {
    final today = f.verified ? hoursToday(f.hours) : null;       // unchecked hours are not repeated
    final hero = '$from-${f.slug}';
    return Gives(
        child: Panel(
            onTap: () async {
              await _open(context, f, hero: hero);
              onBack?.call();
            },
            children: [
      TitleRow(leading: Hero(tag: hero, child: Initials(f.name)), title: f.name, subtitle: '${typeLabel(f.type)} · ${f.place}'),
      Padding(padding: const EdgeInsets.only(top: 12), child: FacilityPills(f)),
      if (f.summary != null) Padding(padding: const EdgeInsets.only(top: 10), child: Text(f.summary!)),
      if (f.serviceNames.isNotEmpty) IconLine(Icons.medical_information_outlined, f.serviceNames.join(', ')),
      if (today != null) IconLine(Icons.schedule, 'Today: $today'),
      if (f.consultationFrom != null) IconLine(Icons.payments_outlined, 'Consultation from ${formatNaira(f.consultationFrom!)}'),
    ]));
  }
}

/// Where something found is offered, and whether that listing has been checked.
class _At extends StatelessWidget {
  const _At(this.at);

  final Facility at;

  @override
  Widget build(BuildContext context) => Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        IconLine(Icons.location_on_outlined, '${at.name}, ${at.place}'),
        Padding(padding: const EdgeInsets.only(top: 10), child: VerifiedPill(at.verified)),
      ]);
}

class _DoctorHit extends StatelessWidget {
  const _DoctorHit(this.d, this.at);

  final Doctor d;
  final Facility at;

  @override
  Widget build(BuildContext context) => Panel(onTap: () => _open(context, at), children: [DoctorDetails(d), _At(at)]);
}

class _MedicineHit extends StatelessWidget {
  const _MedicineHit(this.m, this.at);

  final Medicine m;
  final Facility at;

  @override
  Widget build(BuildContext context) {
    final (label, tone) = stock(m.availability);
    return Panel(children: [
      TitleRow(leading: const ToneIcon(Icons.medication_outlined, SaloraColors.accent), title: m.name, subtitle: 'Reported ${howLongAgo(m.asOf)}'),
      const SizedBox(height: 10),
      Wrap(spacing: 8, runSpacing: 6, children: [Pill(label, tone), if (m.needsPrescription) const Pill('Prescription needed', SaloraColors.info)]),
      _At(at),
      if (at.phone != null)
        Padding(padding: const EdgeInsets.only(top: 12), child: OutlinedButton.icon(icon: const Icon(Icons.call_outlined), label: Text('Call ${at.phone}'), onPressed: () => openOutside(Uri(scheme: 'tel', path: at.phone)))),
    ]);
  }
}

class _ServiceHit extends StatelessWidget {
  const _ServiceHit(this.s, this.at);

  final Service s;
  final Facility at;

  @override
  Widget build(BuildContext context) => Panel(onTap: () => _open(context, at), children: [ServiceDetails(s), _At(at)]);
}

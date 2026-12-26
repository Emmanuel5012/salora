import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import 'package:salora_core/money.dart';
import 'package:salora_core/theme.dart';
import 'package:salora_core/ui.dart';

import '../app.dart';
import '../models.dart';
import '../parts.dart';
import '../patient_api.dart';
import '../words.dart';
import 'facility.dart';

enum _Kind {
  places('Places', Icons.local_hospital_outlined, 'Hospital, town or service', 'place'),
  doctors('Doctors', Icons.medical_services_outlined, 'Doctor or specialty', 'doctor'),
  medicines('Medicines', Icons.medication_outlined, 'Name of the medicine', 'result'),
  tests('Tests', Icons.science_outlined, 'Test, scan or service', 'result');

  const _Kind(this.label, this.icon, this.hint, this.one);

  final String label, hint, one;
  final IconData icon;
}

const _types = {'hospital': 'Hospitals', 'clinic': 'Clinics', 'pharmacy': 'Pharmacies', 'laboratory': 'Laboratories', 'diagnostic': 'Diagnostic centres', 'dental': 'Dental'};
const _only = {'bookable': 'Can be booked here', 'verified': 'Verified', 'emergency': 'Emergency services'};
const _categories = {'laboratory': 'Laboratory tests', 'imaging': 'Imaging and scans', 'consultation': 'Consultation', 'maternity': 'Maternity', 'dental': 'Dental', 'surgery': 'Surgery'};

/// Search for places, doctors, medicines and tests. No account is needed.
class FindScreen extends StatefulWidget {
  const FindScreen({super.key});

  @override
  State<FindScreen> createState() => _FindScreenState();
}

class _FindScreenState extends State<FindScreen> {
  final _text = TextEditingController();
  List<String> _states = const [];
  _Kind _kind = _Kind.places;
  String? _state, _type, _category;
  Set<String> _wanted = const {};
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
        _Kind.places || _Kind.doctors => true,
        _Kind.medicines => _text.text.trim().length >= 2,
        _Kind.tests => _text.text.trim().length >= 2 || _category != null,
      };

  Future<Found<Object>> _ask(int page) => switch (_kind) {
        _Kind.places => _api.search(text: _text.text, state: _state, type: _type, only: _wanted, page: page),
        _Kind.doctors => _api.doctors(text: _text.text, state: _state, page: page),
        _Kind.medicines => _api.medicines(text: _text.text, state: _state, page: page),
        _Kind.tests => _api.services(text: _text.text, state: _state, category: _category, page: page),
      };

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
    Widget inset(Widget w) => Padding(padding: const EdgeInsets.symmetric(horizontal: 16), child: w);
    return AnnotatedRegion<SystemUiOverlayStyle>(
      value: SystemUiOverlayStyle.light,
      child: Scaffold(
        body: RefreshIndicator(
          onRefresh: _search,
          child: ListView(
            physics: const AlwaysScrollableScrollPhysics(),
            padding: const EdgeInsets.only(bottom: 16),
            children: [
              _header(context),
              const SizedBox(height: 16),
              inset(_KindTiles(chosen: _kind, onChosen: (k) => _change(() => _kind = k, fresh: true))),
              const SizedBox(height: 12),
              if (_kind == _Kind.places) ...[
                _ChipRow(options: _types, chosen: {if (_type != null) _type!}, all: 'All', onTap: (t) => _change(() => _type = t)),
                _ChipRow(options: _only, chosen: _wanted, onTap: (o) => _change(() => _wanted = _wanted.contains(o) ? _wanted.difference({o}) : {..._wanted, o!})),
              ],
              if (_kind == _Kind.tests) _ChipRow(options: _categories, chosen: {if (_category != null) _category!}, onTap: (c) => _change(() => _category = _category == c ? null : c)),
              const SizedBox(height: 8),
              if (_kind == _Kind.places) inset(const EmergencyNote()),
              if (_busy && found != null) inset(const LinearProgressIndicator()),
              if (_busy && found == null) inset(const Placeholders()),
              if (_error != null) ...[inset(ErrorBanner(_error!)), inset(Align(alignment: Alignment.centerLeft, child: TextButton(onPressed: _search, child: const Text('Try again'))))],
              if (!_enough)
                inset(Empty(
                  icon: _kind.icon,
                  title: _kind == _Kind.medicines ? 'Which medicine do you need?' : 'Which test or service do you need?',
                  text: _kind == _Kind.medicines ? 'Type its name above to see which pharmacies report having it.' : 'Type its name above, or choose a kind.',
                )),
              if (found != null && _error == null) ...[
                if (found.isEmpty && !_busy)
                  inset(Empty(icon: Icons.search_off, title: 'Nothing found', text: 'Try another word${_state == null ? '' : ', or all of Nigeria'}.'))
                else
                  inset(Padding(padding: const EdgeInsets.symmetric(vertical: 8), child: Semantics(liveRegion: true, child: Text('$_total ${_kind.one}${_total == 1 ? '' : 's'}', style: const TextStyle(fontWeight: FontWeight.w600))))),
                if (_kind == _Kind.medicines && found.isNotEmpty) inset(const Padding(padding: EdgeInsets.only(bottom: 12), child: Text('This is what each pharmacy last reported. Call to confirm before you travel.'))),
                for (final f in found)
                  inset(switch (f) {
                    Facility() => _PlaceCard(f),
                    Hit(what: final Doctor d) => _DoctorHit(d, f.at),
                    Hit(what: final Medicine m) => _MedicineHit(m, f.at),
                    Hit(what: final Service s) => _ServiceHit(s, f.at),
                    _ => const SizedBox(),
                  }),
                if (found.length < _total) inset(OutlinedButton(onPressed: _busy ? null : () => _search(more: true), child: const Text('Show more'))),
              ],
            ],
          ),
        ),
      ),
    );
  }

  Widget _header(BuildContext context) => Container(
        decoration: const BoxDecoration(gradient: SaloraColors.band, borderRadius: BorderRadius.vertical(bottom: Radius.circular(24))),
        child: SafeArea(
          bottom: false,
          child: Padding(
            padding: const EdgeInsets.fromLTRB(16, 20, 16, 20),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Semantics(header: true, child: Text('Find the right healthcare, wherever you are.', style: Theme.of(context).textTheme.headlineSmall?.copyWith(color: Colors.white, fontWeight: FontWeight.w800, height: 1.2))),
              const SizedBox(height: 16),
              Container(
                padding: const EdgeInsets.all(12),
                decoration: BoxDecoration(color: Colors.white, borderRadius: BorderRadius.circular(18)),
                child: Column(children: [
                  TextField(
                    controller: _text,
                    textInputAction: TextInputAction.search,
                    onSubmitted: (_) => _search(),
                    decoration: InputDecoration(labelText: _kind.hint, suffixIcon: IconButton(icon: const Icon(Icons.search), color: SaloraColors.brand, tooltip: 'Search', onPressed: _search)),
                  ),
                  if (_states.isNotEmpty)
                    Padding(
                      padding: const EdgeInsets.only(top: 12),
                      child: DropdownButtonFormField<String?>(
                        value: _state,
                        isExpanded: true,
                        decoration: const InputDecoration(labelText: 'State'),
                        items: [const DropdownMenuItem(value: null, child: Text('All of Nigeria')), for (final s in _states) DropdownMenuItem(value: s, child: Text(s))],
                        onChanged: (s) => _change(() => _state = s),
                      ),
                    ),
                ]),
              ),
            ]),
          ),
        ),
      );
}

/// Four in a row, or two and two when the phone's text is large.
class _KindTiles extends StatelessWidget {
  const _KindTiles({required this.chosen, required this.onChosen});

  final _Kind chosen;
  final ValueChanged<_Kind> onChosen;

  @override
  Widget build(BuildContext context) => LayoutBuilder(builder: (context, box) {
        final inRow = MediaQuery.textScalerOf(context).scale(13) > 16 || box.maxWidth < 320 ? 2 : 4;
        final width = (box.maxWidth - 8 * (inRow - 1)) / inRow;
        return Wrap(spacing: 8, runSpacing: 8, children: [
          for (final k in _Kind.values)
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
                      padding: const EdgeInsets.symmetric(vertical: 12, horizontal: 4),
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

class _ChipRow extends StatelessWidget {
  const _ChipRow({required this.options, required this.chosen, required this.onTap, this.all});

  final Map<String, String> options;
  final Set<String> chosen;
  final ValueChanged<String?> onTap;

  /// The word for "no choice", when that is a choice of its own.
  final String? all;

  @override
  Widget build(BuildContext context) => SingleChildScrollView(
        scrollDirection: Axis.horizontal,
        padding: const EdgeInsets.symmetric(horizontal: 16),
        child: Row(children: [
          if (all != null) Padding(padding: const EdgeInsets.only(right: 8), child: FilterChip(label: Text(all!), selected: chosen.isEmpty, onSelected: (_) => onTap(null))),
          for (final MapEntry(:key, :value) in options.entries) Padding(padding: const EdgeInsets.only(right: 8), child: FilterChip(label: Text(value), selected: chosen.contains(key), onSelected: (_) => onTap(key))),
        ]),
      );
}

void _open(BuildContext context, Facility f) => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => FacilityScreen(slug: f.slug, name: f.name)));

class _PlaceCard extends StatelessWidget {
  const _PlaceCard(this.f);

  final Facility f;

  @override
  Widget build(BuildContext context) {
    final today = f.verified ? hoursToday(f.hours) : null;       // unchecked hours are not repeated
    return Panel(onTap: () => _open(context, f), children: [
      TitleRow(leading: Initials(f.name), title: f.name, subtitle: '${typeLabel(f.type)} · ${f.place}'),
      Padding(padding: const EdgeInsets.only(top: 12), child: FacilityPills(f)),
      if (f.summary != null) Padding(padding: const EdgeInsets.only(top: 10), child: Text(f.summary!)),
      if (f.serviceNames.isNotEmpty) IconLine(Icons.medical_information_outlined, f.serviceNames.join(', ')),
      if (today != null) IconLine(Icons.schedule, 'Today: $today'),
      if (f.consultationFrom != null) IconLine(Icons.payments_outlined, 'Consultation from ${formatNaira(f.consultationFrom!)}'),
    ]);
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

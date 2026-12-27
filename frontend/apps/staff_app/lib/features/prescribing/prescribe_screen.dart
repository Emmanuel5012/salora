import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';

import '../../core/api_client.dart';
import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../nursing/nursing_repository.dart' show medicineRoutes, routeText;
import '../patients/allergy_box.dart';
import '../patients/patient_repository.dart';
import '../records/records_repository.dart' show humanise;
import '../wards/ward_repository.dart' show ageText;
import 'prescribing_repository.dart';

/// Shortest reason the server accepts for going on although a check found something.
const reasonLength = 15;

const _often = ['once a day', 'twice a day', '3 times a day', 'every 8 hours', 'when needed', 'once only'];

String whoIs(PatientSummary p, DateTime now) => [p.mrn, ageText(p.dateOfBirth, now) ?? '', p.sex].where((w) => w.isNotEmpty).join(' · ');

/// One medicine while it is being written.
class _Line {
  _Line();

  _Line.of(OrderItem i)
      : product = i.productId == null ? null : Product(id: i.productId!, name: i.name, form: i.unit, controlled: i.controlled),
        typed = i.productId == null ? i.name : null,
        route = i.route.isEmpty ? null : i.route {
    dose.text = i.dose;
    often.text = i.frequency;
    days.text = i.days == null ? '' : '${i.days}';
    quantity.text = i.quantity == null ? '' : amount(i.quantity!);
    more.text = i.instructions;
  }

  Product? product;

  /// The name as the doctor typed it, when it is not on the hospital's list.
  String? typed;
  String? route;
  final search = TextEditingController(), dose = TextEditingController(), often = TextEditingController(), days = TextEditingController(), quantity = TextEditingController(), more = TextEditingController();

  List<TextEditingController> get _all => [search, dose, often, days, quantity, more];
  String? get name => product?.written ?? typed;
  bool get controlled => product?.controlled ?? false;

  /// Everything that was chosen and typed, to see whether something would be lost.
  String get said => [name ?? '', route ?? '', for (final c in _all) c.text.trim()].join('|');

  /// What is still missing, or null.
  String? get missing {
    if (name == null) return 'choose the medicine';
    if (dose.text.trim().isEmpty) return 'write the dose';
    if (route == null) return 'choose how it is given';
    if (often.text.trim().isEmpty) return 'write how often';
    if (days.text.isNotEmpty && (_days == null || _days! < 1 || _days! > 365)) return 'days must be 1 to 365';
    if (quantity.text.isNotEmpty && (_quantity == null || _quantity! <= 0)) return 'check the quantity';
    if (controlled && _days == null) return 'write the days';
    if (controlled && _quantity == null) return 'write the quantity';
    return null;
  }

  int? get _days => int.tryParse(days.text.trim());
  double? get _quantity => double.tryParse(quantity.text.trim().replaceAll(',', '.'));

  NewItem get item => NewItem(name: name!, productId: product?.id, dose: dose.text, route: route!, frequency: often.text, days: _days, quantity: _quantity, instructions: more.text);

  void dispose() {
    for (final c in _all) {
      c.dispose();
    }
  }
}

/// Writes a prescription for a visit or for somebody in a bed, a new one instead of [change], or one that the pharmacy refused [again].
///
/// What the patient is allergic to and what they take already is on the page all the time. When one of the server's checks finds something, the doctor
/// changes the prescription or writes why it is right.
class PrescribeScreen extends StatefulWidget {
  const PrescribeScreen({super.key, required this.patient, this.place, this.change, this.again, this.repository, this.now = DateTime.now}) : assert((place == null) != (change == null));

  final PatientSummary patient;
  final PrescribeFor? place;
  final Order? change;

  /// What was refused, to start from. The new prescription stands by itself.
  final Order? again;
  final PrescribingRepository? repository;
  final DateTime Function() now;

  @override
  State<PrescribeScreen> createState() => _PrescribeScreenState();
}

class _PrescribeScreenState extends State<PrescribeScreen> with Busy {
  late final List<_Line> _lines = [for (final i in (widget.change ?? widget.again)?.items ?? const <OrderItem>[]) if (!i.stopped) _Line.of(i)];
  final _why = TextEditingController(), _every = TextEditingController(text: '28');
  int _repeats = 0;
  late final String _before;

  String get _said => ['$_repeats', for (final l in _lines) l.said].join('||');

  /// What the checks found, with the reason the doctor gives for each. It belongs to these medicines: another medicine starts it over.
  final Map<Check, ({List<String> found, TextEditingController reason})> _checks = {};
  final _newest = GlobalKey();

  PrescribingRepository get _repo => widget.repository ?? PrescribingRepository(context.read<Session>().api);
  bool get _changing => widget.change != null;
  bool get _controlled => _lines.any((l) => l.controlled);

  @override
  void initState() {
    super.initState();
    if (_lines.isEmpty) _lines.add(_Line());
    final c = widget.change ?? widget.again;
    if (c != null && c.repeatsLeft > 0) {
      _repeats = c.repeatsLeft;
      _every.text = '${c.repeatEvery ?? 28}';
    }
    _before = _said;
  }

  @override
  void dispose() {
    _forget();
    for (final l in _lines) {
      l.dispose();
    }
    _why.dispose();
    _every.dispose();
    super.dispose();
  }

  void _forget() {
    for (final c in _checks.values) {
      c.reason.dispose();
    }
    _checks.clear();
  }

  void _touched() => setState(() {});

  /// Another medicine: what was found before, and the reasons for it, no longer count.
  void _other(VoidCallback change) => setState(() {
        change();
        _forget();
        problem = null;
      });

  void _remove(_Line l) {
    _other(() => _lines.remove(l));
    WidgetsBinding.instance.addPostFrameCallback((_) => l.dispose());
  }

  String? _missing() {
    for (final (n, l) in _lines.indexed) {
      final m = l.missing;
      if (m != null) return _lines.length == 1 ? '${m[0].toUpperCase()}${m.substring(1)}' : 'Medicine ${n + 1}: $m';
    }
    final every = int.tryParse(_every.text.trim());
    if (_repeats > 0 && !_controlled && (every == null || every < 7 || every > 180)) return 'Days between repeats: 7 to 180';
    if (_changing && _why.text.trim().length < 5) return 'Write why it is changed';
    if (_checks.values.any((c) => c.reason.text.trim().length < reasonLength)) return 'Write why it is right all the same';
    return null;
  }

  Future<void> _send() async {
    Order? made;
    await run(() async => made = await _written());
    final o = made;
    if (o == null || !mounted) return;
    if (o.warnings.isNotEmpty) {
      await showDialog<void>(
        context: context,
        barrierDismissible: false,
        builder: (c) => AlertDialog(
          scrollable: true,
          title: const Text('Prescribed. Please watch for this'),
          content: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [for (final w in o.warnings) IconLine(Icons.compare_arrows, w, tone: SaloraColors.amber)]),
          actions: [FilledButton(onPressed: () => Navigator.of(c).pop(), child: const Text('I have read this'))],
        ),
      );
    }
    if (mounted) Navigator.of(context).pop('${o.title}: ${o.medicines} ${o.items.length == 1 ? 'is' : 'are'} prescribed for ${widget.patient.name}. The pharmacy can see it now.');
  }

  /// The prescription the server wrote, or null when one of its checks found something; that is on the page then.
  Future<Order?> _written() async {
    final items = [for (final l in _lines) l.item], answers = {for (final c in _checks.entries) c.key: c.value.reason.text};
    final repeats = _controlled || widget.place is ForStay ? 0 : _repeats, every = int.tryParse(_every.text.trim());
    try {
      return _changing ? await _repo.change(widget.change!.id, items, reason: _why.text, answers: answers, repeats: repeats, every: every) : await _repo.prescribe(widget.place!, items, answers: answers, repeats: repeats, every: every);
    } on ApiException catch (e) {
      final check = Check.of(e);
      if (check == null || _checks.containsKey(check)) rethrow;                                   // the reason that was given did not settle it
      if (!mounted) return null;
      setState(() => _checks[check] = (found: check.found(e), reason: TextEditingController()));
      // It stands above the button, which moves down: bring it to where the doctor is looking.
      WidgetsBinding.instance.addPostFrameCallback((_) {
        final at = _newest.currentContext;
        if (at != null) Scrollable.ensureVisible(at, alignment: 0.1);
      });
      return null;
    }
  }

  @override
  Widget build(BuildContext context) {
    final now = widget.now(), missing = _missing();
    return Scaffold(
      appBar: AppBar(title: Text(_changing ? 'Change ${widget.change!.title}' : widget.again != null ? 'Prescribe again' : 'Prescribe')),
      body: KeepTyping(
        fields: [_why],
        also: () => _said != _before,
        child: ScreenList(wide: true, children: [
          PatientHeader(name: widget.patient.name, lines: [whoIs(widget.patient, now)]),
          if (widget.again case final o?) Notice('The pharmacy refused ${o.title}${o.rejectedBecause.isEmpty ? '.' : ': ${o.rejectedBecause}'}', icon: Icons.close, tone: SaloraColors.red),
          if (_changing) const Notice('The prescription as it was is cancelled, and stays on record. This one takes its place.', icon: Icons.history, tone: SaloraColors.info),
          Sides(sideFirst: true, main: [
            for (final (n, l) in _lines.indexed)
              _LineCard(
                key: ObjectKey(l),
                line: l,
                number: _lines.length == 1 ? null : n + 1,
                products: _repo.products,
                onTouched: _touched,
                onOther: _other,
                onRemove: _lines.length == 1 ? null : () => _remove(l),
              ),
            if (_lines.length < 20)
              Align(alignment: Alignment.centerLeft, child: Padding(padding: const EdgeInsets.only(bottom: 16), child: OutlinedButton.icon(icon: const Icon(Icons.add), label: const Text('Add another medicine'), onPressed: busy ? null : () => _other(() => _lines.add(_Line()))))),
            if (widget.place is! ForStay) _repeatsPanel(),
            if (_changing) Panel(children: [const PanelTitle('Why it is changed'), TextField(controller: _why, minLines: 1, maxLines: 3, maxLength: 450, onChanged: (_) => _touched(), decoration: const InputDecoration(labelText: 'Reason', counterText: ''))]),
            for (final c in _checks.entries)
              Panel(key: ValueKey(c.key), color: SaloraColors.redSoft, children: [
                Semantics(key: c.key == _checks.keys.last ? _newest : null, liveRegion: true, child: PanelTitle(c.key.title)),
                for (final f in c.value.found) IconLine(Icons.warning_amber_rounded, f, tone: SaloraColors.red),
                const SizedBox(height: 8),
                const Text('Nothing is prescribed yet. Change the prescription above, or write why it is right all the same. The reason is kept with the prescription.'),
                const SizedBox(height: 12),
                TextField(
                  controller: c.value.reason,
                  minLines: 1,
                  maxLines: 4,
                  maxLength: 1000,
                  onChanged: (_) => _touched(),
                  decoration: const InputDecoration(labelText: 'Clinical reason', counterText: '', helperText: 'At least $reasonLength characters'),
                ),
              ]),
            problemBanner(),
            Align(
              alignment: Alignment.centerLeft,
              child: FilledButton.icon(
                icon: busy ? buttonSpinner : const Icon(Icons.check),
                label: Text(missing ?? (_checks.isNotEmpty ? 'Prescribe all the same' : _changing ? 'Replace the prescription' : _lines.length == 1 ? 'Prescribe' : 'Prescribe ${_lines.length} medicines')),
                onPressed: busy || missing != null ? null : _send,
              ),
            ),
          ], side: [
            AllergyBox(widget.patient.id, givingMedicine: true),
            TakenNow(patientId: widget.patient.id, repository: _repo, except: widget.change?.id),
          ]),
        ]),
      ),
    );
  }

  Widget _repeatsPanel() => Panel(children: [
        const PanelTitle('Repeats'),
        if (_controlled)
          const Text('A controlled medicine cannot be repeated. It needs a new prescription each time.')
        else ...[
          const SizedBox(height: 8),
          Pair(
            DropdownButtonFormField<int>(
              value: _repeats,
              isExpanded: true,
              decoration: const InputDecoration(labelText: 'The pharmacy may give it again'),
              items: [for (var n = 0; n <= 11; n++) DropdownMenuItem(value: n, child: Text(n == 0 ? 'No, only once' : n == 1 ? '1 more time' : '$n more times'))],
              onChanged: (v) => setState(() => _repeats = v ?? 0),
            ),
            _repeats == 0
                ? const SizedBox()
                : TextField(controller: _every, keyboardType: TextInputType.number, inputFormatters: [FilteringTextInputFormatter.digitsOnly, LengthLimitingTextInputFormatter(3)], onChanged: (_) => _touched(), decoration: const InputDecoration(labelText: 'Days between')),
            below: _repeats == 0 ? 0 : 14,
            from: 420,
          ),
        ],
      ]);
}

/// One medicine of the prescription: which one, then how it is taken.
class _LineCard extends StatelessWidget {
  const _LineCard({super.key, required this.line, required this.number, required this.products, required this.onTouched, required this.onOther, this.onRemove});

  final _Line line;
  final int? number;
  final Future<List<Product>> Function(String) products;
  final VoidCallback onTouched;
  final void Function(VoidCallback) onOther;
  final VoidCallback? onRemove;

  @override
  Widget build(BuildContext context) {
    final style = Theme.of(context).textTheme, unit = line.product?.form ?? '';
    return Panel(children: [
      Row(children: [
        Expanded(child: PanelTitle(number == null ? 'Medicine' : 'Medicine $number')),
        if (onRemove != null) IconButton(tooltip: 'Remove ${line.name ?? 'medicine $number'}', icon: const Icon(Icons.delete_outline), onPressed: onRemove),
      ]),
      if (line.name == null)
        _Search(
          controller: line.search,
          products: products,
          onTyped: onTouched,
          onPick: (p) => onOther(() {
            line.product = p;
            line.route ??= medicineRoutes.containsKey(p.route) ? p.route : const ['tablet', 'capsule', 'syrup'].contains(p.form) ? 'oral' : p.form == 'inhaler' ? 'inhaled' : null;
          }),
          onAsWritten: (name) => onOther(() => line.typed = name),
        )
      else ...[
        Wrap(spacing: 8, runSpacing: 4, crossAxisAlignment: WrapCrossAlignment.center, children: [
          Text(line.product?.label ?? line.typed!, style: style.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
          if (line.controlled) const Pill('Controlled', SaloraColors.accent, icon: Icons.lock_outline),
          TextButton(
            onPressed: () => onOther(() {
              line.search.text = line.product?.name ?? line.typed ?? '';
              line.product = null;
              line.typed = null;
            }),
            child: Text('Choose another', semanticsLabel: 'Choose another medicine instead of ${line.name}'),
          ),
        ]),
        if (line.typed != null) const Notice('This is not on the hospital\'s list. Only its name is compared with the allergies, and nobody checks it against other medicines before the pharmacist does.', icon: Icons.info_outline, tone: SaloraColors.amber),
        if (line.controlled) const Padding(padding: EdgeInsets.only(bottom: 8), child: Text('A controlled medicine needs the number of days and the exact quantity.')),
        const SizedBox(height: 12),
        Pair(
          TextField(controller: line.dose, maxLength: 100, onChanged: (_) => onTouched(), decoration: InputDecoration(labelText: 'Dose', counterText: '', hintText: unit == 'tablet' || unit == 'capsule' ? '1 $unit' : 'For example 10 ml')),
          DropdownButtonFormField<String>(
            value: line.route,
            isExpanded: true,
            decoration: const InputDecoration(labelText: 'How it is given'),
            items: [for (final r in medicineRoutes.keys) DropdownMenuItem(value: r, child: Text(humanise(routeText(r)), overflow: TextOverflow.ellipsis))],
            onChanged: (v) {
              line.route = v;
              onTouched();
            },
          ),
          below: 14,
          from: 420,
        ),
        const SizedBox(height: 14),
        TextField(controller: line.often, maxLength: 100, onChanged: (_) => onTouched(), decoration: const InputDecoration(labelText: 'How often', counterText: '', hintText: 'For example every 8 hours, or before meals')),
        const SizedBox(height: 8),
        Choices(
          options: [for (final o in _often) (o, o)],
          value: line.often.text,
          onChanged: (o) {
            line.often.text = o;
            onTouched();
          },
        ),
        const SizedBox(height: 8),
        Pair(
          TextField(
            controller: line.days,
            keyboardType: TextInputType.number,
            inputFormatters: [FilteringTextInputFormatter.digitsOnly, LengthLimitingTextInputFormatter(3)],
            onChanged: (_) => onTouched(),
            decoration: InputDecoration(labelText: line.controlled ? 'For how many days' : 'For how many days (optional)'),
          ),
          TextField(
            controller: line.quantity,
            keyboardType: const TextInputType.numberWithOptions(decimal: true),
            inputFormatters: [FilteringTextInputFormatter.allow(RegExp('[0-9.,]')), LengthLimitingTextInputFormatter(9)],
            onChanged: (_) => onTouched(),
            decoration: InputDecoration(
              labelText: 'Quantity to give out${unit.isEmpty || unit == 'other' ? '' : ' ($unit)'}',
              helperText: line.quantity.text.isEmpty ? 'Without it the pharmacy cannot give it out.' : null,
              helperMaxLines: 2,
            ),
          ),
          below: 14,
          from: 420,
        ),
        const SizedBox(height: 14),
        TextField(controller: line.more, minLines: 1, maxLines: 3, maxLength: 500, onChanged: (_) => onTouched(), decoration: const InputDecoration(labelText: 'Instructions for the patient (optional)', counterText: '', hintText: 'For example after food')),
      ],
    ]);
  }
}

/// Finds a medicine on the hospital's list while the name is being typed. One that is not on it can be prescribed as it is written.
class _Search extends StatefulWidget {
  const _Search({required this.controller, required this.products, required this.onTyped, required this.onPick, required this.onAsWritten});

  final TextEditingController controller;
  final Future<List<Product>> Function(String) products;
  final VoidCallback onTyped;
  final ValueChanged<Product> onPick;
  final ValueChanged<String> onAsWritten;

  @override
  State<_Search> createState() => _SearchState();
}

class _SearchState extends State<_Search> {
  static const _shown = 8;

  Timer? _wait;
  int _turn = 0;
  List<Product>? _found;
  String? _error;

  String get _words => widget.controller.text.trim();

  @override
  void initState() {
    super.initState();
    if (_words.length >= 2) _look();
  }

  @override
  void dispose() {
    _wait?.cancel();
    super.dispose();
  }

  void _typed(String _) {
    widget.onTyped();
    _wait?.cancel();
    _turn++;                                            // an answer that is still on its way belongs to other letters
    setState(() => _found = _error = null);
    if (_words.length >= 2) _wait = Timer(const Duration(milliseconds: 300), _look);
  }

  Future<void> _look() async {
    final mine = ++_turn;
    try {
      final found = await widget.products(_words);
      if (mounted && mine == _turn) setState(() => _found = found);
    } catch (e) {
      if (mounted && mine == _turn) setState(() => _error = friendlyError(e));
    }
  }

  @override
  Widget build(BuildContext context) {
    final found = _found, words = _words;
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      TextField(
        controller: widget.controller,
        maxLength: 255,
        onChanged: _typed,
        decoration: const InputDecoration(labelText: 'Name of the medicine', hintText: 'Type two letters or more', prefixIcon: Icon(Icons.search), counterText: ''),
      ),
      if (_error != null) Padding(padding: const EdgeInsets.only(top: 8), child: ErrorBanner('The hospital\'s list could not be searched. $_error')),
      if (words.length >= 2 && found == null && _error == null) const Padding(padding: EdgeInsets.only(top: 12), child: LoadingLines(bare: true)),
      if (found != null) ...[
        const SizedBox(height: 4),
        for (final p in found.take(_shown))
          Material(
            type: MaterialType.transparency,
            child: ListTile(
              contentPadding: const EdgeInsets.symmetric(horizontal: 8),
              leading: const Icon(Icons.medication_outlined, color: SaloraColors.brand),
              title: Text(p.label),
              subtitle: p.brand.isEmpty && !p.controlled ? null : Text([if (p.brand.isNotEmpty) p.brand, if (p.controlled) 'Controlled'].join(' · ')),
              onTap: () => widget.onPick(p),
            ),
          ),
        if (found.isEmpty) const Padding(padding: EdgeInsets.symmetric(vertical: 8), child: Text('Nothing on the hospital\'s list has this name.')),
        if (found.length > _shown) Padding(padding: const EdgeInsets.symmetric(vertical: 8), child: Text('${found.length - _shown} more. Type more letters to see them.', style: const TextStyle(color: SaloraColors.muted))),
      ],
      if (words.length >= 2 && (found != null || _error != null))
        Align(alignment: Alignment.centerLeft, child: TextButton(onPressed: () => widget.onAsWritten(words), child: Text('Prescribe "$words" as written'))),
    ]);
  }
}

/// What the patient takes already, as far as this hospital knows. It says so when that could not be read: an empty place could be mistaken for "nothing".
class TakenNow extends StatefulWidget {
  const TakenNow({super.key, required this.patientId, required this.repository, this.except});

  final String patientId;
  final PrescribingRepository repository;

  /// The prescription that is being replaced.
  final String? except;

  @override
  State<TakenNow> createState() => _TakenNowState();
}

/// Kept while the page is open: scrolling away and back must not turn a list that is known into "Checking" again.
class _TakenNowState extends State<TakenNow> with AutomaticKeepAliveClientMixin {
  @override
  bool get wantKeepAlive => true;

  List<Order>? _list;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final list = await widget.repository.of(widget.patientId);
      if (mounted) setState(() => _list = list);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  @override
  Widget build(BuildContext context) {
    super.build(context);
    final list = _list;
    final now = [for (final o in list ?? const <Order>[]) if (o.id != widget.except) for (final i in o.items) if (i.current) (o, i)];
    return Panel(children: [
      const PanelTitle('Takes already'),
      if (_error != null)
        ErrorBanner('What the patient takes could not be loaded. $_error')
      else if (list == null)
        const LoadingLines(bare: true)
      else ...[
        if (now.isEmpty) const Text('Nothing that was prescribed at this hospital.'),
        for (final (o, i) in now) IconLine(Icons.medication_outlined, [i.name, [i.dose, i.frequency].where((w) => w.isNotEmpty).join(', '), [if (o.by.isNotEmpty) o.by, o.title].join(', ')].where((w) => w.isNotEmpty).join('\n')),
        const SizedBox(height: 8),
        const Text('Ask what else they take. Medicines from other hospitals and shops are not listed here.', style: TextStyle(color: SaloraColors.muted)),
      ],
    ]);
  }
}

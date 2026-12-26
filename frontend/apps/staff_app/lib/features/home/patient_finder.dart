import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../patients/patient_repository.dart';

/// Either a patient, or a line saying why there is none.
class _Hit {
  const _Hit(this.patient, [this.says = '']);

  final PatientSummary? patient;
  final String says;
}

/// Finds a patient from anywhere in the workspace: type, move with the arrow keys, open with Enter.
class PatientFinder extends StatefulWidget {
  const PatientFinder({super.key, required this.focus, required this.onPatient});

  final FocusNode focus;
  final ValueChanged<PatientSummary> onPatient;

  @override
  State<PatientFinder> createState() => _PatientFinderState();
}

class _PatientFinderState extends State<PatientFinder> {
  final _text = TextEditingController();
  List<_Hit> _hits = const [];
  String _answered = '';                                    // the words [_hits] belong to
  final _searching = ValueNotifier(false);
  int _turn = 0;

  @override
  void dispose() {
    _text.dispose();
    _searching.dispose();
    super.dispose();
  }

  Future<List<_Hit>> _search(String typed) async {
    final mine = ++_turn;                                   // only the newest answer counts
    final text = typed.trim();
    if (text.length < 2) {
      _searching.value = false;
      return _hits = const [];
    }
    _searching.value = true;
    await Future<void>.delayed(const Duration(milliseconds: 300));
    if (!mounted || mine != _turn) return _hits;
    List<_Hit> found;
    try {
      final people = await PatientRepository(context.read<Session>().api).search(text);
      found = people.isEmpty ? const [_Hit(null, 'No matching patients. Check the spelling, or try the MRN or phone number.')] : [for (final p in people.take(8)) _Hit(p)];
    } catch (e) {
      found = [_Hit(null, friendlyError(e))];
    }
    if (!mounted || mine != _turn) return _hits;
    _searching.value = false;
    _answered = text;
    return _hits = found;
  }

  /// Enter opens the marked patient, but only one found with the words now in the box. While the answer is on its way the list on screen can still be
  /// that of the words before, and opening it would open somebody else's record.
  void _enter(VoidCallback choose) {
    if (_text.text.trim() == _answered && _hits.any((h) => h.patient != null)) choose();
  }

  void _chosen(_Hit h) {
    _text.clear();
    if (h.patient == null) return;
    widget.focus.unfocus();
    widget.onPatient(h.patient!);
  }

  @override
  Widget build(BuildContext context) => LayoutBuilder(
        builder: (context, box) => RawAutocomplete<_Hit>(
          textEditingController: _text,
          focusNode: widget.focus,
          displayStringForOption: (h) => h.patient?.name ?? '',
          optionsBuilder: (v) => _search(v.text),
          onSelected: _chosen,
          fieldViewBuilder: (context, controller, focus, submit) => TextField(
            controller: controller,
            focusNode: focus,
            onSubmitted: (_) => _enter(submit),
            onEditingComplete: controller.clearComposing,   // stay in the box: the list closes when it is left
            textInputAction: TextInputAction.search,
            decoration: InputDecoration(
              isDense: true,
              fillColor: SaloraColors.page,
              prefixIcon: const Icon(Icons.search),
              hintText: 'Find a patient: name, MRN or phone',
              suffixIcon: Padding(
                padding: const EdgeInsets.only(right: 12),
                child: Align(
                  widthFactor: 1,
                  child: ValueListenableBuilder(
                    valueListenable: _searching,
                    builder: (context, busy, _) => ExcludeSemantics(excluding: !busy, child: Text(busy ? 'Searching…' : 'Ctrl K', style: const TextStyle(fontSize: 12, color: SaloraColors.muted))),
                  ),
                ),
              ),
            ),
          ),
          optionsViewBuilder: (context, choose, hits) => Align(
            alignment: Alignment.topLeft,
            child: Padding(
              padding: const EdgeInsets.only(top: 6),
              child: Material(
                elevation: 8,
                shadowColor: const Color(0x552D2C72),
                borderRadius: BorderRadius.circular(12),
                clipBehavior: Clip.antiAlias,
                child: ConstrainedBox(
                  constraints: BoxConstraints(maxHeight: 460, maxWidth: box.maxWidth, minWidth: box.maxWidth),
                  child: ListView(padding: const EdgeInsets.symmetric(vertical: 6), shrinkWrap: true, children: [for (final (i, h) in hits.indexed) _line(context, h, AutocompleteHighlightedOption.of(context) == i, () => choose(h))]),
                ),
              ),
            ),
          ),
        ),
      );

  Widget _line(BuildContext context, _Hit h, bool on, VoidCallback choose) {
    final p = h.patient;
    if (p == null) return Semantics(liveRegion: true, child: Padding(padding: const EdgeInsets.all(16), child: Text(h.says)));
    final age = p.ageOn(DateTime.now());
    return Semantics(
      selected: on,
      child: ListTile(
        tileColor: on ? SaloraColors.brandSoft : null,
        leading: SizedBox(width: 40, height: 40, child: FittedBox(child: Initials(p.name, person: true))),
        title: Text(p.name, style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
        subtitle: Text([p.mrn, if (p.dateOfBirth.isNotEmpty) 'born ${p.dateOfBirth}${age == null ? '' : ' ($age y)'}', if (p.sex.isNotEmpty) p.sex].join(' · ')),
        trailing: p.status.isNotEmpty && p.status != 'active' ? Pill(p.status, SaloraColors.red) : null,
        onTap: choose,
      ),
    );
  }
}

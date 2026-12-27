import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/api_client.dart';
import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../nursing/nursing_repository.dart' show dayAndTime;
import '../nursing/ward_part.dart' show Said, WardPart;
import '../patients/allergy_box.dart';
import '../patients/patient_repository.dart';
import '../prescribing/prescribe_screen.dart' show whoIs;
import 'imaging_repository.dart';
import 'imaging_screens.dart' show imagingPill;

/// Asks the imaging department for an X-ray or a scan, on a visit or on a hospital stay.
///
/// What the patient is allergic to and what was asked for already stands beside it. When radiation could harm an unborn child the server wants to know
/// that pregnancy was considered; the question comes on the page then.
class AskImagingScreen extends StatefulWidget {
  const AskImagingScreen({super.key, required this.patient, required this.place, this.repository, this.now = DateTime.now});

  final PatientSummary patient;
  final ImagingFor place;
  final ImagingRepository? repository;
  final DateTime Function() now;

  @override
  State<AskImagingScreen> createState() => _AskImagingScreenState();
}

class _AskImagingScreenState extends State<AskImagingScreen> with Busy {
  final _find = TextEditingController(), _why = TextEditingController();
  List<ImagingOffer>? _offers;
  String? _error;
  ImagingOffer? _chosen;
  String _priority = 'routine';
  bool _askPregnancy = false, _pregnancyChecked = false;

  ImagingRepository get _repo => widget.repository ?? ImagingRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _find.dispose();
    _why.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    try {
      final all = await _repo.offers();
      if (mounted) {
        setState(() {
          _offers = [for (final o in all) if (o.active) o];
          _error = null;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  void _choose(ImagingOffer? o) => setState(() {
        _chosen = o;
        _askPregnancy = _pregnancyChecked = false;
        problem = null;
      });

  String? get _missing {
    if (_chosen == null) return 'Choose the examination';
    if (_why.text.trim().length < 5) return 'Write why it is needed';
    return _askPregnancy && !_pregnancyChecked ? 'Answer the question about pregnancy' : null;
  }

  Future<void> _send() async {
    final chosen = _chosen!;
    var sent = false;
    await run(() async {
      try {
        await _repo.ask(widget.place, patientId: widget.patient.id, serviceId: chosen.id, priority: _priority, why: _why.text, pregnancyChecked: _pregnancyChecked);
        sent = true;
      } on ApiException catch (e) {
        if (e.code != 'pregnancy_check_required' || _askPregnancy) rethrow;
        if (mounted) setState(() => _askPregnancy = true);
      }
    });
    if (sent && mounted) Navigator.of(context).pop('${chosen.name} is asked for. The imaging department can see it now.');
  }

  @override
  Widget build(BuildContext context) {
    final missing = _missing;
    return Scaffold(
      appBar: AppBar(title: const Text('Ask for an X-ray or scan')),
      body: KeepTyping(
        fields: [_why],
        also: () => _chosen != null,
        child: ScreenList(wide: true, children: [
          PatientHeader(name: widget.patient.name, lines: [whoIs(widget.patient, widget.now())]),
          Sides(sideFirst: true, main: [
            Panel(children: [const PanelTitle('Examination'), ..._examination()]),
            Panel(children: [
              const PanelTitle('How soon'),
              Choices(options: const [('routine', 'Routine'), ('urgent', 'Urgent'), ('stat', 'Immediately')], value: _priority, onChanged: (v) => setState(() => _priority = v)),
              if (_priority == 'stat') const Text('The imaging department is told at once.'),
              const SizedBox(height: 12),
              TextField(
                controller: _why,
                minLines: 2,
                maxLines: 6,
                maxLength: 2000,
                onChanged: (_) => setState(() {}),
                decoration: const InputDecoration(labelText: 'Why it is needed', alignLabelWithHint: true, counterText: '', helperText: 'What you found, and the question the report should answer.', helperMaxLines: 2),
              ),
            ]),
            if (_askPregnancy)
              Panel(color: SaloraColors.redSoft, children: [
                Semantics(liveRegion: true, child: const PanelTitle('Could the patient be pregnant?')),
                const Text('This examination uses radiation. Nothing has been asked for yet.'),
                CheckboxListTile(
                  contentPadding: EdgeInsets.zero,
                  controlAffinity: ListTileControlAffinity.leading,
                  title: const Text('I have considered pregnancy, and the examination is right.'),
                  value: _pregnancyChecked,
                  onChanged: busy ? null : (v) => setState(() => _pregnancyChecked = v ?? false),
                ),
              ]),
            problemBanner(),
            Align(alignment: Alignment.centerLeft, child: FilledButton.icon(icon: busy ? buttonSpinner : const Icon(Icons.check), label: Text(missing ?? 'Ask for it'), onPressed: busy || missing != null ? null : _send)),
          ], side: [
            AllergyBox(widget.patient.id),
            if (readsImaging(context.read<Session>()))
              WardPart<ImagingPage>(
                load: () => _repo.requests(patientId: widget.patient.id),
                builder: (context, page, _) => [
                  Panel(children: [
                    const PanelTitle('Asked for already'),
                    if (page.rows.isEmpty) const Text('Nothing yet.'),
                    for (final r in page.rows.take(5))
                      Padding(
                        padding: const EdgeInsets.only(top: 6, bottom: 6),
                        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                          Text(r.service, style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w600)),
                          if (r.createdAt != null) Text(dayAndTime(r.createdAt!, widget.now()), style: const TextStyle(color: SaloraColors.muted)),
                          const SizedBox(height: 4),
                          imagingPill(r),
                        ]),
                      ),
                  ]),
                ],
              ),
          ]),
        ]),
      ),
    );
  }

  List<Widget> _examination() {
    final chosen = _chosen, offers = _offers;
    if (chosen != null) {
      return [
        Row(children: [
          Expanded(child: Text(chosen.name, style: Theme.of(context).textTheme.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700))),
          TextButton(onPressed: busy ? null : () => _choose(null), child: const Text('Choose another')),
        ]),
        Said('Tell the patient how to prepare', chosen.preparation),
      ];
    }
    if (_error != null) return [ErrorBanner(_error!), TextButton(onPressed: _load, child: const Text('Try again'))];
    if (offers == null) return const [LoadingLines(bare: true)];
    if (offers.isEmpty) return const [Text('No examinations are set up yet. Somebody who runs the hospital adds them.')];
    final w = _find.text.trim().toLowerCase();
    final found = [for (final o in offers) if ('${o.name} ${o.code} ${o.part} ${imagingKind(o.kind)}'.toLowerCase().contains(w)) o];
    return [
      if (offers.length > 8) Padding(padding: const EdgeInsets.only(top: 6, bottom: 8), child: TextField(controller: _find, onChanged: (_) => setState(() {}), decoration: const InputDecoration(labelText: 'Find an examination', prefixIcon: Icon(Icons.search)))),
      if (found.isEmpty) const Text('Nothing here has that name.'),
      for (final (i, o) in found.take(10).indexed) ...[
        if (i > 0) const Divider(height: 1),
        ListTile(
          contentPadding: EdgeInsets.zero,
          title: Text(o.name, style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w600)),
          subtitle: Text([imagingKind(o.kind), if (o.part.isNotEmpty) o.part].join(' · ')),
          trailing: const Icon(Icons.chevron_right),
          onTap: () => _choose(o),
        ),
      ],
      if (found.length > 10) Padding(padding: const EdgeInsets.only(top: 8), child: Text('${found.length - 10} more. Type a part of the name.')),
    ];
  }
}

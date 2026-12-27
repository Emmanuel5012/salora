import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/api_client.dart';
import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../patients/allergy_box.dart';
import '../patients/patient_repository.dart';
import '../patients/patient_search_screen.dart';
import '../wards/ward_repository.dart' show facilityNames;
import 'emergency_repository.dart';
import 'emergency_visit_screen.dart';

typedef _Arrived = ({String visitId, String? said});

/// Writes down who arrived, then shows the visit, because triage comes next. Comes back when the person is done with both.
Future<String?> arrive(BuildContext context, {EmergencyRepository? repository, DateTime Function() now = DateTime.now}) async {
  final pages = Navigator.of(context);
  final made = await pages.push(MaterialPageRoute<_Arrived>(builder: (_) => ArriveScreen(repository: repository)));
  if (made != null && pages.mounted) await pages.push(MaterialPageRoute<void>(builder: (_) => EmergencyVisitScreen(visitId: made.visitId, said: made.said, repository: repository, now: now)));
  return null;
}

/// Somebody arrived. Nobody waits for a registration here: a description is enough, and who it is can be said later.
class ArriveScreen extends StatefulWidget {
  const ArriveScreen({super.key, this.repository});

  final EmergencyRepository? repository;

  @override
  State<ArriveScreen> createState() => _ArriveScreenState();
}

class _ArriveScreenState extends State<ArriveScreen> with Busy {
  final _who = TextEditingController(), _why = TextEditingController();
  Map<String, String>? _places;
  PatientSummary? _patient;
  String? _place, _error, _here;
  String _mode = 'walk_in';
  bool _known = true;

  EmergencyRepository get _repo => widget.repository ?? EmergencyRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  @override
  void dispose() {
    _who.dispose();
    _why.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() => _error = null);
    try {
      final places = await facilityNames(_repo.api);
      if (mounted) {
        setState(() {
          _places = places;
          if (places.length == 1) _place = places.keys.first;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _find() async {
    final p = await Navigator.of(context).push(MaterialPageRoute<PatientSummary>(builder: (_) => const PatientSearchScreen(pickMode: true)));
    if (p != null && mounted) {
      setState(() {
        _patient = p;
        _here = null;
        problem = null;
      });
    }
  }

  Future<void> _save() => run(() async {
        try {
          final p = _known ? _patient : null;
          final id = await _repo.register(facilityId: _place!, patientId: p?.id, described: _who.text.trim(), mode: _mode, complaint: _why.text.trim());
          if (mounted) Navigator.of(context).pop<_Arrived>((visitId: id, said: '${p?.name ?? 'The patient'} is on the board. Triage comes next.'));
        } on ApiException catch (e) {
          if (e.code == 'already_here' && mounted) setState(() => _here = e.details?['visit_id'] as String?);
          rethrow;
        }
      });

  /// What is still missing, said on the button.
  String? get _missing => _place == null
      ? 'Choose the place first'
      : _known && _patient == null
          ? 'Find the patient first'
          : !_known && _who.text.trim().length < 3
              ? 'Describe the patient first'
              : _why.text.trim().length < 3
                  ? 'Write why they came first'
                  : null;

  @override
  Widget build(BuildContext context) {
    final places = _places, p = _patient, missing = _missing;
    return Scaffold(
      appBar: AppBar(title: const Text('Somebody arrived')),
      body: KeepTyping(
        fields: [_who, _why],
        child: ScreenList(wide: true, children: [
          if (_error != null) ...[ErrorBanner(_error!), Align(alignment: Alignment.centerLeft, child: TextButton(onPressed: _load, child: const Text('Try again')))],
          if (places == null && _error == null) const LoadingLines(),
          if (places != null)
            Sides(main: [
              Panel(children: [
                const PanelTitle('Who is it?'),
                const SizedBox(height: 4),
                Choices(options: const [('yes', 'Has a record here'), ('no', 'Not known yet')], value: _known ? 'yes' : 'no', onChanged: (v) => setState(() => _known = v == 'yes')),
                const SizedBox(height: 8),
                if (_known) ...[
                  if (p != null) ...[
                    Text(p.name, style: Theme.of(context).textTheme.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w600)),
                    Text([p.mrn, if (p.dateOfBirth.isNotEmpty) 'born ${p.dateOfBirth}', p.sex].where((w) => w.isNotEmpty).join(' · ')),
                    const SizedBox(height: 8),
                  ],
                  Align(alignment: Alignment.centerLeft, child: OutlinedButton.icon(icon: const Icon(Icons.search), label: Text(p == null ? 'Find the patient' : 'Somebody else'), onPressed: _find)),
                ] else
                  TextField(
                    controller: _who,
                    maxLength: 100,
                    onChanged: (_) => setState(() {}),
                    decoration: const InputDecoration(labelText: 'What they look like', hintText: 'Woman, about 40, blue dress', helperText: 'Who it is can be said later, when somebody knows.'),
                  ),
              ]),
              Panel(children: [
                const PanelTitle('Why they came'),
                TextField(controller: _why, minLines: 2, maxLines: 5, maxLength: 2000, onChanged: (_) => setState(() {}), decoration: const InputDecoration(labelText: 'What is wrong, in a few words')),
                const SizedBox(height: 8),
                Text('How they came', style: Theme.of(context).textTheme.labelLarge),
                const SizedBox(height: 4),
                Choices(options: arrivalModes, value: _mode, onChanged: (v) => setState(() => _mode = v)),
                if (places.length > 1) ...[
                  const SizedBox(height: 8),
                  DropdownButtonFormField<String>(
                    value: _place,
                    isExpanded: true,
                    decoration: const InputDecoration(labelText: 'Where'),
                    items: [for (final f in places.entries) DropdownMenuItem(value: f.key, child: Text(f.value, overflow: TextOverflow.ellipsis))],
                    onChanged: (v) => setState(() => _place = v),
                  ),
                ],
              ]),
              problemBanner(),
              if (_here != null)
                Padding(
                  padding: const EdgeInsets.only(bottom: 12),
                  child: Align(alignment: Alignment.centerLeft, child: OutlinedButton(onPressed: () => Navigator.of(context).pop<_Arrived>((visitId: _here!, said: null)), child: const Text('Open the visit that is there'))),
                ),
              Align(
                alignment: Alignment.centerLeft,
                child: FilledButton.icon(icon: busy ? buttonSpinner : const Icon(Icons.check), label: Text(missing ?? 'Put on the board'), onPressed: busy || missing != null ? null : _save),
              ),
            ], side: [if (_known && p != null) AllergyBox(p.id)]),
        ]),
      ),
    );
  }
}

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../patients/patient_detail_screen.dart';
import '../patients/patient_repository.dart';
import '../vitals/vitals_screen.dart' show stamp;
import 'lab_repository.dart';

/// Results so far outside the normal range that someone must act now. Each one stays here until a person says what they did about it.
class CriticalResultsScreen extends StatefulWidget {
  const CriticalResultsScreen({super.key, this.repository});

  final LabRepository? repository;

  @override
  State<CriticalResultsScreen> createState() => _CriticalResultsScreenState();
}

class _CriticalResultsScreenState extends State<CriticalResultsScreen> with Busy {
  List<CriticalResult>? _items;
  String? _error;
  String? _notice;

  LabRepository get _repo => widget.repository ?? LabRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    setState(() => _error = null);
    try {
      final list = await _repo.criticalResults();
      if (mounted) setState(() => _items = list);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _acknowledge(CriticalResult r) async {
    final note = await showDialog<String>(context: context, builder: (_) => _AcknowledgeDialog(result: r));
    if (note == null || !mounted) return;
    await run(() async {
      await _repo.acknowledge(r.id, note);
      _notice = 'Acknowledged. Your note is kept with the result.';
    });
    if (mounted) await _load();
  }

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    return Scaffold(
      appBar: AppBar(title: const Text('Critical results'), actions: [IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: _load), const SizedBox(width: 12)]),
      body: ScreenList(
        wide: true,
        onRefresh: _load,
        children: [
          if (_notice != null) Notice(_notice!),
          problemBanner(),
          if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
          if (_items == null && _error == null) const Placeholders(),
          if (_items != null && _items!.isEmpty) const Empty(icon: Icons.verified_user_outlined, title: 'No critical results are waiting.', text: 'When the laboratory finds a dangerous value it appears here at once.'),
          Rows(titleHead: 'Patient and result', stateHead: 'State', children: [
            for (final r in _items ?? const <CriticalResult>[])
              RowCard(
                edge: SaloraColors.red,
                leading: const ToneIcon(Icons.warning_amber_rounded, SaloraColors.red),
                title: r.patientName ?? 'Patient',
                text: [r.summary, [if (r.mrn != null) r.mrn!, if (r.createdAt != null) stamp(r.createdAt!)].join(' · ')].join('\n'),
                pills: [
                  const Pill('CRITICAL', SaloraColors.red, icon: Icons.priority_high),
                  if (r.unverified) const Pill('Not verified yet', SaloraColors.amber, icon: Icons.hourglass_empty),
                ],
                actions: [
                  if (session.can('patients.view') && r.patientName != null)
                    TextButton(onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => PatientDetailScreen(patient: PatientSummary(id: r.patientId, mrn: r.mrn ?? '', name: r.patientName!, dateOfBirth: '', sex: '', status: 'active')))), child: const Text('Open patient')),
                  FilledButton.tonal(onPressed: busy ? null : () => _acknowledge(r), child: const Text('Acknowledge')),
                ],
              ),
          ]),
        ],
      ),
    );
  }
}

class _AcknowledgeDialog extends StatefulWidget {
  const _AcknowledgeDialog({required this.result});

  final CriticalResult result;

  @override
  State<_AcknowledgeDialog> createState() => _AcknowledgeDialogState();
}

class _AcknowledgeDialogState extends State<_AcknowledgeDialog> {
  final _note = TextEditingController();

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
        scrollable: true,
        title: Text('Acknowledge for ${widget.result.patientName ?? 'this patient'}?'),
        content: SizedBox(
          width: 420,
          child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(widget.result.unverified ? 'The laboratory has not verified this value yet, so it is not shown. Speak to the laboratory before you acknowledge it.' : widget.result.summary),
            const SizedBox(height: 16),
            TextField(controller: _note, autofocus: true, maxLength: 500, maxLines: 3, minLines: 2, decoration: const InputDecoration(labelText: 'What was done about it', helperText: 'At least 5 characters; kept in the record'), onChanged: (_) => setState(() {})),
          ]),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(context), child: const Text('Not yet')),
          FilledButton(onPressed: _note.text.trim().length >= 5 ? () => Navigator.pop(context, _note.text.trim()) : null, child: const Text('Acknowledge')),
        ],
      );
}

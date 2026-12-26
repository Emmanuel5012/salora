import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/ui.dart';
import '../patients/patient_repository.dart';
import '../patients/record_blocks.dart' show VitalsTable;
import 'vitals_form.dart';
import 'vitals_repository.dart';

/// Records one set of vital signs against the patient's open visit, and shows the latest readings.
class VitalsScreen extends StatefulWidget {
  const VitalsScreen({super.key, required this.patient, required this.facilityId, this.repository});

  final PatientSummary patient;
  final String facilityId;
  final VitalsRepository? repository;

  @override
  State<VitalsScreen> createState() => _VitalsScreenState();
}

class _VitalsScreenState extends State<VitalsScreen> {
  EncounterInfo? _encounter;
  List<VitalReading>? _history;
  String? _error;
  String? _historyNote;
  bool _loading = true;
  bool _starting = false;

  VitalsRepository get _repo => widget.repository ?? VitalsRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    final session = context.read<Session>();
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      _encounter = await _repo.openEncounter(widget.patient.id, widget.facilityId);
    } catch (e) {
      _error = friendlyError(e);
    }
    await _loadHistory(session);
    if (mounted) setState(() => _loading = false);
  }

  Future<void> _loadHistory(Session session) async {
    if (!session.can('clinical-notes.view')) return;
    try {
      final h = await _repo.history(widget.patient.id);
      if (mounted) {
        setState(() {
          _history = h;
          _historyNote = null;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _historyNote = 'Earlier readings could not be loaded: ${friendlyError(e)}');
    }
  }

  Future<void> _startVisit() async {
    setState(() => _starting = true);
    try {
      final e = await _repo.startEncounter(widget.patient.id, widget.facilityId);
      if (mounted) setState(() => _encounter = e);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    } finally {
      if (mounted) setState(() => _starting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    final canStart = session.can('encounters.manage');
    final p = widget.patient;
    return Scaffold(
      appBar: AppBar(title: const Text('Vital signs')),
      body: ScreenList(
        wide: true,
        children: [
          PatientHeader(name: p.name, lines: [[p.mrn, if (p.dateOfBirth.isNotEmpty) 'born ${p.dateOfBirth}'].join(' · ')]),
          if (_loading) const Padding(padding: EdgeInsets.only(bottom: 12), child: LinearProgressIndicator()),
          if (_error != null) ...[ErrorBanner(_error!), const SizedBox(height: 12)],
          if (!_loading && _encounter == null)
            Empty(
              icon: Icons.meeting_room_outlined,
              title: 'No open visit',
              text: 'This patient has no open visit at this facility, so readings have nowhere to go yet.${canStart ? '' : ' Ask someone who can start visits to open one.'}',
              action: canStart ? FilledButton(onPressed: _starting ? null : _startVisit, child: const Text('Start a visit')) : null,
            ),
          // On a computer the earlier readings stand beside the form; on a phone they follow it.
          Sides(main: [
          if (_encounter != null)
            VitalsForm(
              onSubmit: (values, notes) async {
                await _repo.record(_encounter!.id, values, notes);
                await _loadHistory(session);
              },
              onUncertain: () => _loadHistory(session),
            ),
          ], side: [
          if (_history != null) ...[
            if (Desk.of(context)) const PanelTitle('Recent readings') else const Heading('Recent readings'),
            if (_history!.isEmpty) const Text('None recorded yet.'),
            if (Desk.of(context) && _history!.isNotEmpty) VitalsTable(_history!) else for (final r in _history!) RowCard(title: r.summary.isEmpty ? '(no values)' : r.summary, text: r.recordedAt == null ? '' : stamp(r.recordedAt!)),
          ],
          if (_historyNote != null) Padding(padding: const EdgeInsets.only(top: 12), child: Text(_historyNote!)),
          ]),
        ],
      ),
    );
  }
}

String stamp(DateTime d) => '${d.year}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')} ${d.hour.toString().padLeft(2, '0')}:${d.minute.toString().padLeft(2, '0')}';

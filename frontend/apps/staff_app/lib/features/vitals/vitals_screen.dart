import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/session.dart';
import '../../core/ui.dart';
import '../patients/patient_repository.dart';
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
    return Scaffold(
      appBar: AppBar(title: Text('Vitals · ${widget.patient.name}')),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          if (_loading) const LinearProgressIndicator(),
          if (_error != null) ...[ErrorBanner(_error!), const SizedBox(height: 12)],
          if (!_loading && _encounter == null) ...[
            const Text('This patient has no open visit at this facility, so readings have nowhere to go yet.'),
            const SizedBox(height: 12),
            if (canStart) FilledButton(onPressed: _starting ? null : _startVisit, child: const Text('Start a visit')) else const Text('Ask someone who can start visits to open one.'),
          ],
          if (_encounter != null)
            VitalsForm(
              onSubmit: (values, notes) async {
                await _repo.record(_encounter!.id, values, notes);
                await _loadHistory(session);
              },
              onUncertain: () => _loadHistory(session),
            ),
          if (_history != null) ...[
            const SizedBox(height: 20),
            Text('Recent readings', style: Theme.of(context).textTheme.titleMedium),
            if (_history!.isEmpty) const Padding(padding: EdgeInsets.only(top: 8), child: Text('None recorded yet.')),
            for (final r in _history!)
              ListTile(dense: true, contentPadding: EdgeInsets.zero, title: Text(r.summary.isEmpty ? '(no values)' : r.summary), subtitle: Text(r.recordedAt == null ? '' : stamp(r.recordedAt!))),
          ],
          if (_historyNote != null) Padding(padding: const EdgeInsets.only(top: 8), child: Text(_historyNote!)),
        ],
      ),
    );
  }
}

String stamp(DateTime d) => '${d.year}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')} ${d.hour.toString().padLeft(2, '0')}:${d.minute.toString().padLeft(2, '0')}';

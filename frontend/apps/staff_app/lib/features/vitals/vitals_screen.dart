import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/api_client.dart';
import '../../core/session.dart';
import '../../core/ui.dart';
import '../patients/patient_repository.dart';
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
  final _form = GlobalKey<FormState>();
  final _controllers = {for (final f in VitalField.all) f.key: TextEditingController()};
  final _notes = TextEditingController();

  EncounterInfo? _encounter;
  List<VitalReading>? _history;
  String? _error;          // problems loading the visit
  String? _saveError;      // problems saving: shown next to the Save button, where the person is looking
  String? _historyNote;
  bool _loading = true;
  bool _saving = false;
  bool _unsure = false;       // a save may or may not have reached the server

  VitalsRepository get _repo => widget.repository ?? VitalsRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  @override
  void dispose() {
    for (final c in _controllers.values) {
      c.dispose();
    }
    _notes.dispose();
    super.dispose();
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
    setState(() => _saving = true);
    try {
      final e = await _repo.startEncounter(widget.patient.id, widget.facilityId);
      if (mounted) setState(() => _encounter = e);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  String? _validator(VitalField f, String? text) {
    String? err;
    f.parse(text ?? '', (m) => err = m);
    return err;
  }

  String? _pairValidator() {
    final s = _controllers['systolic_mmhg']!.text.trim();
    final d = _controllers['diastolic_mmhg']!.text.trim();
    if (s.isEmpty != d.isEmpty) return 'Enter both blood pressure numbers';
    if (s.isNotEmpty) {
      final sn = int.tryParse(s);
      final dn = int.tryParse(d);
      if (sn != null && dn != null && dn >= sn) return 'Diastolic must be lower than systolic';
    }
    return null;
  }

  Future<void> _save() async {
    final session = context.read<Session>();
    if (!_form.currentState!.validate()) return;
    final pair = _pairValidator();
    final values = <String, Object?>{};
    for (final f in VitalField.all) {
      final n = f.parse(_controllers[f.key]!.text, (_) {});
      if (n != null) values[f.key] = n;
    }
    if (pair != null) {
      setState(() => _saveError = pair);
      return;
    }
    if (values.isEmpty) {
      setState(() => _saveError = 'Enter at least one measurement.');
      return;
    }
    setState(() {
      _saving = true;
      _saveError = null;
    });
    try {
      await _repo.record(_encounter!.id, values, _notes.text);
      for (final c in _controllers.values) {
        c.clear();
      }
      _notes.clear();
      _unsure = false;
      if (mounted) ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text('Vital signs saved.')));
      await _loadHistory(session);
    } catch (e) {
      if (e is ApiException && e.isNetwork) {
        // The reading may have been saved before the connection dropped. Never invite a blind retry: show the history and let them check.
        _unsure = true;
        await _loadHistory(session);
        if (mounted) setState(() => _saveError = 'The connection dropped. Your reading may or may not have been saved: check the list below before sending it again. Your entries are still on the screen.');
      } else if (mounted) {
        setState(() => _saveError = friendlyError(e));
      }
    } finally {
      if (mounted) setState(() => _saving = false);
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
            if (canStart) FilledButton(onPressed: _saving ? null : _startVisit, child: const Text('Start a visit')) else const Text('Ask someone who can start visits to open one.'),
          ],
          if (_encounter != null) _formCard(),
          if (_history != null) ...[
            const SizedBox(height: 20),
            Text('Recent readings', style: Theme.of(context).textTheme.titleMedium),
            if (_history!.isEmpty) const Padding(padding: EdgeInsets.only(top: 8), child: Text('None recorded yet.')),
            for (final r in _history!)
              ListTile(dense: true, contentPadding: EdgeInsets.zero, title: Text(r.summary.isEmpty ? '(no values)' : r.summary), subtitle: Text(r.recordedAt == null ? '' : _stamp(r.recordedAt!))),
          ],
          if (_historyNote != null) Padding(padding: const EdgeInsets.only(top: 8), child: Text(_historyNote!)),
        ],
      ),
    );
  }

  String _stamp(DateTime d) => '${d.year}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')} ${d.hour.toString().padLeft(2, '0')}:${d.minute.toString().padLeft(2, '0')}';

  Widget _formCard() {
    Widget field(VitalField f) => Padding(
          padding: const EdgeInsets.only(bottom: 12),
          child: TextFormField(
            controller: _controllers[f.key],
            keyboardType: TextInputType.numberWithOptions(decimal: !f.integer),
            textInputAction: TextInputAction.next,
            decoration: InputDecoration(labelText: f.label, suffixText: f.unit, border: const OutlineInputBorder()),
            validator: (v) => _validator(f, v),
          ),
        );
    return Form(
      key: _form,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text('New reading', style: Theme.of(context).textTheme.titleMedium),
          const SizedBox(height: 4),
          const Text('Leave blank what was not measured. Limits only catch typing slips; they are not normal ranges.', style: TextStyle(fontSize: 12)),
          const SizedBox(height: 12),
          field(VitalField.temperature),
          field(VitalField.pulse),
          Row(crossAxisAlignment: CrossAxisAlignment.start, children: [Expanded(child: field(VitalField.systolic)), const SizedBox(width: 12), Expanded(child: field(VitalField.diastolic))]),
          field(VitalField.respiratory),
          field(VitalField.spo2),
          Row(crossAxisAlignment: CrossAxisAlignment.start, children: [Expanded(child: field(VitalField.weight)), const SizedBox(width: 12), Expanded(child: field(VitalField.height))]),
          field(VitalField.glucose),
          field(VitalField.pain),
          TextFormField(controller: _notes, maxLength: 500, maxLines: 2, decoration: const InputDecoration(labelText: 'Notes (optional)', border: OutlineInputBorder())),
          const SizedBox(height: 8),
          if (_saveError != null) ...[ErrorBanner(_saveError!), const SizedBox(height: 8)],
          FilledButton(
            onPressed: _saving ? null : _save,
            child: _saving ? const SizedBox(height: 20, width: 20, child: CircularProgressIndicator(strokeWidth: 2)) : Text(_unsure ? 'Save again' : 'Save vital signs'),
          ),
        ],
      ),
    );
  }
}

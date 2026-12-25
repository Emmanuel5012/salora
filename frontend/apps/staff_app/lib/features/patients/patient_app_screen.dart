import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/api_client.dart';
import '../../core/session.dart';
import '../../core/ui.dart';
import '../vitals/vitals_screen.dart' show stamp;
import 'patient_repository.dart';

/// Connects a patient's own Salora app to their record, using the code their app shows. Whoever holds the phone will see the record, so the
/// person's identity is checked first.
class PatientAppScreen extends StatefulWidget {
  const PatientAppScreen({super.key, required this.patient});

  final PatientSummary patient;

  @override
  State<PatientAppScreen> createState() => _PatientAppScreenState();
}

class _PatientAppScreenState extends State<PatientAppScreen> {
  final _code = TextEditingController();
  bool? _connected;
  DateTime? _since;
  bool _checked = false;
  bool _busy = false;
  String? _error;

  String get _path => 'patients/${widget.patient.id}/app-access';

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _run((api) => api.get(_path)));
  }

  @override
  void dispose() {
    _code.dispose();
    super.dispose();
  }

  Future<void> _run(Future<Map<String, dynamic>> Function(ApiClient api) call) async {
    final api = context.read<Session>().api;
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final data = Map<String, dynamic>.from((await call(api))['data'] as Map);
      if (!mounted) return;
      setState(() {
        _connected = data['connected'] == true;
        _since = DateTime.tryParse('${data['connected_at'] ?? ''}')?.toLocal();
      });
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _connect() async {
    final code = _code.text.trim();
    if (code.isEmpty) return setState(() => _error = 'Enter the code from the patient\'s app.');
    if (!_checked) return setState(() => _error = 'Check the person\'s ID first, then tick the box.');
    await _run((api) async {
      Future<Map<String, dynamic>> send(bool confirmed) => api.post(_path, body: {'code': code, 'identity_checked': true, if (confirmed) 'details_confirmed': true});
      try {
        return await send(false);
      } on ApiException catch (e) {
        if (e.code != 'details_differ' || !mounted) rethrow;
        if (!await _ask('The details do not match', '${e.message}\n\nConnect only if you are certain this is ${widget.patient.name}.', 'It is the right person')) rethrow;
        return send(true);
      }
    });
    if (mounted && _connected == true) _code.clear();
  }

  Future<void> _disconnect() async {
    if (!await _ask('Disconnect the app?', '${widget.patient.name} will no longer see this hospital\'s records in their app.', 'Disconnect')) return;
    if (mounted) await _run((api) => api.delete(_path));
  }

  Future<bool> _ask(String title, String text, String yes) async =>
      await showDialog<bool>(
        context: context,
        builder: (c) => AlertDialog(
          title: Text(title),
          content: Text(text),
          actions: [
            TextButton(onPressed: () => Navigator.of(c).pop(false), child: const Text('Cancel')),
            FilledButton(onPressed: () => Navigator.of(c).pop(true), child: Text(yes)),
          ],
        ),
      ) ??
      false;

  @override
  Widget build(BuildContext context) {
    final p = widget.patient;
    return Scaffold(
      appBar: AppBar(title: const Text('Patient app')),
      body: ScreenList(
        children: [
          PatientHeader(name: p.name, lines: [[p.mrn, if (p.dateOfBirth.isNotEmpty) 'born ${p.dateOfBirth}'].join(' · ')]),
          if (_busy) const Padding(padding: EdgeInsets.only(bottom: 12), child: LinearProgressIndicator()),
          if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
          if (_connected == true) ...[
            Panel(children: [
              Row(children: [
                const ToneIcon(Icons.phonelink_outlined, SaloraColors.green),
                const SizedBox(width: 12),
                Expanded(child: Text(_since == null ? 'Connected.' : 'Connected since ${stamp(_since!)}.', style: Theme.of(context).textTheme.titleMedium)),
              ]),
              const SizedBox(height: 12),
              const Text('The patient sees their appointments, prescriptions, bills and released lab results from this hospital.'),
            ]),
            OutlinedButton(onPressed: _busy ? null : _disconnect, child: const Text('Disconnect the app')),
          ],
          if (_connected == false) ...[
            const Notice.info('Ask the patient to open "Connect a hospital" in their Salora app and read you the code. It works for 10 minutes.'),
            Panel(children: [
              TextField(
                controller: _code,
                autocorrect: false,
                textCapitalization: TextCapitalization.characters,
                decoration: const InputDecoration(labelText: 'Code from the patient\'s app', hintText: 'XXXX-XXXX'),
              ),
              const SizedBox(height: 8),
              CheckboxListTile(
                contentPadding: EdgeInsets.zero,
                controlAffinity: ListTileControlAffinity.leading,
                value: _checked,
                onChanged: (v) => setState(() => _checked = v ?? false),
                title: Text('I checked the ID of the person in front of me: this is ${p.name}, born ${p.dateOfBirth}'),
              ),
            ]),
            FilledButton(onPressed: _busy ? null : _connect, child: const Text('Connect')),
          ],
        ],
      ),
    );
  }
}

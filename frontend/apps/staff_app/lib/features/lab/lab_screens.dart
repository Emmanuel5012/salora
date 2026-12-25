import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/session.dart';
import '../../core/ui.dart';
import '../patients/patient_repository.dart';
import '../vitals/vitals_screen.dart' show stamp;
import 'lab_repository.dart';

/// A patient's laboratory requests, newest first. Read-only: ordering and entering results stay in the laboratory's own tools.
class LabRequestListScreen extends StatefulWidget {
  const LabRequestListScreen({super.key, required this.patient, this.repository});

  final PatientSummary patient;
  final LabRepository? repository;

  @override
  State<LabRequestListScreen> createState() => _LabRequestListScreenState();
}

class _LabRequestListScreenState extends State<LabRequestListScreen> {
  List<LabRequestSummary>? _items;
  String? _error;
  int _loadId = 0;

  LabRepository get _repo => widget.repository ?? LabRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    final mine = ++_loadId;
    setState(() {
      _error = null;
      _items = null;
    });
    try {
      final list = await _repo.forPatient(widget.patient.id);
      if (mounted && mine == _loadId) setState(() => _items = list);
    } catch (e) {
      if (mounted && mine == _loadId) setState(() => _error = friendlyError(e));
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text('Lab results · ${widget.patient.name}')),
      body: RefreshIndicator(
        onRefresh: _load,
        child: ListView(
          children: [
            if (_error != null) Padding(padding: const EdgeInsets.all(12), child: ErrorBanner(_error!)),
            if (_items == null && _error == null) const Padding(padding: EdgeInsets.all(24), child: Center(child: CircularProgressIndicator())),
            if (_items != null && _items!.isEmpty) const Padding(padding: EdgeInsets.all(24), child: Center(child: Text('No laboratory requests for this patient.'))),
            for (final r in _items ?? const <LabRequestSummary>[])
              ListTile(
                leading: Icon(r.status == 'completed' ? Icons.science_outlined : r.status == 'cancelled' ? Icons.block : Icons.hourglass_empty),
                title: Text(r.createdAt == null ? 'Request' : 'Requested ${stamp(r.createdAt!)}'),
                subtitle: Text('${labStatusText(r.status)} · ${priorityText(r.priority)}'),
                trailing: r.status == 'cancelled' ? null : const Icon(Icons.chevron_right),
                onTap: r.status == 'cancelled' ? null : () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => LabReportScreen(requestId: r.id, status: r.status, repository: widget.repository))),
              ),
          ],
        ),
      ),
    );
  }
}

/// The verified results of one request. A test appears only once a scientist has verified it; until then the screen says results are not ready.
class LabReportScreen extends StatefulWidget {
  const LabReportScreen({super.key, required this.requestId, required this.status, this.repository});

  final String requestId;
  final String status;
  final LabRepository? repository;

  @override
  State<LabReportScreen> createState() => _LabReportScreenState();
}

class _LabReportScreenState extends State<LabReportScreen> {
  LabReport? _report;
  String? _error;

  LabRepository get _repo => widget.repository ?? LabRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    setState(() => _error = null);
    try {
      final r = await _repo.report(widget.requestId);
      if (mounted) setState(() => _report = r);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _release(LabTestResult t) async {
    final message = await showDialog<String>(context: context, builder: (_) => _ReleaseDialog(test: t.test));
    if (message == null || !mounted) return;
    try {
      await _repo.release(t.itemId!, message);
      if (mounted) await _load();
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  @override
  Widget build(BuildContext context) {
    final mayRelease = context.watch<Session>().can('lab-results.release');
    final r = _report;
    final scheme = Theme.of(context).colorScheme;
    return Scaffold(
      appBar: AppBar(title: const Text('Lab report')),
      body: RefreshIndicator(
        onRefresh: _load,
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 8), child: ErrorBanner(_error!)),
            if (r == null && _error == null) const Padding(padding: EdgeInsets.all(24), child: Center(child: CircularProgressIndicator())),
            if (r != null) ...[
              Text(r.complete ? 'All results are verified.' : 'Some results are not ready yet. Only verified results are shown; pull down to refresh.', style: TextStyle(fontStyle: r.complete ? FontStyle.normal : FontStyle.italic)),
              const SizedBox(height: 8),
              if (r.tests.isEmpty) const Padding(padding: EdgeInsets.symmetric(vertical: 24), child: Center(child: Text('No verified results yet.'))),
              for (final t in r.tests)
                Card(
                  margin: const EdgeInsets.only(bottom: 12),
                  child: Padding(
                    padding: const EdgeInsets.all(12),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(t.test, style: Theme.of(context).textTheme.titleMedium),
                        const SizedBox(height: 4),
                        for (final row in t.results)
                          Padding(
                            padding: const EdgeInsets.symmetric(vertical: 4),
                            child: Row(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Expanded(flex: 3, child: Text(row.parameter)),
                                Expanded(
                                  flex: 3,
                                  child: Text(
                                    '${row.value}${row.unit == null || row.unit!.isEmpty ? '' : ' ${row.unit}'}${row.abnormal ? '  (${row.flag})' : ''}',
                                    style: TextStyle(fontWeight: row.abnormal ? FontWeight.w700 : FontWeight.w400, color: row.abnormal ? scheme.error : null),
                                  ),
                                ),
                                if ((row.reference ?? '').isNotEmpty) Expanded(flex: 2, child: Text(row.reference!, style: Theme.of(context).textTheme.bodySmall)),
                              ],
                            ),
                          ),
                        if (t.releasedAt != null)
                          Padding(padding: const EdgeInsets.only(top: 8), child: Text('Released to the patient ${stamp(t.releasedAt!)}', style: TextStyle(color: scheme.primary)))
                        else if (mayRelease && t.itemId != null)
                          Align(alignment: Alignment.centerRight, child: TextButton.icon(icon: const Icon(Icons.send_outlined), label: const Text('Release to patient'), onPressed: () => _release(t))),
                      ],
                    ),
                  ),
                ),
            ],
          ],
        ),
      ),
    );
  }
}

/// Asks before a patient sees a result. Closes with the message (possibly empty), or null when cancelled.
class _ReleaseDialog extends StatefulWidget {
  const _ReleaseDialog({required this.test});

  final String test;

  @override
  State<_ReleaseDialog> createState() => _ReleaseDialogState();
}

class _ReleaseDialogState extends State<_ReleaseDialog> {
  final _message = TextEditingController();

  @override
  void dispose() {
    _message.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
        title: Text('Release ${widget.test}?'),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const Text('The patient will see this result in their Salora app, if they are connected. If it is bad news, speak to them first.'),
              const SizedBox(height: 12),
              TextField(controller: _message, maxLength: 500, maxLines: 3, decoration: const InputDecoration(labelText: 'Message to the patient (optional)', border: OutlineInputBorder())),
            ],
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.of(context).pop(), child: const Text('Not yet')),
          FilledButton(onPressed: () => Navigator.of(context).pop(_message.text.trim()), child: const Text('Release')),
        ],
      );
}

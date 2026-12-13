import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/api_client.dart';
import '../../core/session.dart';
import '../../core/ui.dart';
import 'dispense_screen.dart';
import 'pharmacy_repository.dart';

String _qty(double v) => v == v.roundToDouble() ? v.toInt().toString() : v.toString();

/// One prescription: what is prescribed, the warnings the system found, and the pharmacist's decision (approve or reject), then dispensing.
/// The server enforces every rule; this screen only walks the person through them in words.
class PrescriptionScreen extends StatefulWidget {
  const PrescriptionScreen({super.key, required this.prescriptionId, this.repository});

  final String prescriptionId;
  final PharmacyRepository? repository;

  @override
  State<PrescriptionScreen> createState() => _PrescriptionScreenState();
}

class _PrescriptionScreenState extends State<PrescriptionScreen> {
  PrescriptionDetail? _d;
  String? _error;
  String? _notice;
  bool _busy = false;
  final Map<String, MedicationOption> _links = {};       // free-text items the pharmacist has linked (item id -> formulary medicine)

  PharmacyRepository get _repo => widget.repository ?? PharmacyRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load({bool keepMessages = false}) async {
    setState(() {
      if (!keepMessages) {
        _error = null;
        _notice = null;
      }
    });
    try {
      final d = await _repo.detail(widget.prescriptionId);
      if (mounted) setState(() => _d = d);
    } catch (e) {
      if (mounted) setState(() => _error = e is ApiException ? pharmacyProblem(e) : friendlyError(e));
    }
  }

  bool _stillUnlinked(PrescriptionDetail d) => d.items.any((i) => !i.mapped && !_links.containsKey(i.id));

  Future<void> _link(RxItem item) async {
    final choice = await showDialog<MedicationOption>(context: context, builder: (_) => _MedicationPicker(repository: _repo, itemName: item.name));
    if (choice != null && mounted) setState(() => _links[item.id] = choice);
  }

  Future<void> _approve(PrescriptionDetail d) async {
    String? reason;
    var acknowledged = false;
    if (d.needsOverride || d.needsAcknowledgement) {
      final r = await showDialog<(bool, String)>(context: context, builder: (_) => _ProceedDialog(warnings: d.warnings, needsReason: d.needsOverride));
      if (r == null || !mounted) return;
      acknowledged = r.$1;
      reason = r.$2;
    }
    await _decide(() => _repo.verify(d.id, approve: true, overrideReason: reason, acknowledgeWarnings: acknowledged, mappings: {for (final e in _links.entries) e.key: e.value.id}), 'Checked and approved. It is ready to dispense.');
  }

  Future<void> _reject(PrescriptionDetail d) async {
    final why = await showDialog<String>(context: context, builder: (_) => const _RejectDialog());
    if (why == null || !mounted) return;
    await _decide(() => _repo.verify(d.id, approve: false, notes: why), 'Rejected. The prescriber is told why.');
  }

  Future<void> _decide(Future<void> Function() action, String done) async {
    setState(() {
      _busy = true;
      _error = null;
      _notice = null;
    });
    try {
      await action();
      _notice = done;
      _links.clear();
    } catch (e) {
      _error = e is ApiException ? pharmacyProblem(e) : friendlyError(e);
    }
    if (!mounted) return;
    setState(() => _busy = false);
    await _load(keepMessages: true);
  }

  @override
  Widget build(BuildContext context) {
    final d = _d;
    final scheme = Theme.of(context).colorScheme;
    return Scaffold(
      appBar: AppBar(title: const Text('Prescription')),
      body: RefreshIndicator(
        onRefresh: _load,
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            if (_notice != null) Card(color: scheme.primaryContainer, child: Padding(padding: const EdgeInsets.all(12), child: Text(_notice!))),
            if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 8), child: ErrorBanner(_error!)),
            if (d == null && _error == null) const Padding(padding: EdgeInsets.all(24), child: Center(child: CircularProgressIndicator())),
            if (d != null) ...[
              Text(d.patientName ?? 'Patient', style: Theme.of(context).textTheme.titleLarge),
              Text([if (d.mrn != null) d.mrn!, if (d.dateOfBirth != null) 'born ${d.dateOfBirth}'].join(' · ')),
              const SizedBox(height: 4),
              Text(switch (d.status) { 'issued' => 'Waiting for a pharmacist\'s check', 'verified' => 'Checked: ready to dispense', 'dispensed' => 'Fully dispensed', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled', _ => d.status }, style: const TextStyle(fontWeight: FontWeight.w600)),
              const SizedBox(height: 12),
              for (final w in d.warnings)
                Card(
                  color: w.type == 'unmapped_medication' ? scheme.surfaceContainerHighest : scheme.errorContainer,
                  child: Padding(
                    padding: const EdgeInsets.all(12),
                    child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Icon(w.type == 'allergy' ? Icons.warning_amber_rounded : w.type == 'interaction' ? Icons.compare_arrows : Icons.info_outline),
                      const SizedBox(width: 8),
                      Expanded(child: Text('${w.type == 'allergy' ? 'ALLERGY' : w.type == 'interaction' ? 'Interaction (${w.severity})' : 'Note'}: ${w.detail}')),
                    ]),
                  ),
                ),
              Text('Items', style: Theme.of(context).textTheme.titleMedium),
              for (final i in d.items)
                Card(
                  child: Padding(
                    padding: const EdgeInsets.all(12),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Row(children: [
                          Expanded(child: Text(i.name, style: const TextStyle(fontWeight: FontWeight.w600))),
                          if (i.isControlled) const Chip(label: Text('Controlled')),
                        ]),
                        if (i.directions.isNotEmpty) Text(i.directions),
                        if ((i.instructions ?? '').isNotEmpty) Text(i.instructions!, style: const TextStyle(fontStyle: FontStyle.italic)),
                        Text(i.quantity == null ? 'No quantity given by the prescriber' : 'Quantity ${_qty(i.quantity!)}${d.status == 'verified' || i.dispensed > 0 ? ' · given ${_qty(i.dispensed)}${i.remaining == null ? '' : ' · ${_qty(i.remaining!)} left'}' : ''}'),
                        const SizedBox(height: 4),
                        if (i.mapped && i.medicationLabel != null) Text('Formulary: ${i.medicationLabel}'),
                        if (!i.mapped && _links[i.id] != null) Text('Linking to: ${_links[i.id]!.label}${_links[i.id]!.isControlled ? ' (controlled)' : ''}'),
                        if (!i.mapped && d.status == 'issued')
                          Align(alignment: Alignment.centerLeft, child: TextButton.icon(onPressed: _busy ? null : () => _link(i), icon: const Icon(Icons.link), label: Text(_links[i.id] == null ? 'Link to the formulary' : 'Change link'))),
                      ],
                    ),
                  ),
                ),
              const SizedBox(height: 8),
              if (d.status == 'issued') ...[
                if (_stillUnlinked(d)) const Padding(padding: EdgeInsets.only(bottom: 8), child: Text('Link every item to the formulary before approving.', style: TextStyle(fontStyle: FontStyle.italic))),
                FilledButton(onPressed: _busy || _stillUnlinked(d) ? null : () => _approve(d), child: Text(_busy ? 'Working…' : d.needsOverride || d.needsAcknowledgement ? 'Review warnings and approve' : 'Approve')),
                TextButton(onPressed: _busy ? null : () => _reject(d), child: const Text('Reject')),
              ],
              if (d.status == 'verified')
                FilledButton.icon(
                  icon: const Icon(Icons.local_pharmacy_outlined),
                  label: const Text('Dispense'),
                  onPressed: () async {
                    final done = await Navigator.of(context).push<String>(MaterialPageRoute(builder: (_) => DispenseScreen(detail: d, repository: widget.repository)));
                    if (done != null && mounted) {
                      setState(() => _notice = done);
                      await _load(keepMessages: true);
                    }
                  },
                ),
            ],
          ],
        ),
      ),
    );
  }
}

class _MedicationPicker extends StatefulWidget {
  const _MedicationPicker({required this.repository, required this.itemName});

  final PharmacyRepository repository;
  final String itemName;

  @override
  State<_MedicationPicker> createState() => _MedicationPickerState();
}

class _MedicationPickerState extends State<_MedicationPicker> {
  final _q = TextEditingController();
  List<MedicationOption>? _results;
  String? _error;
  int _gen = 0;

  @override
  void dispose() {
    _q.dispose();
    super.dispose();
  }

  Future<void> _search() async {
    final mine = ++_gen;
    if (_q.text.trim().length < 2) return setState(() => _results = null);
    try {
      final r = await widget.repository.medications(_q.text);
      if (mounted && mine == _gen) {
        setState(() {
          _results = r;
          _error = null;
        });
      }
    } catch (e) {
      if (mounted && mine == _gen) setState(() => _error = e is ApiException ? pharmacyProblem(e) : friendlyError(e));
    }
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: Text('Link "${widget.itemName}"'),
      content: SizedBox(
        width: 400,
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          TextField(controller: _q, autofocus: true, onChanged: (_) => _search(), decoration: const InputDecoration(labelText: 'Search the formulary', prefixIcon: Icon(Icons.search))),
          if (_error != null) Padding(padding: const EdgeInsets.only(top: 8), child: ErrorBanner(_error!)),
          const SizedBox(height: 8),
          Flexible(
            child: _results == null
                ? const Padding(padding: EdgeInsets.all(16), child: Text('Type at least 2 letters.'))
                : _results!.isEmpty
                    ? const Padding(padding: EdgeInsets.all(16), child: Text('No matching medicine.'))
                    : ListView(shrinkWrap: true, children: [for (final m in _results!) ListTile(title: Text(m.label), subtitle: m.isControlled ? const Text('Controlled') : null, onTap: () => Navigator.pop(context, m))]),
          ),
        ]),
      ),
      actions: [TextButton(onPressed: () => Navigator.pop(context), child: const Text('Cancel'))],
    );
  }
}

class _ProceedDialog extends StatefulWidget {
  const _ProceedDialog({required this.warnings, required this.needsReason});

  final List<RxWarning> warnings;
  final bool needsReason;

  @override
  State<_ProceedDialog> createState() => _ProceedDialogState();
}

class _ProceedDialogState extends State<_ProceedDialog> {
  bool _ack = false;
  final _reason = TextEditingController();

  @override
  void dispose() {
    _reason.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final ok = _ack && (!widget.needsReason || _reason.text.trim().length >= 15);
    return AlertDialog(
      title: const Text('Warnings to read'),
      content: SingleChildScrollView(
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
          for (final w in widget.warnings.where((w) => w.needsAcknowledgement || w.needsOverride)) Padding(padding: const EdgeInsets.only(bottom: 8), child: Text('• ${w.detail}')),
          CheckboxListTile(contentPadding: EdgeInsets.zero, value: _ack, onChanged: (v) => setState(() => _ack = v ?? false), title: const Text('I have read these warnings')),
          if (widget.needsReason) TextField(controller: _reason, maxLines: 3, maxLength: 2000, decoration: const InputDecoration(labelText: 'Clinical reason for going ahead', helperText: 'At least 15 characters. Required for an allergy or a contraindicated interaction; kept in the record'), onChanged: (_) => setState(() {})),
        ]),
      ),
      actions: [TextButton(onPressed: () => Navigator.pop(context), child: const Text('Cancel')), FilledButton(onPressed: ok ? () => Navigator.pop(context, (_ack, _reason.text.trim())) : null, child: const Text('Approve anyway'))],
    );
  }
}

class _RejectDialog extends StatefulWidget {
  const _RejectDialog();

  @override
  State<_RejectDialog> createState() => _RejectDialogState();
}

class _RejectDialogState extends State<_RejectDialog> {
  final _c = TextEditingController();

  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: const Text('Reject this prescription?'),
      content: TextField(controller: _c, autofocus: true, maxLines: 3, maxLength: 2000, decoration: const InputDecoration(labelText: 'Why (the prescriber sees this)'), onChanged: (_) => setState(() {})),
      actions: [TextButton(onPressed: () => Navigator.pop(context), child: const Text('Cancel')), FilledButton(onPressed: _c.text.trim().length >= 3 ? () => Navigator.pop(context, _c.text.trim()) : null, child: const Text('Reject'))],
    );
  }
}

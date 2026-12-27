import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/api_client.dart';
import '../../core/session.dart';
import '../../core/ui.dart';
import '../patients/allergy_box.dart';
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

  bool _stillUnlinked(PrescriptionDetail d) => d.items.any((i) => !i.stopped && !i.mapped && !_links.containsKey(i.id));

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

  Widget _statusPill(String status) => switch (status) {
        'issued' => const Pill('Waiting for a pharmacist\'s check', SaloraColors.amber, icon: Icons.schedule),
        'verified' => const Pill('Checked: ready to dispense', SaloraColors.info, icon: Icons.fact_check_outlined),
        'dispensed' => const Pill('Fully dispensed', SaloraColors.green, icon: Icons.check),
        'rejected' => const Pill('Rejected', SaloraColors.red, icon: Icons.close),
        'cancelled' => const Pill('Cancelled', SaloraColors.red, icon: Icons.close),
        _ => Pill(status, SaloraColors.muted),
      };

  @override
  Widget build(BuildContext context) {
    final d = _d;
    return Scaffold(
      appBar: AppBar(title: const Text('Prescription')),
      body: ScreenList(
        wide: true,
        onRefresh: _load,
        children: [
          if (_notice != null) Notice(_notice!),
          if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
          if (d == null && _error == null) const Placeholders(),
          if (d != null) ...[
            // The server compares names of medicines. It does not know that amoxicillin is a penicillin unless the formulary says so, so what the patient
            // is allergic to is always shown as well.
            Sides(main: [
              PatientHeader(name: d.patientName ?? 'Patient', lines: [[if (d.mrn != null) d.mrn!, if (d.dateOfBirth != null) 'born ${d.dateOfBirth}'].join(' · ')], pills: [_statusPill(d.status)]),
            ], side: [if (d.patientId != null) AllergyBox(d.patientId!, givingMedicine: true)]),
            for (final w in d.warnings)
              Notice(
                '${w.type == 'allergy' ? 'ALLERGY' : w.type == 'interaction' ? 'Interaction (${w.severity})' : 'Note'}: ${w.detail}',
                icon: w.type == 'allergy' ? Icons.warning_amber_rounded : w.type == 'interaction' ? Icons.compare_arrows : Icons.info_outline,
                tone: w.type == 'unmapped_medication' ? SaloraColors.info : SaloraColors.red,
              ),
            Sides(main: [
            const Heading('Items'),
            for (final i in d.items)
              Panel(children: [
                Text(i.name, style: Theme.of(context).textTheme.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
                if (i.stopped) const Padding(padding: EdgeInsets.only(top: 6), child: Pill('Stopped by the doctor: do not give it out', SaloraColors.red, icon: Icons.block)),
                if (i.isControlled) const Padding(padding: EdgeInsets.only(top: 6), child: Pill('Controlled', SaloraColors.red, icon: Icons.lock_outline)),
                if (i.directions.isNotEmpty) IconLine(Icons.schedule, i.directions),
                if ((i.instructions ?? '').isNotEmpty) IconLine(Icons.notes, i.instructions!),
                IconLine(Icons.medication_outlined, i.quantity == null ? 'No quantity given by the prescriber' : 'Quantity ${_qty(i.quantity!)}${d.status == 'verified' || i.dispensed > 0 ? ' · given ${_qty(i.dispensed)}${i.remaining == null ? '' : ' · ${_qty(i.remaining!)} left'}' : ''}'),
                if (i.mapped && i.medicationLabel != null) IconLine(Icons.link, 'Formulary: ${i.medicationLabel}'),
                if (!i.mapped && _links[i.id] != null) IconLine(Icons.link, 'Linking to: ${_links[i.id]!.label}${_links[i.id]!.isControlled ? ' (controlled)' : ''}'),
                if (!i.mapped && !i.stopped && d.status == 'issued') Padding(padding: const EdgeInsets.only(top: 12), child: OutlinedButton.icon(onPressed: _busy ? null : () => _link(i), icon: const Icon(Icons.link), label: Text(_links[i.id] == null ? 'Link to the formulary' : 'Change link'))),
              ]),
            ], side: [
            if (Desk.of(context)) const SizedBox(height: 16),
            ...nextSteps(context, [
            if (d.status == 'issued') ...[
              if (_stillUnlinked(d)) const Notice.info('Link every item to the formulary before approving.'),
              FilledButton(onPressed: _busy || _stillUnlinked(d) ? null : () => _approve(d), child: Text(_busy ? 'Working…' : d.needsOverride || d.needsAcknowledgement ? 'Review warnings and approve' : 'Approve')),
              const SizedBox(height: 4),
              TextButton(style: TextButton.styleFrom(foregroundColor: SaloraColors.red), onPressed: _busy ? null : () => _reject(d), child: const Text('Reject')),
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
            ]),
            ]),
          ],
        ],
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

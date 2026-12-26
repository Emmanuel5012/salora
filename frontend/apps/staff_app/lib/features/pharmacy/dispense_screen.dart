import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/api_client.dart';
import '../../core/session.dart';
import '../../core/ui.dart';
import '../patients/allergy_box.dart';
import 'pharmacy_repository.dart';

String _qty(double v) => v == v.roundToDouble() ? v.toInt().toString() : v.toString();

/// Hands over a checked prescription: from which stock location, and how much of each item. A controlled medicine needs a second person,
/// who confirms by typing THEIR OWN password on this phone; that password is sent once with the dispense and is never kept.
/// Everything is all-or-nothing on the server: if any line is refused, nothing is dispensed.
class DispenseScreen extends StatefulWidget {
  const DispenseScreen({super.key, required this.detail, this.repository});

  final PrescriptionDetail detail;
  final PharmacyRepository? repository;

  @override
  State<DispenseScreen> createState() => _DispenseScreenState();
}

class _DispenseScreenState extends State<DispenseScreen> {
  List<StockLocationOption>? _locations;
  String? _location;
  List<WitnessOption>? _witnesses;
  String? _witness;
  final Map<String, TextEditingController> _qty0 = {};
  final _override = TextEditingController();
  bool _askOverride = false;
  String? _error;
  bool _busy = false;

  PharmacyRepository get _repo => widget.repository ?? PharmacyRepository(context.read<Session>().api);

  List<RxItem> get _items => [for (final i in widget.detail.items) if ((i.remaining ?? 0) > 0) i];
  bool get _hasControlled => _items.any((i) => i.isControlled);

  @override
  void initState() {
    super.initState();
    for (final i in _items) {
      _qty0[i.id] = TextEditingController(text: _qty(i.remaining!));
    }
    WidgetsBinding.instance.addPostFrameCallback((_) => _loadLocations());
  }

  @override
  void dispose() {
    for (final c in _qty0.values) {
      c.dispose();
    }
    _override.dispose();
    super.dispose();
  }

  Future<void> _loadLocations() async {
    try {
      final all = await _repo.locations();
      final here = all.where((l) => widget.detail.facilityId.isEmpty || l.facilityId == widget.detail.facilityId).toList();
      if (!mounted) return;
      setState(() {
        _locations = here;
        if (here.length == 1) _location = here.first.id;
      });
      if (_location != null) _loadWitnesses();
    } catch (e) {
      if (mounted) setState(() => _error = e is ApiException ? pharmacyProblem(e) : friendlyError(e));
    }
  }

  Future<void> _loadWitnesses() async {
    if (!_hasControlled || _location == null) return;
    setState(() {
      _witnesses = null;
      _witness = null;
    });
    try {
      final w = await _repo.witnesses(_location!);
      if (mounted) setState(() => _witnesses = w);
    } catch (e) {
      if (mounted) setState(() => _error = e is ApiException ? pharmacyProblem(e) : friendlyError(e));
    }
  }

  /// The lines to send, or a problem in words. A blank or zero quantity leaves that item out.
  (List<DispenseLine>, String?) _lines() {
    final lines = <DispenseLine>[];
    for (final i in _items) {
      final text = _qty0[i.id]!.text.trim();
      if (text.isEmpty) continue;
      final q = double.tryParse(text);
      if (q == null || q < 0) return (const [], 'Enter a number for ${i.name}.');
      if (q == 0) continue;
      if (q > i.remaining! + 1e-9) return (const [], 'Only ${_qty(i.remaining!)} of ${i.name} remains to be dispensed.');
      lines.add(DispenseLine(itemId: i.id, quantity: q));
    }
    if (lines.isEmpty) return (const [], 'Enter how much of at least one item to dispense.');
    return (lines, null);
  }

  Future<void> _submit() async {
    final (lines, problem) = _lines();
    if (problem != null) return setState(() => _error = problem);
    final why = _override.text.trim();
    if (_askOverride && why.isNotEmpty && why.length < 15) return setState(() => _error = 'The reason for going ahead needs at least 15 characters.');
    if (_location == null) return setState(() => _error = 'Choose the stock location to dispense from.');
    final controlled = {for (final i in _items) if (i.isControlled && lines.any((l) => l.itemId == i.id)) i.id};
    String? password;
    WitnessOption? witness;
    if (controlled.isNotEmpty) {
      witness = _witnesses?.where((w) => w.membershipId == _witness).firstOrNull;
      if (witness == null) return setState(() => _error = 'A controlled medicine needs a witness. Choose who is witnessing.');
      password = await showDialog<String>(context: context, builder: (_) => _WitnessDialog(name: witness!.name));
      if (password == null || password.isEmpty || !mounted) return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await _repo.dispense(widget.detail.id, locationId: _location!, lines: lines, controlledItemIds: controlled, witnessMembershipId: witness?.membershipId, witnessPassword: password, overrideReason: _askOverride ? _override.text : null);
      password = null;                                                   // never kept
      if (mounted) Navigator.of(context).pop('Dispensed. Stock was reduced and the supply is recorded.');
    } on ApiException catch (e) {
      password = null;
      if (mounted) {
        setState(() {
          _error = pharmacyProblem(e);
          if (e.code == 'allergy_conflict') _askOverride = true;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final d = widget.detail;
    return Scaffold(
      appBar: AppBar(title: const Text('Dispense')),
      body: KeepTyping(
        fields: [..._qty0.values, _override],
        child: ScreenList(
        children: [
          PatientHeader(name: d.patientName ?? 'Patient', lines: [[if (d.mrn != null) d.mrn!, if (d.dateOfBirth != null) 'born ${d.dateOfBirth}'].join(' · ')]),
          if (d.patientId != null) AllergyBox(d.patientId!, givingMedicine: true),
          if (_locations == null && _error == null) const Center(child: CircularProgressIndicator()),
          if (_locations != null && _locations!.isEmpty) const Notice.info('There is no stock location at this pharmacy for you to dispense from.'),
          if (_locations != null && _locations!.length > 1)
            Padding(
              padding: const EdgeInsets.only(bottom: 12),
              child: DropdownButtonFormField<String>(
                value: _location,
                isExpanded: true,
                decoration: const InputDecoration(labelText: 'Dispense from'),
                items: [for (final l in _locations!) DropdownMenuItem(value: l.id, child: Text(l.name))],
                onChanged: (v) {
                  setState(() => _location = v);
                  _loadWitnesses();
                },
              ),
            ),
          if (_items.isEmpty) const Empty(icon: Icons.check, title: 'Nothing left to dispense', text: 'Everything on this prescription has been dispensed, or has no quantity set by the prescriber.'),
          if (_items.isNotEmpty)
            Panel(children: [
              const PanelTitle('How much of each'),
              const SizedBox(height: 8),
              for (final (n, i) in _items.indexed)
                Padding(
                  padding: EdgeInsets.only(bottom: n == _items.length - 1 ? 0 : 14),
                  child: TextField(
                    controller: _qty0[i.id],
                    keyboardType: const TextInputType.numberWithOptions(decimal: true),
                    decoration: InputDecoration(labelText: '${i.name}${i.isControlled ? ' (controlled)' : ''}', helperText: '${_qty(i.remaining!)} left to dispense'),
                  ),
                ),
            ]),
          if (_hasControlled) ...[
            const Notice('A controlled medicine needs a second pharmacy staff member to witness. They confirm by typing their own password when you press Dispense.', icon: Icons.lock_outline, tone: SaloraColors.amber),
            if (_location != null && _witnesses == null && _error == null) const Center(child: CircularProgressIndicator()),
            if (_witnesses != null && _witnesses!.isEmpty) const Padding(padding: EdgeInsets.only(bottom: 12), child: Text('No other pharmacy staff are available to witness at this location.')),
            if (_witnesses != null && _witnesses!.isNotEmpty)
              Padding(
                padding: const EdgeInsets.only(bottom: 16),
                child: DropdownButtonFormField<String>(
                  value: _witness,
                  isExpanded: true,
                  decoration: const InputDecoration(labelText: 'Witness'),
                  items: [for (final w in _witnesses!) DropdownMenuItem(value: w.membershipId, child: Text(w.name))],
                  onChanged: (v) => setState(() => _witness = v),
                ),
              ),
          ],
          if (_askOverride) ...[
            TextField(controller: _override, maxLines: 3, maxLength: 2000, decoration: const InputDecoration(labelText: 'Clinical reason for going ahead despite the allergy', helperText: 'At least 15 characters. Only if you have checked with the prescriber; kept in the record', helperMaxLines: 3)),
            const SizedBox(height: 12),
          ],
          if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
          FilledButton(onPressed: _busy || _items.isEmpty ? null : _submit, child: Text(_busy ? 'Dispensing…' : 'Dispense')),
        ],
      )),
    );
  }
}

class _WitnessDialog extends StatefulWidget {
  const _WitnessDialog({required this.name});

  final String name;

  @override
  State<_WitnessDialog> createState() => _WitnessDialogState();
}

class _WitnessDialogState extends State<_WitnessDialog> {
  final _pw = TextEditingController();
  bool _hide = true;

  @override
  void dispose() {
    _pw.clear();
    _pw.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      scrollable: true,
      title: Text('${widget.name}: confirm as witness'),
      content: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
        Text('${widget.name} must be here and type their own password. It is sent once to confirm they are present and is not kept.'),
        const SizedBox(height: 12),
        TextField(
          controller: _pw,
          obscureText: _hide,
          autofocus: true,
          autocorrect: false,
          enableSuggestions: false,
          onChanged: (_) => setState(() {}),
          decoration: InputDecoration(labelText: 'Witness password', suffixIcon: IconButton(tooltip: _hide ? 'Show' : 'Hide', icon: Icon(_hide ? Icons.visibility : Icons.visibility_off), onPressed: () => setState(() => _hide = !_hide))),
        ),
      ]),
      actions: [TextButton(onPressed: () => Navigator.pop(context), child: const Text('Cancel')), FilledButton(onPressed: _pw.text.isEmpty ? null : () => Navigator.pop(context, _pw.text), child: const Text('Confirm and dispense'))],
    );
  }
}

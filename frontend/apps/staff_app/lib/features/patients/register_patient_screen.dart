import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import 'person_fields.dart';
import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/session.dart';
import '../../core/ui.dart';
import '../appointments/appointment_repository.dart' show FacilityInfo;
import 'patient_detail_screen.dart';
import 'patient_repository.dart';
import 'registration_rules.dart';

/// Registers a new patient while online. The server looks for the same person first: a possible match is shown for a person to
/// decide (open the existing record, or confirm this is someone different); an exact identifier match must use the existing record.
class RegisterPatientScreen extends StatefulWidget {
  const RegisterPatientScreen({super.key, this.repository, this.facilities});

  final PatientRepository? repository;

  /// Tests supply the facilities; the app asks the server.
  final List<FacilityInfo>? facilities;

  @override
  State<RegisterPatientScreen> createState() => _RegisterPatientScreenState();
}

class _RegisterPatientScreenState extends State<RegisterPatientScreen> {
  final _first = TextEditingController();
  final _middle = TextEditingController();
  final _last = TextEditingController();
  final _dob = TextEditingController();
  final _phone = TextEditingController();
  final _email = TextEditingController();
  String _sex = '';
  List<FacilityInfo>? _facilities;
  String? _facility;
  String? _error;
  PossibleDuplicates? _duplicates;
  bool _saving = false;

  PatientRepository get _repo => widget.repository ?? PatientRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _loadFacilities());
  }

  @override
  void dispose() {
    for (final c in [_first, _middle, _last, _dob, _phone, _email]) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _loadFacilities() async {
    try {
      final list = widget.facilities ?? [for (final f in ((await context.read<Session>().api.get('facilities'))['data'] as List? ?? const [])) FacilityInfo((f as Map)['id'] as String, (f['name'] ?? '') as String)];
      if (!mounted) return;
      setState(() {
        _facilities = list;
        if (list.length == 1) _facility = list.first.id;
      });
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _pickDate() async {
    final now = DateTime.now();
    final initial = DateTime.tryParse(_dob.text.trim()) ?? DateTime(now.year - 30, now.month, now.day);
    final d = await showDatePicker(context: context, initialDate: initial.isAfter(now) ? now : initial, firstDate: DateTime(1900), lastDate: now);
    if (d != null) _dob.text = '${d.year}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';
  }

  Future<void> _save({bool confirmNotDuplicate = false}) async {
    final problem = checkNewPatient(firstName: _first.text, lastName: _last.text, dateOfBirth: _dob.text, sex: _sex);
    if (problem != null) return setState(() => _error = problem);
    if (_facility == null) return setState(() => _error = 'Choose the facility where the patient is being registered.');
    setState(() {
      _saving = true;
      _error = null;
      _duplicates = null;
    });
    try {
      final p = await _repo.register(
        facilityId: _facility!,
        firstName: _first.text,
        middleName: _middle.text,
        lastName: _last.text,
        dateOfBirth: _dob.text,
        sex: _sex,
        phone: _phone.text,
        email: _email.text,
        confirmNotDuplicate: confirmNotDuplicate,
      );
      if (!mounted) return;
      await Navigator.of(context).pushReplacement(MaterialPageRoute<void>(builder: (_) => PatientDetailScreen(patient: p)));
    } on PossibleDuplicates catch (d) {
      if (mounted) setState(() => _duplicates = d);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  void _open(DuplicateCandidate c) {
    Navigator.of(context).pushReplacement(MaterialPageRoute<void>(
      builder: (_) => PatientDetailScreen(patient: PatientSummary(id: c.patientId, mrn: c.mrn, name: c.name, dateOfBirth: c.dateOfBirth, sex: '', status: 'active')),
    ));
  }

  @override
  Widget build(BuildContext context) {
    final dup = _duplicates;
    return Scaffold(
      appBar: AppBar(title: const Text('Register new patient')),
      body: KeepTyping(
        fields: [_first, _middle, _last, _dob, _phone, _email],
        child: ScreenList(
        children: [
          PersonFields(first: _first, middle: _middle, last: _last, dob: _dob, sex: _sex, onSex: (v) => setState(() => _sex = v), onPickDate: _pickDate),
          Panel(children: [
            const PanelTitle('How to reach them'),
            const SizedBox(height: 8),
            Pair(
              Padding(padding: const EdgeInsets.only(bottom: 14), child: TextField(controller: _phone, keyboardType: TextInputType.phone, decoration: const InputDecoration(labelText: 'Phone (optional)'))),
              TextField(controller: _email, keyboardType: TextInputType.emailAddress, decoration: const InputDecoration(labelText: 'Email (optional)')),
              from: 520,
            ),
          ]),
          if (_facilities != null && _facilities!.length > 1)
            Padding(
              padding: const EdgeInsets.only(bottom: 16),
              child: DropdownButtonFormField<String>(
                value: _facility,
                isExpanded: true,
                decoration: const InputDecoration(labelText: 'Registered at'),
                items: [for (final f in _facilities!) DropdownMenuItem(value: f.id, child: Text(f.name))],
                onChanged: (v) => setState(() => _facility = v),
              ),
            ),
          if (_facilities != null && _facilities!.isEmpty) const Notice.info('You are not assigned to a facility, so you cannot register patients.'),
          if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
          if (dup != null) _DuplicateCard(duplicates: dup, onOpen: _open, onConfirm: dup.blocking || _saving ? null : () => _save(confirmNotDuplicate: true)),
          FilledButton(onPressed: _saving ? null : () => _save(), child: Text(_saving ? 'Saving…' : 'Register')),
        ],
      )),
    );
  }
}

class _DuplicateCard extends StatelessWidget {
  const _DuplicateCard({required this.duplicates, required this.onOpen, required this.onConfirm});

  final PossibleDuplicates duplicates;
  final void Function(DuplicateCandidate) onOpen;
  final VoidCallback? onConfirm;

  @override
  Widget build(BuildContext context) => Panel(color: SaloraColors.redSoft, children: [
        PanelTitle(duplicates.blocking ? 'This person is already registered.' : 'Someone similar is already registered.'),
        Text(duplicates.blocking ? 'The identifier matches an existing record, so use that record.' : 'Check whether this is the same person before registering again.'),
        const SizedBox(height: 12),
        for (final c in duplicates.candidates)
          RowCard(
            leading: Initials(c.name, person: true),
            title: c.name,
            text: '${c.mrn} · born ${c.dateOfBirth}${c.reasons.isEmpty ? '' : '\n${c.reasons.join(', ')}'}',
            actions: [FilledButton.tonal(onPressed: () => onOpen(c), child: const Text('Open'))],
          ),
        if (!duplicates.blocking) OutlinedButton(onPressed: onConfirm, child: const Text('This is a different person: register anyway', textAlign: TextAlign.center)),
      ]);
}

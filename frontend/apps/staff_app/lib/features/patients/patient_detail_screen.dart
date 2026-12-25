import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/session.dart';
import '../../core/ui.dart';
import '../vitals/vitals_screen.dart';
import '../encounters/encounter_list_screen.dart';
import '../lab/lab_screens.dart';
import '../records/records_screens.dart';
import 'patient_app_screen.dart';
import 'patient_repository.dart';

class PatientDetailScreen extends StatefulWidget {
  const PatientDetailScreen({super.key, required this.patient, this.repository, this.facilityId});

  /// The facility the person is working at (for example the queue's); defaults to the patient's registration facility.
  final String? facilityId;
  final PatientSummary patient;
  final PatientRepository? repository;

  @override
  State<PatientDetailScreen> createState() => _PatientDetailScreenState();
}

class _PatientDetailScreenState extends State<PatientDetailScreen> {
  PatientDetail? _detail;
  List<Allergy>? _allergies;
  String? _error;
  String? _allergyNote;
  bool _loading = true;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    final session = context.read<Session>();
    final repo = widget.repository ?? PatientRepository(session.api);
    try {
      final d = await repo.detail(widget.patient.id);
      if (mounted) setState(() => _detail = d);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
    // Allergies are clinical history: only asked for when the role may read it (the server decides, and may still refuse).
    if (session.can('patient-history.view')) {
      try {
        final a = await repo.allergies(widget.patient.id);
        if (mounted) setState(() => _allergies = a);
      } catch (e) {
        if (mounted) setState(() => _allergyNote = 'Allergies could not be loaded: ${friendlyError(e)}');
      }
    }
    if (mounted) setState(() => _loading = false);
  }

  @override
  Widget build(BuildContext context) {
    final p = widget.patient;
    final age = p.ageOn(DateTime.now());
    return Scaffold(
      appBar: AppBar(title: Text(p.name)),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          if (_loading) const LinearProgressIndicator(),
          if (_error != null) ErrorBanner(_error!),
          Card(
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(p.name, style: Theme.of(context).textTheme.titleLarge),
                  const SizedBox(height: 4),
                  Text('MRN ${p.mrn}'),
                  Text('Born ${p.dateOfBirth}${age == null ? '' : ' ($age years)'} · ${p.sex}'),
                  if (_detail?.bloodGroup != null) Text('Blood group ${_detail!.bloodGroup}'),
                ],
              ),
            ),
          ),
          if (context.watch<Session>().can('vitals.record') && (widget.facilityId ?? p.registeredFacilityId) != null) ...[
            const SizedBox(height: 12),
            FilledButton.icon(
              icon: const Icon(Icons.monitor_heart_outlined),
              label: const Text('Record vital signs'),
              onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => VitalsScreen(patient: p, facilityId: (widget.facilityId ?? p.registeredFacilityId)!))),
            ),
          ],
          if (context.watch<Session>().can('clinical-notes.view')) ...[
            const SizedBox(height: 8),
            OutlinedButton.icon(
              icon: const Icon(Icons.local_hospital_outlined),
              label: const Text('Visits and notes'),
              onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => EncounterListScreen(patient: p, facilityId: widget.facilityId))),
            ),
          ],
          if (context.watch<Session>().can('lab-results.view')) ...[
            const SizedBox(height: 8),
            OutlinedButton.icon(
              icon: const Icon(Icons.science_outlined),
              label: const Text('Lab results'),
              onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => LabRequestListScreen(patient: p))),
            ),
          ],
          if (context.watch<Session>().can('prescriptions.view')) ...[
            const SizedBox(height: 8),
            OutlinedButton.icon(
              icon: const Icon(Icons.medication_outlined),
              label: const Text('Prescriptions'),
              onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => PatientPrescriptionsScreen(patient: p))),
            ),
          ],
          if (context.watch<Session>().can('patients.update')) ...[
            const SizedBox(height: 8),
            OutlinedButton.icon(
              icon: const Icon(Icons.phonelink_outlined),
              label: const Text('Patient app'),
              onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => PatientAppScreen(patient: p))),
            ),
          ],
          if (context.watch<Session>().can('clinical-notes.sign') && (widget.facilityId ?? p.registeredFacilityId) != null) ...[
            const SizedBox(height: 8),
            OutlinedButton.icon(
              icon: const Icon(Icons.heart_broken_outlined),
              label: const Text('Record a death'),
              onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => DeathRecordScreen(patient: p, facilityId: (widget.facilityId ?? p.registeredFacilityId)!))),
            ),
          ],
          if (_allergies != null) ...[
            const SizedBox(height: 12),
            Card(
              color: _allergies!.isEmpty ? null : Theme.of(context).colorScheme.errorContainer,
              child: Padding(
                padding: const EdgeInsets.all(16),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text('Allergies', style: Theme.of(context).textTheme.titleMedium),
                    const SizedBox(height: 4),
                    if (_allergies!.isEmpty) const Text('None recorded') else for (final a in _allergies!) Text('${a.allergen} (${a.severity.replaceAll('_', ' ')})'),
                  ],
                ),
              ),
            ),
          ],
          if (_allergyNote != null) Padding(padding: const EdgeInsets.only(top: 12), child: Text(_allergyNote!)),
          if (_detail != null && _detail!.phones.isNotEmpty) ...[const SizedBox(height: 12), _section(context, 'Contacts', _detail!.phones)],
          if (_detail != null && _detail!.identifiers.isNotEmpty) ...[const SizedBox(height: 12), _section(context, 'Identifiers', _detail!.identifiers)],
        ],
      ),
    );
  }

  Widget _section(BuildContext context, String title, List<String> lines) => Card(
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [Text(title, style: Theme.of(context).textTheme.titleMedium), const SizedBox(height: 4), for (final l in lines) Text(l)]),
        ),
      );
}

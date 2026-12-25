import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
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

  /// Opened from a queue, only the name and number are known at first; the rest comes with the record.
  PatientSummary get _patient {
    final p = widget.patient, d = _detail?.summary;
    if (d == null || p.dateOfBirth.isNotEmpty) return p;
    return PatientSummary(id: p.id, mrn: p.mrn.isEmpty ? d.mrn : p.mrn, name: p.name, dateOfBirth: d.dateOfBirth, sex: d.sex, status: d.status, registeredFacilityId: p.registeredFacilityId ?? d.registeredFacilityId);
  }

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    final p = _patient;
    final age = p.ageOn(DateTime.now());
    final facility = widget.facilityId ?? p.registeredFacilityId;
    void go(Widget screen) => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => screen));
    final actions = [
      if (session.can('clinical-notes.view')) (Icons.local_hospital_outlined, SaloraColors.teal, 'Visits and notes', () => go(EncounterListScreen(patient: p, facilityId: widget.facilityId))),
      if (session.can('lab-results.view')) (Icons.science_outlined, SaloraColors.blue, 'Lab results', () => go(LabRequestListScreen(patient: p))),
      if (session.can('prescriptions.view')) (Icons.medication_outlined, SaloraColors.green, 'Prescriptions', () => go(PatientPrescriptionsScreen(patient: p))),
      if (session.can('patients.update')) (Icons.phonelink_outlined, SaloraColors.violet, 'Patient app', () => go(PatientAppScreen(patient: p))),
    ];
    return Scaffold(
      appBar: AppBar(title: const Text('Patient')),
      body: ScreenList(
        children: [
          if (_loading) const Padding(padding: EdgeInsets.only(bottom: 12), child: LinearProgressIndicator()),
          if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
          PatientHeader(
            name: p.name,
            lines: [p.mrn.startsWith('MRN') ? p.mrn : 'MRN ${p.mrn}', [if (p.dateOfBirth.isNotEmpty) 'Born ${p.dateOfBirth}${age == null ? '' : ' ($age years)'}', if (p.sex.isNotEmpty) p.sex].join(' · ')],
            pills: [
              if (p.status.isNotEmpty && p.status != 'active') Pill(p.status, SaloraColors.red),
              if (_detail?.bloodGroup != null) Pill('Blood group ${_detail!.bloodGroup}', SaloraColors.violet, icon: Icons.bloodtype_outlined),
            ],
          ),
          // Before any button: what is given or prescribed next depends on it.
          if (_allergies != null && _allergies!.isNotEmpty)
            Panel(color: SaloraColors.redSoft, children: [
              const PanelTitle('Allergies'),
              for (final a in _allergies!) IconLine(Icons.warning_amber_rounded, '${a.allergen} (${a.severity.replaceAll('_', ' ')})', tone: SaloraColors.red),
            ]),
          if (_allergies != null && _allergies!.isEmpty) const Panel(children: [PanelTitle('Allergies'), Text('None recorded')]),
          if (_allergyNote != null) Notice(_allergyNote!, icon: Icons.warning_amber_rounded, tone: SaloraColors.amber),
          if (session.can('vitals.record') && facility != null)
            Padding(
              padding: const EdgeInsets.only(bottom: 12),
              child: FilledButton.icon(icon: const Icon(Icons.monitor_heart_outlined), label: const Text('Record vital signs'), onPressed: () => go(VitalsScreen(patient: p, facilityId: facility))),
            ),
          if (actions.isNotEmpty)
            Card(
              margin: const EdgeInsets.only(bottom: 12),
              clipBehavior: Clip.antiAlias,
              child: Column(children: [
                for (final (i, a) in actions.indexed) ...[
                  if (i > 0) const Divider(height: 1),
                  ListTile(leading: ToneIcon(a.$1, a.$2), title: Text(a.$3, style: const TextStyle(color: SaloraColors.navy, fontWeight: FontWeight.w600)), trailing: const Icon(Icons.chevron_right), onTap: a.$4),
                ],
              ]),
            ),
          if (_detail != null && _detail!.phones.isNotEmpty) Panel(children: [const PanelTitle('Contacts'), for (final l in _detail!.phones) IconLine(Icons.call_outlined, l.replaceAll('_', ' '))]),
          if (_detail != null && _detail!.identifiers.isNotEmpty) Panel(children: [const PanelTitle('Identifiers'), for (final l in _detail!.identifiers) IconLine(Icons.badge_outlined, l)]),
          // Last and quiet, so it is never pressed on the way to something else. The screen it opens asks again.
          if (session.can('clinical-notes.sign') && facility != null)
            Center(child: TextButton(style: TextButton.styleFrom(foregroundColor: SaloraColors.muted), onPressed: () => go(DeathRecordScreen(patient: p, facilityId: facility)), child: const Text('Record a death'))),
        ],
      ),
    );
  }
}

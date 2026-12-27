import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/session.dart';
import '../../core/ui.dart';
import '../vitals/vitals_screen.dart';
import 'allergy_box.dart';
import '../appointments/book_appointment_screen.dart';
import '../encounters/encounter_list_screen.dart';
import '../emergency/emergency_repository.dart' show worksInEmergency;
import '../emergency/emergency_screens.dart';
import '../theatre/theatre_repository.dart' show worksInTheatre;
import '../theatre/theatre_screen.dart' show PatientOperationsScreen;
import '../imaging/imaging_repository.dart' show readsImaging;
import '../imaging/imaging_screens.dart';
import '../lab/lab_screens.dart';
import '../records/records_screens.dart';
import '../wards/stay_forms.dart';
import '../wards/stay_screen.dart';
import '../wards/ward_repository.dart';
import 'patient_app_screen.dart';
import 'patient_repository.dart';
import 'record_blocks.dart';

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
  String? _error;
  bool _loading = true;

  /// The stay that is going on, if this patient is in a bed now. Only trusted once [_stayKnown].
  Stay? _stay;
  bool _stayKnown = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      _load();
      _findStay();
    });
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
    if (mounted) setState(() => _loading = false);
  }

  Future<void> _findStay() async {
    final session = context.read<Session>();
    if (!seesWards(session)) return;
    try {
      final now = await WardRepository(session.api).staysOf(widget.patient.id, now: true);
      if (mounted) {
        setState(() {
          _stay = now.firstOrNull;
          _stayKnown = true;
        });
      }
    } catch (_) {
      // Without an answer nothing is said about a stay: not that there is one, and not that there is none.
      if (mounted) setState(() => _stayKnown = false);
    }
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
    Future<void> ward(Future<void> Function() visit) async {
      await visit();
      if (mounted) await _findStay();
    }

    Future<void> show(Widget screen) => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => screen));

    final desk = Desk.of(context), stay = _stay;
    final actions = [
      if (stay != null) (Icons.bed_outlined, SaloraColors.brand, 'Current hospital stay', () => ward(() => show(StayScreen(stayId: stay.id)))),
      if (_stayKnown && stay == null && session.can('admissions.manage') && const ['', 'active'].contains(p.status)) (Icons.bed_outlined, SaloraColors.brand, 'Admit to a ward', () => ward(() => admit(context, p))),
      if (!desk && seesWards(session)) (Icons.history, SaloraColors.brand, 'Hospital stays', () => ward(() => show(PatientStaysScreen(patient: p)))),
      if (session.can('appointments.manage')) (Icons.event_available_outlined, SaloraColors.info, 'Book an appointment', () => go(BookAppointmentScreen(patient: p))),
      if (!desk && session.can('clinical-notes.view')) (Icons.local_hospital_outlined, SaloraColors.brand, 'Visits and notes', () => go(EncounterListScreen(patient: p, facilityId: widget.facilityId))),
      // On a computer the newest of these are on the page itself, with a way to all of them.
      if (!desk && session.can('lab-results.view')) (Icons.science_outlined, SaloraColors.info, 'Lab results', () => go(LabRequestListScreen(patient: p))),
      if (!desk && readsImaging(session)) (Icons.sensor_occupied_outlined, SaloraColors.accent, 'X-ray and scans', () => go(PatientImagingScreen(patient: p))),
      if (worksInEmergency(session)) (Icons.emergency_outlined, SaloraColors.red, 'Emergency visits', () => go(PatientEmergencyScreen(patient: p))),
      if (worksInTheatre(session)) (Icons.healing_outlined, SaloraColors.accent, 'Operations', () => go(PatientOperationsScreen(patient: p))),
      if (!desk && session.can('prescriptions.view')) (Icons.medication_outlined, SaloraColors.green, 'Prescriptions', () => go(PatientPrescriptionsScreen(patient: p))),
      if (session.can('patients.update')) (Icons.phonelink_outlined, SaloraColors.accent, 'Patient app', () => go(PatientAppScreen(patient: p))),
    ];
    return Scaffold(
      appBar: AppBar(title: const Text('Patient')),
      body: ScreenList(
        wide: true,
        children: [
          // On a computer the line has a place of its own, so nothing below it moves when the record has loaded.
          if (desk) SizedBox(height: 12, child: _loading ? const Align(alignment: Alignment.topCenter, child: LinearProgressIndicator()) : null),
          if (!desk && _loading) const Padding(padding: EdgeInsets.only(bottom: 12), child: LinearProgressIndicator()),
          if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
          // Who it is and what they are allergic to always come first and stay where they are: beside each other on a computer, one under the other on a phone.
          Sides(main: [
          PatientHeader(
            name: p.name,
            lines: [p.mrn.startsWith('MRN') ? p.mrn : 'MRN ${p.mrn}', [if (p.dateOfBirth.isNotEmpty) 'Born ${p.dateOfBirth}${age == null ? '' : ' ($age years)'}', if (p.sex.isNotEmpty) p.sex].join(' · ')],
            pills: [
              if (p.status.isNotEmpty && p.status != 'active') Pill(p.status, SaloraColors.red),
              if (stay != null) Pill('In hospital: ${stay.place}', SaloraColors.brandStrong, icon: Icons.bed_outlined),
              if (_detail?.bloodGroup != null) Pill('Blood group ${_detail!.bloodGroup}', SaloraColors.accent, icon: Icons.bloodtype_outlined),
            ],
          ),
          ], side: [
          // Before any button: what is given or prescribed next depends on it.
          AllergyBox(p.id, repository: widget.repository),
          ]),
          Sides(main: desk ? recordBlocks(context, p, facilityId: widget.facilityId, stayId: stay?.id) : const [], side: [
          if (desk) const SizedBox(height: 16),
          if (session.can('vitals.record') && facility != null)
            Padding(
              padding: const EdgeInsets.only(bottom: 12),
              child: FilledButton.icon(icon: const Icon(Icons.monitor_heart_outlined), label: const Text('Record vital signs'), onPressed: () => go(VitalsScreen(patient: p, facilityId: facility))),
            ),
          if (desk && session.can('encounters.manage') && facility != null)
            Padding(
              padding: const EdgeInsets.only(bottom: 12),
              child: OutlinedButton.icon(icon: const Icon(Icons.add), label: const Text('Start a visit'), onPressed: () => go(EncounterListScreen(patient: p, facilityId: widget.facilityId, startNow: true))),
            ),
          if (actions.isNotEmpty)
            Card(
              margin: const EdgeInsets.only(bottom: 12),
              clipBehavior: Clip.antiAlias,
              child: Column(children: [
                for (final (i, a) in actions.indexed) ...[
                  if (i > 0) const Divider(height: 1),
                  ListTile(leading: ToneIcon(a.$1, a.$2), title: Text(a.$3, style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w600)), trailing: const Icon(Icons.chevron_right), onTap: a.$4),
                ],
              ]),
            ),
          if (_detail != null && _detail!.phones.isNotEmpty) Panel(children: [const PanelTitle('Contacts'), for (final l in _detail!.phones) IconLine(Icons.call_outlined, l.replaceAll('_', ' '))]),
          if (_detail != null && _detail!.identifiers.isNotEmpty) Panel(children: [const PanelTitle('Identifiers'), for (final l in _detail!.identifiers) IconLine(Icons.badge_outlined, l)]),
          // Last and quiet, so it is never pressed on the way to something else. The screen it opens asks again.
          if (session.can('clinical-notes.sign') && facility != null)
            Center(child: TextButton(style: TextButton.styleFrom(foregroundColor: SaloraColors.muted), onPressed: () => go(DeathRecordScreen(patient: p, facilityId: facility)), child: const Text('Record a death'))),
          ]),
        ],
      ),
    );
  }
}

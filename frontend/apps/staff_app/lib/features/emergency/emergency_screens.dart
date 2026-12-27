import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/work_list.dart';
import '../lab/lab_worklist_screen.dart' show waited;
import '../nursing/nursing_repository.dart' show dayAndTime;
import '../nursing/ward_part.dart' show openPage;
import '../patients/patient_repository.dart';
import '../wards/ward_repository.dart' show ageText, facilityNames;
import 'arrive_screen.dart';
import 'emergency_repository.dart';
import 'emergency_visit_screen.dart';

Pill triagePill(String colour, {int? count}) => Pill(
      [if (count != null) '$count', triageText(colour)].join(' '),
      switch (colour) { 'red' => SaloraColors.red, 'orange' || 'yellow' => SaloraColors.amber, 'green' => SaloraColors.green, _ => SaloraColors.info },
      icon: colour == 'red' ? Icons.priority_high : colour == 'orange' ? Icons.keyboard_double_arrow_up : Icons.circle,
    );

/// Where somebody stands, in words.
Pill emergencyPill(EmergencyRow r) => switch (r.status) {
      'waiting_triage' => const Pill('To be triaged', SaloraColors.red, icon: Icons.priority_high),
      'waiting' => const Pill('Waiting for a doctor', SaloraColors.info, icon: Icons.hourglass_empty),
      'in_treatment' => Pill(r.mine ? 'You see this patient' : r.clinician.isEmpty ? 'Being treated' : 'Seen by ${r.clinician}', SaloraColors.brandStrong, icon: Icons.medical_services_outlined),
      'admitted' => const Pill('Admitted to a ward', SaloraColors.green, icon: Icons.bed_outlined),
      'deceased' => const Pill('Died', SaloraColors.muted, icon: Icons.remove),
      _ => Pill(outcomeText(r.status), r.status == 'lwbs' ? SaloraColors.amber : SaloraColors.green, icon: r.status == 'lwbs' ? Icons.directions_walk : Icons.check),
    };

/// Who is in the department. Without [patient] it is clear from the page whose visits they are.
Widget emergencyRows(BuildContext context, List<EmergencyRow> rows, {bool patient = true, String? place, Map<String, String> places = const {}, EmergencyRepository? repository, required DateTime now, required Future<void> Function(String? said) onBack}) => Rows(
      titleHead: patient ? 'Patient and complaint' : 'Complaint',
      stateHead: 'State',
      children: [
        for (final r in rows)
          RowCard(
            edge: !r.isOpen ? null : r.resusSince != null || r.colour == 'red' || r.status == 'waiting_triage' ? SaloraColors.red : const ['orange', 'yellow'].contains(r.colour) ? SaloraColors.amber : null,
            title: patient ? r.name : r.complaint.isEmpty ? 'Emergency visit' : r.complaint,
            text: [
              if (patient && r.complaint.isNotEmpty) r.complaint,
              [
                if (patient && r.known) ageText(r.born, now) ?? '',
                if (patient && r.known) r.sex,
                arrivalText(r.mode).toLowerCase(),
                if (r.arrivedAt != null)
                  switch (r.status) {
                    'waiting_triage' || 'waiting' => waited(r.arrivedAt!, now),
                    'in_treatment' => 'came ${dayAndTime(r.arrivedAt!, now)}',
                    _ => 'came ${dayAndTime(r.arrivedAt!, now)}${r.closedAt == null ? '' : ', left ${dayAndTime(r.closedAt!, now)}'}',
                  },
                if (places.length > 1) places[r.facilityId] ?? '',
              ].where((w) => w.isNotEmpty).join(' · '),
            ].join('\n'),
            pills: [if (r.resusSince != null && r.isOpen) const Pill('Resuscitation under way', SaloraColors.red, icon: Icons.monitor_heart_outlined), if (r.colour.isNotEmpty) triagePill(r.colour), emergencyPill(r)],
            onTap: () async => onBack(await openPage(context, EmergencyVisitScreen(visitId: r.id, repository: repository), place: place)),
          ),
      ],
    );

/// Everybody in the emergency department: who was not looked at yet, then the most urgent, then the one who waited longest. The server decides the order.
class EmergencyScreen extends StatefulWidget {
  const EmergencyScreen({super.key, this.repository, this.lookEvery = const Duration(seconds: 30), this.now = DateTime.now});

  final EmergencyRepository? repository;
  final Duration? lookEvery;
  final DateTime Function() now;

  @override
  State<EmergencyScreen> createState() => _EmergencyScreenState();
}

class _EmergencyScreenState extends State<EmergencyScreen> {
  final _list = GlobalKey<WorkListState<EmergencyRow>>();
  Map<String, String> _places = const {};
  String? _said;

  EmergencyRepository get _repo => widget.repository ?? EmergencyRepository(context.read<Session>().api);

  static const _steps = [('open', 'All here'), ('waiting_triage', 'To triage'), ('waiting', 'Waiting for a doctor'), ('in_treatment', 'Being treated'), ('left', 'Left, last 24 hours')];

  Future<WorkPage<EmergencyRow>> _ask(String step, {String? page}) async {
    final left = step == 'left', all = await _repo.board(left: left);
    if (_places.isEmpty && {for (final r in all) r.facilityId}.length > 1) _places = await facilityNames(_repo.api);
    return (
      rows: [for (final r in all) if (left || step == 'open' || r.status == step) r],
      next: null,
      counts: left ? const <String, int>{} : {'open': all.length, for (final (s, _) in _steps.sublist(1, 4)) s: all.where((r) => r.status == s).length},
    );
  }

  Future<void> _back(String? said) async {
    if (mounted) setState(() => _said = said);
    await _list.currentState?.refresh();
  }

  @override
  Widget build(BuildContext context) => WorkScreen(
        title: 'Emergency',
        actions: [IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: () => _list.currentState?.refresh())],
        icon: Icons.add,
        label: 'Somebody arrived',
        onPressed: () async => _back(await arrive(context, repository: widget.repository, now: widget.now)),
        body: WorkList<EmergencyRow>(
          key: _list,
          steps: _steps,
          ask: _ask,
          lookEvery: widget.lookEvery,
          underButton: true,
          sign: (r) => '${r.id}${r.status}${r.colour}${r.patientId}${r.clinician}${r.resusSince}',
          above: [if (_said != null) Notice(_said!)],
          empty: (step) => Empty(
            icon: Icons.emergency_outlined,
            title: switch (step) {
              'waiting_triage' => 'Everybody has been triaged.',
              'waiting' => 'Nobody is waiting for a doctor.',
              'in_treatment' => 'Nobody is being treated.',
              'left' => 'Nobody has left in the last 24 hours.',
              _ => 'Nobody is in the emergency department.',
            },
          ),
          rows: (rows, _) => emergencyRows(context, rows, places: _places, repository: widget.repository, now: widget.now(), onBack: _back),
        ),
      );
}

/// The emergency visits of one patient, from their record.
class PatientEmergencyScreen extends StatefulWidget {
  const PatientEmergencyScreen({super.key, required this.patient, this.repository, this.now = DateTime.now});

  final PatientSummary patient;
  final EmergencyRepository? repository;
  final DateTime Function() now;

  @override
  State<PatientEmergencyScreen> createState() => _PatientEmergencyScreenState();
}

class _PatientEmergencyScreenState extends State<PatientEmergencyScreen> {
  final _list = GlobalKey<WorkListState<EmergencyRow>>();

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: const Text('Emergency visits')),
        body: WorkList<EmergencyRow>(
          key: _list,
          steps: const [('all', 'All')],
          lookEvery: null,
          ask: (_, {page}) async => (rows: await (widget.repository ?? EmergencyRepository(context.read<Session>().api)).visitsOf(widget.patient.id), next: null, counts: const <String, int>{}),
          sign: (r) => r.id,
          above: [PatientHeader(name: widget.patient.name, lines: [[widget.patient.mrn, if (widget.patient.dateOfBirth.isNotEmpty) 'born ${widget.patient.dateOfBirth}'].join(' · ')])],
          empty: (_) => const Empty(icon: Icons.emergency_outlined, title: 'No emergency visits yet.'),
          rows: (rows, reload) => emergencyRows(context, rows, patient: false, repository: widget.repository, now: widget.now(), onBack: (_) => reload()),
        ),
      );
}

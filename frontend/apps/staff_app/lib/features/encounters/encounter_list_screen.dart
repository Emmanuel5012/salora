import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/session.dart';
import '../../core/ui.dart';
import '../patients/patient_repository.dart';
import '../vitals/vitals_screen.dart' show stamp;
import 'encounter_repository.dart';
import 'encounter_screen.dart';

String encounterTypeLabel(String t) => switch (t) { 'outpatient' => 'Outpatient visit', 'inpatient' => 'Inpatient stay', 'emergency' => 'Emergency visit', 'telemedicine' => 'Telemedicine', _ => t };

Pill visitPill(EncounterSummary e) => switch (e.status) {
      'open' => const Pill('Open', SaloraColors.brandStrong, icon: Icons.schedule),
      'completed' => Pill((e.disposition ?? '').isEmpty ? 'Completed' : dispositionLabel(e.disposition), SaloraColors.green, icon: Icons.check),
      _ => const Pill('Cancelled', SaloraColors.red, icon: Icons.close),
    };

/// A patient's visits, newest first, and (for people who manage encounters) a way to start one.
class EncounterListScreen extends StatefulWidget {
  const EncounterListScreen({super.key, required this.patient, this.facilityId, this.repository, this.startNow = false});

  final PatientSummary patient;

  /// Opened to begin a visit: the question what kind of visit comes straight away.
  final bool startNow;

  /// The facility the person is working at; defaults to the patient's registration facility.
  final String? facilityId;
  final EncounterRepository? repository;

  @override
  State<EncounterListScreen> createState() => _EncounterListScreenState();
}

class _EncounterListScreenState extends State<EncounterListScreen> {
  List<EncounterSummary>? _items;
  String? _error;
  int _loadId = 0;

  EncounterRepository get _repo => widget.repository ?? EncounterRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      _load();
      if (widget.startNow) _start();
    });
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

  Future<void> _start() async {
    final facility = widget.facilityId ?? widget.patient.registeredFacilityId;
    if (facility == null) {
      setState(() => _error = 'This patient has no registration facility, so there is nowhere to start a visit.');
      return;
    }
    final choice = await showDialog<(String, String)>(context: context, builder: (_) => _StartDialog(name: widget.patient.name));
    if (choice == null || !mounted) return;
    try {
      final e = await _repo.start(patientId: widget.patient.id, facilityId: facility, type: choice.$1, chiefComplaint: choice.$2);
      if (!mounted) return;
      await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => EncounterScreen(patient: widget.patient, encounterId: e.id, repository: widget.repository)));
      if (mounted) await _load();
    } catch (err) {
      if (mounted) setState(() => _error = friendlyError(err));
    }
  }

  @override
  Widget build(BuildContext context) {
    final mayStart = context.watch<Session>().can('encounters.manage');
    final hasOpen = _items?.any((e) => e.isOpen) ?? false;
    final p = widget.patient;
    return WorkScreen(
      title: 'Visits',
      icon: Icons.add,
      label: hasOpen ? 'Start another visit' : 'Start a visit',
      onPressed: mayStart ? _start : null,
      body: ScreenList(
        wide: true,
        onRefresh: _load,
        underButton: true,
        children: [
          PatientHeader(name: p.name, lines: [[p.mrn, if (p.dateOfBirth.isNotEmpty) 'born ${p.dateOfBirth}'].join(' · ')]),
          if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
          if (_items == null && _error == null) const Placeholders(),
          if (_items != null && _items!.isEmpty) const Empty(icon: Icons.local_hospital_outlined, title: 'No visits yet.'),
          Rows(titleHead: 'Visit', stateHead: 'State', children: [
          for (final e in _items ?? const <EncounterSummary>[])
            RowCard(
              leading: ToneIcon(e.type == 'emergency' ? Icons.emergency_outlined : e.type == 'inpatient' ? Icons.bed_outlined : e.type == 'telemedicine' ? Icons.videocam_outlined : Icons.local_hospital_outlined, e.isOpen ? SaloraColors.brand : SaloraColors.muted),
              title: encounterTypeLabel(e.type),
              text: e.startedAt == null ? '' : stamp(e.startedAt!),
              pills: [visitPill(e)],
              onTap: () async {
                await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => EncounterScreen(patient: widget.patient, encounterId: e.id, repository: widget.repository)));
                if (mounted) await _load();
              },
            ),
          ]),
        ],
      ),
    );
  }
}

class _StartDialog extends StatefulWidget {
  const _StartDialog({required this.name});

  final String name;

  @override
  State<_StartDialog> createState() => _StartDialogState();
}

class _StartDialogState extends State<_StartDialog> {
  String _type = 'outpatient';
  final _complaint = TextEditingController();

  @override
  void dispose() {
    _complaint.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      scrollable: true,
      title: Text('Start a visit for ${widget.name}'),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          DropdownButtonFormField<String>(
            isExpanded: true,
            value: _type,
            decoration: const InputDecoration(labelText: 'Kind of visit'),
            items: [for (final t in const ['outpatient', 'inpatient', 'emergency', 'telemedicine']) DropdownMenuItem(value: t, child: Text(encounterTypeLabel(t)))],
            onChanged: (v) => setState(() => _type = v ?? _type),
          ),
          const SizedBox(height: 8),
          TextField(controller: _complaint, maxLines: 3, maxLength: 2000, decoration: const InputDecoration(labelText: 'Reason for the visit (optional)')),
        ],
      ),
      actions: [TextButton(onPressed: () => Navigator.pop(context), child: const Text('Cancel')), FilledButton(onPressed: () => Navigator.pop(context, (_type, _complaint.text)), child: const Text('Start'))],
    );
  }
}

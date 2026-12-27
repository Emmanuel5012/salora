import 'package:flutter/material.dart';

import '../../core/api_client.dart';
import '../../core/parts.dart';
import '../vitals/vitals_screen.dart' show stamp;
import '../wards/stay_forms.dart' show BedPicker, ChosenBed;
import '../wards/ward_repository.dart';
import 'emergency_repository.dart';
import 'emergency_visit_screen.dart';

/// How the visit ends. Closes with what to say.
class LeaveScreen extends StatefulWidget {
  const LeaveScreen({super.key, required this.visit, required this.repository, this.outcome, this.now = DateTime.now});

  final EmergencyVisit visit;
  final EmergencyRepository repository;

  /// The outcome that is clear already, when the page is opened for it.
  final String? outcome;
  final DateTime Function() now;

  @override
  State<LeaveScreen> createState() => _LeaveScreenState();
}

class _LeaveScreenState extends State<LeaveScreen> with Busy {
  final _note = TextEditingController(), _reason = TextEditingController(), _cause = TextEditingController();
  late String? _outcome = widget.outcome;
  ChosenBed? _at;
  List<Doctor> _doctors = const [];
  String? _doctor;
  DateTime? _died;
  int _again = 0;

  @override
  void initState() {
    super.initState();
    if (widget.visit.may('admit')) _names();
  }

  @override
  void dispose() {
    _note.dispose();
    _reason.dispose();
    _cause.dispose();
    super.dispose();
  }

  Future<void> _names() async {
    try {
      final list = await widget.repository.doctors(widget.visit.facilityId);
      if (!mounted) return;
      setState(() {
        _doctors = list;
        _doctor = list.where((d) => d.isYou).firstOrNull?.id;
      });
    } catch (_) {
      // Who is responsible may be left open, so the form works without the names.
    }
  }

  Future<void> _pick() async {
    final now = widget.now(), first = widget.visit.arrivedAt ?? now;
    final d = await showDatePicker(context: context, initialDate: _died ?? now, firstDate: DateTime(first.year, first.month, first.day), lastDate: now);
    if (d == null || !mounted) return;
    final t = await showTimePicker(context: context, initialTime: TimeOfDay.fromDateTime(_died ?? now));
    if (t != null) setState(() => _died = DateTime(d.year, d.month, d.day, t.hour, t.minute));
  }

  Future<void> _save() async {
    final v = widget.visit, who = v.known ? v.name : 'this patient', at = _at, died = _outcome == 'deceased';
    final sure = await ask(
      context,
      title: died ? 'Record the death of $who?' : '${outcomeText(_outcome!)}?',
      text: died
          ? 'Time of death: ${stamp(_died!)}. ${v.known ? 'The record is marked as deceased, and open visits, appointments and prescriptions are closed.' : 'The death is put on the record of the patient as soon as somebody says who it is.'}'
          : 'The emergency visit of $who ends now.${at == null || _outcome != 'admitted' ? '' : ' They get bed ${at.bed.label} in ${at.ward.name}.'}',
      yes: died ? 'Record the death' : 'End the visit',
    );
    if (!sure || !mounted) return;
    await run(() async {
      try {
        await widget.repository.close(v.id, _outcome!,
            note: _note.text.trim(), bedId: _outcome == 'admitted' ? at!.bed.id : null, reason: _reason.text.trim(), doctorId: _outcome == 'admitted' ? _doctor : null, diedAt: died ? _died : null, cause: _cause.text.trim());
      } on ApiException catch (e) {
        // Someone else was quicker: show what is free now.
        if (mounted && const ['bed_unavailable', 'ward_inactive'].contains(e.code)) {
          setState(() {
            _again++;
            _at = null;
          });
        }
        rethrow;
      }
      if (mounted) Navigator.of(context).pop(died ? 'The death is recorded and the visit has ended.' : 'The visit has ended: ${outcomeText(_outcome!).toLowerCase()}.');
    });
  }

  String? get _missing => switch (_outcome) {
        null => 'Choose how it ends',
        'admitted' when _at == null => 'Choose a bed',
        'admitted' when _reason.text.trim().length < 5 => 'Write why they are admitted',
        'deceased' when _died == null => 'Choose the time of death',
        _ => null,
      };

  @override
  Widget build(BuildContext context) {
    final v = widget.visit, missing = _missing;
    return Scaffold(
      appBar: AppBar(title: const Text('The patient leaves')),
      body: KeepTyping(
        fields: [_note, _reason, _cause],
        child: ScreenList(wide: true, children: [
          EmergencyHeader(v, now: widget.now()),
          Panel(children: [
            const PanelTitle('How it ends'),
            const SizedBox(height: 4),
            Choices(options: [for (final o in emergencyOutcomes) if (v.may(o.$2)) (o.$1, o.$3)], value: _outcome, onChanged: (o) => setState(() => _outcome = o)),
            if (!v.may('discharge')) const Text('Going home, a ward or another hospital can be chosen once a doctor has seen the patient.'),
            if (v.may('discharge') && !v.known) const Text('To admit the patient, first say who it is.'),
          ]),
          if (_outcome == 'admitted')
            Sides(main: [
              Panel(children: [
                const PanelTitle('Why they are admitted'),
                TextField(controller: _reason, minLines: 3, maxLines: 6, maxLength: 2000, onChanged: (_) => setState(() {}), decoration: const InputDecoration(labelText: 'Reason for admission')),
                if (_doctors.isNotEmpty) ...[
                  const SizedBox(height: 8),
                  DropdownButtonFormField<String?>(
                    value: _doctor,
                    isExpanded: true,
                    decoration: const InputDecoration(labelText: 'Responsible doctor'),
                    items: [const DropdownMenuItem(child: Text('Not decided yet')), for (final d in _doctors) DropdownMenuItem(value: d.id, child: Text(d.isYou ? '${d.name} (you)' : d.name, overflow: TextOverflow.ellipsis))],
                    onChanged: (d) => setState(() => _doctor = d),
                  ),
                ],
              ]),
            ], side: [
              Panel(children: [
                const PanelTitle('Where'),
                const SizedBox(height: 6),
                BedPicker(key: ValueKey(_again), repository: WardRepository(widget.repository.api), facilityId: v.facilityId, onChanged: (b) => setState(() => _at = b)),
              ]),
            ]),
          if (_outcome == 'deceased')
            Panel(children: [
              const PanelTitle('The death'),
              const SizedBox(height: 4),
              Align(alignment: Alignment.centerLeft, child: OutlinedButton.icon(onPressed: _pick, icon: const Icon(Icons.schedule), label: Text(_died == null ? 'Choose the time of death' : 'Time of death: ${stamp(_died!)}'))),
              const SizedBox(height: 14),
              TextField(controller: _cause, minLines: 1, maxLines: 3, maxLength: 2000, decoration: const InputDecoration(labelText: 'Cause of death, as known (optional)')),
            ]),
          if (_outcome != null)
            Panel(children: [
              TextField(
                controller: _note,
                minLines: 2,
                maxLines: 4,
                maxLength: 500,
                decoration: InputDecoration(
                  labelText: 'Note (optional)',
                  hintText: switch (_outcome) { 'discharged' => 'What the patient was told, when to come back', 'transferred' => 'Which hospital, how, and who was told', 'lwbs' => 'When it was noticed, whether somebody called them', _ => null },
                ),
              ),
            ]),
          problemBanner(),
          Align(
            alignment: Alignment.centerLeft,
            child: FilledButton.icon(icon: busy ? buttonSpinner : const Icon(Icons.logout), label: Text(missing ?? (_outcome == 'deceased' ? 'Record the death' : 'End the visit')), onPressed: busy || missing != null ? null : _save),
          ),
        ]),
      ),
    );
  }
}

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/api_client.dart';
import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../billing/money.dart';
import '../patients/allergy_box.dart';
import '../patients/patient_repository.dart';
import '../vitals/vitals_screen.dart' show stamp;
import 'stay_screen.dart';
import 'ward_repository.dart';

typedef ChosenBed = ({Ward ward, Bed bed});

/// The free beds, one ward at a time. Only what can be used now is offered; the server checks again when the bed is taken.
class BedPicker extends StatefulWidget {
  const BedPicker({super.key, required this.repository, required this.onChanged, this.facilityId, this.wardId, this.bedId});

  final WardRepository repository;
  final ValueChanged<ChosenBed?> onChanged;

  /// Only beds of this facility: a patient does not move to another hospital by changing beds.
  final String? facilityId;
  final String? wardId, bedId;

  @override
  State<BedPicker> createState() => _BedPickerState();
}

class _BedPickerState extends State<BedPicker> {
  List<Ward>? _wards;
  Map<String, String> _places = const {};
  String? _ward, _bed, _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() => _error = null);
    try {
      final wards = await widget.repository.freeBeds(facilityId: widget.facilityId);
      final places = {for (final w in wards) w.facilityId}.length > 1 ? await facilityNames(widget.repository.api) : const <String, String>{};
      if (!mounted) return;
      setState(() {
        _wards = wards;
        _places = places;
        _ward = (wards.where((w) => w.id == widget.wardId).firstOrNull ?? wards.firstOrNull)?.id;
        _bed = _open?.beds.where((b) => b.id == widget.bedId).firstOrNull?.id;
      });
      _tell();
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  Ward? get _open => _wards?.where((w) => w.id == _ward).firstOrNull;

  void _tell() {
    final ward = _open, bed = ward?.beds.where((b) => b.id == _bed).firstOrNull;
    widget.onChanged(ward == null || bed == null ? null : (ward: ward, bed: bed));
  }

  @override
  Widget build(BuildContext context) {
    final wards = _wards, open = _open;
    if (_error != null) return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [ErrorBanner(_error!), TextButton(onPressed: _load, child: const Text('Try again'))]);
    if (wards == null) return const LoadingLines(bare: true);
    if (wards.isEmpty) {
      return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        const Notice('No bed is free. A bed that is being cleaned can be used as soon as it is marked as ready.', icon: Icons.info_outline, tone: SaloraColors.amber),
        OutlinedButton.icon(onPressed: _load, icon: const Icon(Icons.refresh), label: const Text('Look again')),
      ]);
    }
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      DropdownButtonFormField<String>(
        value: _ward,
        isExpanded: true,
        // The price has a line of its own: at the end of a long name it would be cut off on a phone.
        decoration: InputDecoration(labelText: 'Ward', helperText: (open?.rateMinor ?? 0) > 0 ? '${formatNaira(open!.rateMinor)} a day' : 'No price per day is set'),
        items: [
          for (final w in wards)
            DropdownMenuItem(value: w.id, child: Text([if (_places[w.facilityId] != null) '${_places[w.facilityId]}: ', w.name, ' (${w.free} free)'].join(), overflow: TextOverflow.ellipsis)),
        ],
        onChanged: (v) {
          setState(() {
            _ward = v;
            _bed = null;
          });
          _tell();
        },
      ),
      const SizedBox(height: 14),
      Text('Free beds', style: Theme.of(context).textTheme.labelLarge),
      const SizedBox(height: 4),
      Choices(
        options: [for (final b in open?.beds ?? const <Bed>[]) (b.id, b.label)],
        value: _bed,
        onChanged: (v) {
          setState(() => _bed = v);
          _tell();
        },
      ),
    ]);
  }
}

/// Whose bed, reason or discharge this is. The same on every form, so a mix-up is seen before it happens.
Widget _whose(BuildContext context, Stay s, DateTime now) => Sides(main: [
      PatientHeader(name: s.patientName ?? 'Patient', lines: [s.who(now), s.number], pills: [Pill(s.place, SaloraColors.brandStrong, icon: Icons.bed_outlined)]),
    ], side: [if (s.patientId.isNotEmpty) AllergyBox(s.patientId)]);

// -------------------------------------------------------------------- admitting

typedef Admitted = ({String stayId, String? said});

/// Admits [patient], then shows the stay. Comes back when the person is done with both, so the screen it started from can look again.
Future<void> admit(BuildContext context, PatientSummary patient, {String? wardId, String? bedId, String? encounterId, WardRepository? repository, DateTime Function() now = DateTime.now}) async {
  final pages = Navigator.of(context);
  final made = await pages.push(MaterialPageRoute<Admitted>(builder: (_) => AdmitScreen(patient: patient, wardId: wardId, bedId: bedId, encounterId: encounterId, repository: repository)));
  if (made != null && pages.mounted) await pages.push(MaterialPageRoute<void>(builder: (_) => StayScreen(stayId: made.stayId, said: made.said, repository: repository, now: now)));
}

/// Closes with the stay that was made, or with the one that was already going on.
class AdmitScreen extends StatefulWidget {
  const AdmitScreen({super.key, required this.patient, this.wardId, this.bedId, this.encounterId, this.repository});

  final PatientSummary patient;
  final String? wardId, bedId;

  /// The visit that ended with "admitted", when that is where it started.
  final String? encounterId;
  final WardRepository? repository;

  @override
  State<AdmitScreen> createState() => _AdmitScreenState();
}

class _AdmitScreenState extends State<AdmitScreen> with Busy {
  final _reason = TextEditingController();
  late String _source = widget.encounterId != null ? 'appointment' : 'direct';
  ChosenBed? _at;
  List<Doctor> _doctors = const [];
  String? _doctor, _doctorsOf, _error;
  int _again = 0;
  bool _loaded = false;

  /// The stay that is already going on, if there is one: a patient has one bed.
  Stay? _already;

  WardRepository get _repo => widget.repository ?? WardRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _check());
  }

  @override
  void dispose() {
    _reason.dispose();
    super.dispose();
  }

  Future<void> _check() async {
    setState(() => _error = null);
    try {
      final now = await _repo.staysOf(widget.patient.id, now: true);
      if (mounted) {
        setState(() {
          _already = now.firstOrNull;
          _loaded = true;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _picked(ChosenBed? at) async {
    setState(() => _at = at);
    if (at == null || at.ward.facilityId == _doctorsOf) return;
    final place = _doctorsOf = at.ward.facilityId;
    try {
      final list = await _repo.doctors(place);
      if (!mounted || place != _doctorsOf) return;
      setState(() {
        _doctors = list;
        // A doctor who admits is usually the one who answers for the patient. Anyone else chooses.
        _doctor = list.where((d) => d.isYou).firstOrNull?.id;
      });
    } catch (_) {
      // Who is responsible may be left open, so the form works without the names.
      if (mounted) setState(() => _doctorsOf = null);
    }
  }

  Future<void> _save() => run(() async {
        final at = _at!;
        try {
          final id = await _repo.admit(patientId: widget.patient.id, bedId: at.bed.id, source: _source, reason: _reason.text.trim(), doctorId: _doctor, encounterId: widget.encounterId);
          if (mounted) Navigator.of(context).pop<Admitted>((stayId: id, said: '${widget.patient.name} is admitted to ${at.ward.name}, bed ${at.bed.label}.'));
        } on ApiException catch (e) {
          // Someone else was quicker: show what is free now.
          if (mounted && const ['bed_unavailable', 'ward_inactive'].contains(e.code)) {
            setState(() {
              _again++;
              _at = null;
            });
          }
          if (e.code == 'already_admitted') await _check();
          rethrow;
        }
      });

  @override
  Widget build(BuildContext context) {
    final p = widget.patient, already = _already;
    final active = p.status.isEmpty || p.status == 'active';
    return Scaffold(
      appBar: AppBar(title: const Text('Admit a patient')),
      body: KeepTyping(
        fields: [_reason],
        child: ScreenList(wide: true, children: [
          Sides(main: [
            PatientHeader(name: p.name, lines: [[p.mrn, if (p.dateOfBirth.isNotEmpty) 'born ${p.dateOfBirth}', p.sex].where((w) => w.isNotEmpty).join(' · ')], pills: [if (!active) Pill(p.status, SaloraColors.red)]),
          ], side: [AllergyBox(p.id)]),
          if (_error != null) ...[ErrorBanner(_error!), Align(alignment: Alignment.centerLeft, child: TextButton(onPressed: _check, child: const Text('Try again')))],
          if (!_loaded && _error == null) const LoadingLines(),
          if (_loaded && !active) const Notice('This record is not active, so nobody can be admitted with it.', icon: Icons.block, tone: SaloraColors.red),
          if (_loaded && already != null) ...[
            Notice('${p.name} is already admitted: ${already.place}.', icon: Icons.bed_outlined, tone: SaloraColors.info),
            Align(alignment: Alignment.centerLeft, child: FilledButton(onPressed: () => Navigator.of(context).pop<Admitted>((stayId: already.id, said: null)), child: const Text('Open this stay'))),
          ],
          if (_loaded && already == null && active) ...[
            Sides(main: [
              Panel(children: [
                const PanelTitle('Why they are admitted'),
                TextField(controller: _reason, minLines: 3, maxLines: 6, maxLength: 2000, onChanged: (_) => setState(() {}), decoration: const InputDecoration(labelText: 'Reason for admission', hintText: 'What is wrong, and what the stay is for')),
                const SizedBox(height: 8),
                Text('How they came', style: Theme.of(context).textTheme.labelLarge),
                const SizedBox(height: 4),
                Choices(options: admissionSources, value: _source, onChanged: (v) => setState(() => _source = v)),
                if (_doctors.isNotEmpty) ...[
                  const SizedBox(height: 8),
                  DropdownButtonFormField<String?>(
                    key: ValueKey(_doctorsOf),
                    value: _doctor,
                    isExpanded: true,
                    decoration: const InputDecoration(labelText: 'Responsible doctor'),
                    items: [const DropdownMenuItem(child: Text('Not decided yet')), for (final d in _doctors) DropdownMenuItem(value: d.id, child: Text(d.isYou ? '${d.name} (you)' : d.name, overflow: TextOverflow.ellipsis))],
                    onChanged: (v) => setState(() => _doctor = v),
                  ),
                ],
              ]),
            ], side: [
              Panel(children: [
                const PanelTitle('Where'),
                const SizedBox(height: 6),
                BedPicker(key: ValueKey(_again), repository: _repo, wardId: _at?.ward.id ?? widget.wardId, bedId: _again == 0 ? widget.bedId : null, onChanged: _picked),
              ]),
              problemBanner(),
              FilledButton.icon(
                icon: busy ? buttonSpinner : const Icon(Icons.bed_outlined),
                label: Text(_at == null ? 'Choose a bed' : _reason.text.trim().length < 5 ? 'Write the reason first' : 'Admit to ${_at!.ward.name}, bed ${_at!.bed.label}'),
                onPressed: busy || _at == null || _reason.text.trim().length < 5 ? null : _save,
              ),
              const SizedBox(height: 12),
            ]),
          ],
        ]),
      ),
    );
  }
}

// -------------------------------------------------------------------- moving

/// Closes with what to say once the patient has moved.
class MoveScreen extends StatefulWidget {
  const MoveScreen({super.key, required this.stay, required this.repository, this.now = DateTime.now});

  final Stay stay;
  final WardRepository repository;
  final DateTime Function() now;

  @override
  State<MoveScreen> createState() => _MoveScreenState();
}

class _MoveScreenState extends State<MoveScreen> with Busy {
  ChosenBed? _to;
  int _again = 0;

  Future<void> _save() async {
    final to = _to!;
    await run(() async {
      await widget.repository.move(widget.stay.id, to.bed.id);
      if (mounted) Navigator.of(context).pop('Moved to ${to.ward.name}, bed ${to.bed.label}. Bed ${widget.stay.bedLabel} is waiting to be cleaned.');
    });
    // Refused: the bed may have been taken meanwhile, so show what is free now.
    if (mounted && problem != null) {
      setState(() {
        _again++;
        _to = null;
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final to = _to, s = widget.stay;
    return Scaffold(
      appBar: AppBar(title: const Text('Move to another bed')),
      body: ScreenList(wide: true, children: [
        _whose(context, s, widget.now()),
        problemBanner(),
        Panel(children: [
          const PanelTitle('Where to'),
          const SizedBox(height: 6),
          ConstrainedBox(constraints: const BoxConstraints(maxWidth: 520), child: BedPicker(key: ValueKey(_again), repository: widget.repository, facilityId: s.facilityId, wardId: s.wardId, onChanged: (v) => setState(() => _to = v))),
          if (to != null && to.ward.id != s.wardId) Notice.info(to.ward.rateMinor > 0 ? 'From tomorrow a day costs ${formatNaira(to.ward.rateMinor)}, the price of ${to.ward.name}. Days up to today keep the price of ${s.wardName}.' : '${to.ward.name} has no price per day, so days there are not charged. Days up to today keep the price of ${s.wardName}.'),
        ]),
        Align(
          alignment: Alignment.centerLeft,
          child: FilledButton.icon(icon: busy ? buttonSpinner : const Icon(Icons.swap_horiz), label: Text(to == null ? 'Choose a bed' : 'Move to ${to.ward.name}, bed ${to.bed.label}'), onPressed: busy || to == null ? null : _save),
        ),
      ]),
    );
  }
}

// -------------------------------------------------------------------- leaving

/// Closes with what to say once the patient has left.
class DischargeScreen extends StatefulWidget {
  const DischargeScreen({super.key, required this.stay, required this.repository, this.now = DateTime.now});

  final Stay stay;
  final WardRepository repository;
  final DateTime Function() now;

  @override
  State<DischargeScreen> createState() => _DischargeScreenState();
}

class _DischargeScreenState extends State<DischargeScreen> with Busy {
  final _summary = TextEditingController(), _cause = TextEditingController();
  String? _type;
  DateTime? _died;

  @override
  void dispose() {
    _summary.dispose();
    _cause.dispose();
    super.dispose();
  }

  Future<void> _pick() async {
    final now = widget.now(), first = widget.stay.admittedAt ?? DateTime(2000);
    final d = await showDatePicker(context: context, initialDate: _died ?? now, firstDate: DateTime(first.year, first.month, first.day), lastDate: now);
    if (d == null || !mounted) return;
    final t = await showTimePicker(context: context, initialTime: TimeOfDay.fromDateTime(_died ?? now));
    if (t != null) setState(() => _died = DateTime(d.year, d.month, d.day, t.hour, t.minute));
  }

  Future<void> _save() async {
    final s = widget.stay, name = s.patientName ?? 'this patient', died = _type == 'deceased';
    final sure = await ask(
      context,
      title: died ? 'Record the death of $name?' : 'Discharge $name?',
      text: died
          ? 'The record is marked as deceased, and open visits, appointments and prescriptions are closed. Bed ${s.bedLabel} goes to cleaning.'
          : '${dischargeText(_type!)}. The stay ends now and bed ${s.bedLabel} goes to cleaning.${_type == 'discharged' && _mayWrite && _summary.text.trim().isEmpty ? ' No summary has been written, and it cannot be added to the stay later.' : ''}',
      yes: died ? 'Record the death' : 'Discharge',
    );
    if (!sure || !mounted) return;
    await run(() async {
      await widget.repository.discharge(s.id, _type!, summary: _summary.text, diedAt: died ? _died : null, cause: _cause.text);
      if (mounted) Navigator.of(context).pop(died ? 'The death is recorded and the stay has ended.' : '$name is discharged. Bed ${s.bedLabel} is waiting to be cleaned.');
    });
  }

  bool get _mayWrite => context.read<Session>().can('encounters.manage');

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    final died = _type == 'deceased';
    return Scaffold(
      appBar: AppBar(title: const Text('Discharge')),
      body: KeepTyping(
        fields: [_summary, _cause],
        child: ScreenList(wide: true, children: [
          _whose(context, widget.stay, widget.now()),
          Panel(children: [
            const PanelTitle('How the stay ends'),
            // Only a doctor records a death; the server refuses it from anyone else.
            Choices(options: [for (final t in dischargeTypes) if (t.$1 != 'deceased' || session.can('clinical-notes.sign')) t], value: _type, onChanged: (v) => setState(() => _type = v)),
            if (died) ...[
              const SizedBox(height: 8),
              OutlinedButton.icon(onPressed: _pick, icon: const Icon(Icons.schedule), label: Text(_died == null ? 'Choose the time of death' : 'Time of death: ${stamp(_died!)}')),
              const SizedBox(height: 14),
              TextField(controller: _cause, minLines: 1, maxLines: 3, maxLength: 2000, decoration: const InputDecoration(labelText: 'Cause of death, as known (optional)')),
            ],
            // What was done is clinical: written and read by the people who treat, not by those who only run the beds.
            if (_mayWrite) ...[
              const SizedBox(height: 8),
              TextField(controller: _summary, minLines: 4, maxLines: 12, maxLength: 5000, decoration: InputDecoration(labelText: 'Summary', hintText: died ? 'What happened' : 'What was found, what was done, medicines to take home, when to come back')),
            ],
          ]),
          problemBanner(),
          Align(
            alignment: Alignment.centerLeft,
            child: FilledButton.icon(
              icon: busy ? buttonSpinner : const Icon(Icons.logout),
              label: Text(_type == null ? 'Choose how the stay ends' : died ? (_died == null ? 'Choose the time of death' : 'Record the death') : 'Discharge'),
              onPressed: busy || _type == null || (died && _died == null) ? null : _save,
            ),
          ),
        ]),
      ),
    );
  }
}

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../billing/money.dart';
import '../nursing/medicines.dart';
import '../nursing/nursing_repository.dart' show seesMedicines, seesRounds;
import '../nursing/rounds.dart';
import '../patients/allergy_box.dart';
import '../patients/patient_detail_screen.dart';
import '../patients/patient_repository.dart';
import '../imaging/ask_imaging_screen.dart';
import '../imaging/imaging_repository.dart';
import '../imaging/imaging_screens.dart' show imagingRows;
import '../nursing/ward_part.dart' show WardPart;
import '../prescribing/prescribe_screen.dart';
import '../prescribing/prescribing_repository.dart';
import '../vitals/vitals_screen.dart';
import 'stay_forms.dart';
import 'ward_repository.dart';

Pill stayPill(Stay s) => s.open
    ? Pill(s.place, SaloraColors.brandStrong, icon: Icons.bed_outlined)
    : Pill(dischargeText(s.dischargeType), const ['lama', 'absconded', 'deceased'].contains(s.dischargeType) ? SaloraColors.amber : SaloraColors.green, icon: Icons.logout);

/// "2027-03-01 09:00 to 2027-03-04 11:30", or "since …" while it goes on.
String stayTime(DateTime? from, DateTime? to) => from == null ? '' : to == null ? 'Since ${stamp(from)}' : '${stamp(from)} to ${stamp(to)}';

/// One stay in hospital: whose it is, where they are, why, and what can be done next. After discharge it stays readable as it was.
class StayScreen extends StatefulWidget {
  const StayScreen({super.key, required this.stayId, this.said, this.repository, this.now = DateTime.now});

  final String stayId;

  /// What was just done on the way here.
  final String? said;
  final WardRepository? repository;
  final DateTime Function() now;

  @override
  State<StayScreen> createState() => _StayScreenState();
}

class _StayScreenState extends State<StayScreen> {
  Stay? _s;
  BedCharges? _charges;
  String? _error, _chargesError;
  int _looks = 0;
  late String? _said = widget.said;

  WardRepository get _repo => widget.repository ?? WardRepository(context.read<Session>().api);
  static bool _seesCharges(Session s) => const ['admissions.manage', 'billing.view', 'billing.manage'].any(s.can);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    setState(() {
      _error = _chargesError = null;
      _looks++;
    });
    await Future.wait([
      _repo.stay(widget.stayId).then((s) {
        if (mounted) setState(() => _s = s);
      }, onError: (Object e) {
        if (mounted) setState(() => _error = friendlyError(e));
      }),
      if (_seesCharges(context.read<Session>()))
        _repo.charges(widget.stayId).then((c) {
          if (mounted) setState(() => _charges = c);
        }, onError: (Object e) {
          if (mounted) setState(() => _chargesError = friendlyError(e));
        }),
    ]);
  }

  Future<void> _go(Widget screen) async {
    final said = await Navigator.of(context).push(MaterialPageRoute<Object?>(builder: (_) => screen));
    if (!mounted) return;
    setState(() => _said = said is String ? said : null);
    await _load();
  }

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    final s = _s, now = widget.now(), desk = Desk.of(context);
    return Scaffold(
      appBar: AppBar(title: const Text('Hospital stay'), actions: [IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: _load), const SizedBox(width: 12)]),
      body: ScreenList(wide: true, onRefresh: _load, children: [
        if (_said != null) Notice(_said!),
        if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
        if (s == null && _error == null) const Placeholders(),
        if (s != null) ...[
          Sides(main: [
            PatientHeader(name: s.patientName ?? 'Patient', lines: [s.who(now), s.number], pills: [stayPill(s), if (s.day(now) != null) Pill(s.open ? 'Day ${s.day(now)}' : '${s.day(now)} ${s.day(now) == 1 ? 'day' : 'days'}', SaloraColors.info, icon: Icons.schedule)]),
          ], side: [if (s.patientId.isNotEmpty) AllergyBox(s.patientId)]),
          Sides(sideFirst: true, main: [
            Panel(children: [
              const PanelTitle('Reason for admission'),
              Text(s.reason.isNotEmpty ? s.reason : session.can('encounters.manage') ? 'No reason was written.' : 'Only the people who treat the patient can read this.'),
              const SizedBox(height: 8),
              if (s.doctor.isNotEmpty) IconLine(Icons.medical_services_outlined, 'Responsible: ${s.doctor}'),
              IconLine(Icons.login, [sourceText(s.source), if (s.admittedAt != null) stamp(s.admittedAt!), if (s.admittedBy.isNotEmpty) 'admitted by ${s.admittedBy}'].join(' · ')),
            ]),
            if (!s.open)
              Panel(children: [
                const PanelTitle('How the stay ended'),
                Text(s.summary.isNotEmpty ? s.summary : session.can('encounters.manage') ? 'No summary was written.' : 'Only the people who treated the patient can read the summary.'),
                const SizedBox(height: 8),
                IconLine(Icons.logout, [dischargeText(s.dischargeType), if (s.dischargedAt != null) stamp(s.dischargedAt!), if (s.dischargedBy.isNotEmpty) 'recorded by ${s.dischargedBy}'].join(' · ')),
              ]),
            if (seesRounds(session)) StayRounds(key: ValueKey(_looks), stayId: s.id, now: widget.now),
            if (readsImaging(session) && s.patientId.isNotEmpty)
              WardPart<ImagingPage>(
                turn: _looks,
                load: () => ImagingRepository(session.api).requests(patientId: s.patientId),
                builder: (context, page, reload) => [
                  if (page.rows.isNotEmpty) ...[
                    const Heading('X-ray and scans'),
                    imagingRows(context, page.rows.take(5).toList(), patient: false, now: now, onBack: (_) => reload()),
                  ],
                ],
              ),
            if (s.beds.isNotEmpty)
              Panel(children: [
                const PanelTitle('Beds'),
                for (final b in s.beds.reversed) IconLine(Icons.bed_outlined, '${b.ward}, bed ${b.bed}\n${stayTime(b.from, b.to)}', tone: b.to == null ? SaloraColors.brand : SaloraColors.muted),
              ]),
            // On a phone everything is one column, and why someone is here comes before what it costs.
            if (!desk && _seesCharges(session)) _money(),
          ], side: [
            ...nextSteps(context, [
              if (s.open && session.can('admissions.manage'))
                Padding(padding: const EdgeInsets.only(bottom: 8), child: FilledButton.icon(icon: const Icon(Icons.swap_horiz), label: const Text('Move to another bed'), onPressed: () => _go(MoveScreen(stay: s, repository: _repo, now: widget.now)))),
              if (s.open && session.can('admissions.manage'))
                Padding(padding: const EdgeInsets.only(bottom: 8), child: OutlinedButton.icon(icon: const Icon(Icons.logout), label: const Text('Discharge'), onPressed: () => _go(DischargeScreen(stay: s, repository: _repo, now: widget.now)))),
              if (s.open && s.patientName != null && prescribes(session))
                Padding(padding: const EdgeInsets.only(bottom: 8), child: OutlinedButton.icon(icon: const Icon(Icons.edit_note), label: const Text('Prescribe a medicine'), onPressed: () => _go(PrescribeScreen(patient: _patient(s), place: ForStay(s.id), now: widget.now)))),
              if (s.open && s.patientName != null && asksForImaging(session))
                Padding(padding: const EdgeInsets.only(bottom: 8), child: OutlinedButton.icon(icon: const Icon(Icons.sensor_occupied_outlined), label: const Text('Ask for an X-ray or scan'), onPressed: () => _go(AskImagingScreen(patient: _patient(s), place: ImagingForStay(s.id), now: widget.now)))),
              if (seesMedicines(session))
                Padding(padding: const EdgeInsets.only(bottom: 8), child: OutlinedButton.icon(icon: const Icon(Icons.medication_outlined), label: Text(s.open ? 'Medicines' : 'Medicines given'), onPressed: () => _go(MedicineChartScreen(stayId: s.id, now: widget.now)))),
              if (s.open && s.patientName != null && session.can('vitals.record'))
                Padding(padding: const EdgeInsets.only(bottom: 8), child: OutlinedButton.icon(icon: const Icon(Icons.monitor_heart_outlined), label: const Text('Record vital signs'), onPressed: () => _go(VitalsScreen(patient: _patient(s), facilityId: s.facilityId)))),
              if (s.patientName != null && session.can('patients.view'))
                Padding(padding: const EdgeInsets.only(bottom: 8), child: OutlinedButton.icon(icon: const Icon(Icons.folder_shared_outlined), label: const Text('Open the patient\'s record'), onPressed: () => _go(PatientDetailScreen(patient: _patient(s), facilityId: s.facilityId)))),
            ]),
            if (desk && _seesCharges(session)) _money(),
          ]),
        ],
      ]),
    );
  }

  static PatientSummary _patient(Stay s) => PatientSummary(id: s.patientId, mrn: s.mrn, name: s.patientName!, dateOfBirth: s.born, sex: s.sex, status: '', registeredFacilityId: s.facilityId);

  Widget _money() {
    final c = _charges;
    String days(int n) => '$n ${n == 1 ? 'day' : 'days'}';
    return Panel(children: [
      const PanelTitle('Bed charges'),
      if (_chargesError != null) ErrorBanner(_chargesError!) else if (c == null) const LoadingLines(bare: true) else if (c.days == 0) const Text('Nothing is charged yet. Each day is added by itself.') else ...[
        Amount('Charged so far (${days(c.days)})', formatNaira(c.total)),
        if (c.unbilledDays > 0) Amount('Not on a bill yet (${days(c.unbilledDays)})', formatNaira(c.unbilled)),
        if (c.unpriced > 0) Padding(padding: const EdgeInsets.only(top: 8), child: Text('${days(c.unpriced)} without a charge, because the ward had no price.')),
      ],
    ]);
  }
}

/// Every time this patient was in hospital here, newest first.
class PatientStaysScreen extends StatelessWidget {
  const PatientStaysScreen({super.key, required this.patient, this.repository});

  final PatientSummary patient;
  final WardRepository? repository;

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: const Text('Hospital stays')),
        body: LoadView<List<Stay>>(
          load: () => (repository ?? WardRepository(context.read<Session>().api)).staysOf(patient.id),
          builder: (context, stays, reload) => [
            PatientHeader(name: patient.name, lines: [[patient.mrn, if (patient.dateOfBirth.isNotEmpty) 'born ${patient.dateOfBirth}'].join(' · ')]),
            if (stays.isEmpty) const Empty(icon: Icons.bed_outlined, title: 'Never admitted here.'),
            stayRows(context, stays, repository: repository, onBack: reload),
          ],
        ),
      );
}

Widget stayRows(BuildContext context, List<Stay> stays, {WardRepository? repository, required Future<void> Function() onBack}) => Rows(titleHead: 'Stay', stateHead: 'State', children: [
      for (final s in stays)
        RowCard(
          title: stayTime(s.admittedAt, s.dischargedAt),
          text: [if (!s.open) s.wardName, s.number, if (s.doctor.isNotEmpty) 'Responsible: ${s.doctor}'].join(' · '),
          pills: [stayPill(s)],
          onTap: () async {
            await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => StayScreen(stayId: s.id, repository: repository)));
            await onBack();
          },
        ),
    ]);

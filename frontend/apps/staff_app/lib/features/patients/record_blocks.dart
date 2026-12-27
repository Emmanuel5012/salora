import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../appointments/appointment_list_screen.dart' show TimeTag, appointmentPill, clock;
import '../appointments/appointment_repository.dart';
import '../encounters/encounter_list_screen.dart';
import '../encounters/encounter_repository.dart';
import '../encounters/encounter_screen.dart';
import '../imaging/imaging_repository.dart';
import '../imaging/imaging_screens.dart';
import '../lab/lab_repository.dart';
import '../lab/lab_request_screen.dart' show labRequestPage;
import '../lab/lab_screens.dart';
import '../prescribing/order_screen.dart';
import '../prescribing/prescribing_repository.dart';
import '../records/records_screens.dart';
import '../vitals/vitals_repository.dart';
import '../vitals/vitals_screen.dart' show stamp;
import '../wards/stay_screen.dart';
import '../wards/ward_repository.dart';
import 'patient_repository.dart';

/// A part of a patient's record that loads by itself: its heading, its newest entries, and a way to all of them.
class _Block<T> extends StatefulWidget {
  const _Block({super.key, required this.title, required this.load, required this.show, this.onAll});

  final String title;
  final Future<T> Function(Session session) load;
  final Widget Function(T value, Future<void> Function() reload) show;
  final VoidCallback? onAll;

  @override
  State<_Block<T>> createState() => _BlockState<T>();
}

class _BlockState<T> extends State<_Block<T>> {
  T? _value;
  Object? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final v = await widget.load(context.read<Session>());
      if (mounted) {
        setState(() {
          _value = v;
          _error = null;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = e);
    }
  }

  @override
  Widget build(BuildContext context) => Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        SectionTitle(widget.title, onAll: widget.onAll),
        if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(friendlyError(_error!))),
        if (_value == null && _error == null) const LoadingLines(),
        if (_value != null) widget.show(_value as T, _load),
      ]);
}

/// On a computer there is room to show the newest entries of the record itself. A phone has a list of links instead.
/// [stayId] is the stay that is going on, so that the list of stays is asked for again when it begins or ends.
List<Widget> recordBlocks(BuildContext context, PatientSummary p, {String? facilityId, String? stayId}) {
  final session = context.read<Session>();
  Future<void> go(Widget screen) => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => screen));
  return [
    if (session.can('clinical-notes.view'))
      _Block<List<EncounterSummary>>(
        title: 'Visits',
        load: (s) => EncounterRepository(s.api).forPatient(p.id),
        onAll: () => go(EncounterListScreen(patient: p, facilityId: facilityId)),
        show: (list, reload) => list.isEmpty
            ? const Panel(children: [Text('No visits yet.')])
            : Rows(titleHead: 'Visit', stateHead: 'State', children: [
                for (final e in list.take(5))
                  RowCard(
                    title: encounterTypeLabel(e.type),
                    text: e.startedAt == null ? '' : stamp(e.startedAt!),
                    pills: [visitPill(e)],
                    onTap: () => go(EncounterScreen(patient: p, encounterId: e.id)).then((_) => reload()),
                  ),
              ]),
      ),
    if (session.can('clinical-notes.view'))
      _Block<List<VitalReading>>(
        title: 'Vital signs',
        load: (s) => VitalsRepository(s.api).history(p.id),
        show: (list, _) => list.isEmpty ? const Panel(children: [Text('None recorded yet.')]) : VitalsTable(list.take(6).toList()),
      ),
    if (seesWards(session))
      _Block<List<Stay>>(
        key: ValueKey('stays$stayId'),
        title: 'Hospital stays',
        load: (s) => WardRepository(s.api).staysOf(p.id),
        show: (list, reload) => list.isEmpty ? const Panel(children: [Text('Never admitted here.')]) : stayRows(context, list.take(5).toList(), onBack: reload),
      ),
    if (session.can('lab-results.view'))
      _Block<List<LabRequestSummary>>(
        title: 'Laboratory',
        load: (s) => LabRepository(s.api).forPatient(p.id),
        onAll: () => go(LabRequestListScreen(patient: p)),
        show: (list, _) => list.isEmpty
            ? const Panel(children: [Text('No laboratory requests for this patient.')])
            : Rows(titleHead: 'Request', stateHead: 'State', children: [
                for (final r in list.take(5))
                  RowCard(
                    title: r.number ?? 'Request',
                    text: r.createdAt == null ? '' : stamp(r.createdAt!),
                    pills: [labStatusPill(r.status), if (r.priority != 'routine') labPriorityPill(r.priority)],
                    onTap: r.status == 'cancelled' ? null : () => go(labRequestPage(session, r)),
                  ),
              ]),
      ),
    if (readsImaging(session))
      _Block<ImagingPage>(
        title: 'X-ray and scans',
        load: (s) => ImagingRepository(s.api).requests(patientId: p.id),
        onAll: () => go(PatientImagingScreen(patient: p)),
        show: (page, reload) => page.rows.isEmpty
            ? const Panel(children: [Text('No X-rays or scans for this patient.')])
            : imagingRows(context, page.rows.take(5).toList(), patient: false, now: DateTime.now(), onBack: (_) => reload()),
      ),
    if (session.can('appointments.view'))
      _Block<List<AppointmentInfo>>(
        title: 'Appointments',
        load: (s) => AppointmentRepository(s.api).forPatient(p.id),
        show: (list, _) => list.isEmpty
            ? const Panel(children: [Text('No appointments for this patient.')])
            : Rows(leadingHead: 'Time', titleHead: 'Day', stateHead: 'State', children: [
                for (final a in list.take(5)) RowCard(leading: TimeTag(clock(a.startsAt)), title: recordDate(a.startsAt.toIso8601String()), text: a.reason ?? '', pills: [appointmentPill(a.status)]),
              ]),
      ),
    if (session.can('prescriptions.view'))
      _Block<List<Order>>(
        title: 'Prescriptions',
        load: (s) => PrescribingRepository(s.api).of(p.id),
        onAll: () => go(PatientPrescriptionsScreen(patient: p)),
        show: (list, reload) => list.isEmpty ? const Panel(children: [Text('No prescriptions for this patient.')]) : orderRows(context, list.take(5).toList(), patient: p, onBack: (said) {
          if (said != null && context.mounted) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(said)));
          return reload();
        }),
      ),
  ];
}

/// Readings under each other, newest first, one column for each thing that was measured, so a change can be read down the column.
/// Nothing here says a reading is normal or not: the hospital has not given the app any limits for that.
class VitalsTable extends StatelessWidget {
  const VitalsTable(this.readings, {super.key});

  final List<VitalReading> readings;

  @override
  Widget build(BuildContext context) {
    final columns = <(String, String, String? Function(VitalReading))>[
      ('BP', 'mmHg', (r) => r.values['systolic_mmhg'] == null ? null : '${r.values['systolic_mmhg']}/${r.values['diastolic_mmhg']}'),
      for (final (key, name, unit) in const [
        ('pulse_bpm', 'Pulse', 'beats/min'), ('temperature_c', 'Temp.', '°C'), ('respiratory_rate', 'Resp.', 'breaths/min'), ('spo2_percent', 'SpO₂', '%'),
        ('glucose_mmol_l', 'Glucose', 'mmol/L'), ('pain_score', 'Pain', '0-10'), ('weight_kg', 'Weight', 'kg'), ('height_cm', 'Height', 'cm'),
      ])
        (name, unit, (r) => r.values[key] == null ? null : '${r.values[key]}'),
      ('BMI', 'kg/m²', (r) => r.bmi?.toString()),
    ].where((c) => readings.any((r) => c.$3(r) != null)).toList();
    final style = Theme.of(context).textTheme;
    final head = style.labelMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700);
    final unit = style.labelSmall?.copyWith(color: SaloraColors.muted, fontWeight: FontWeight.w400);
    final value = style.bodyLarge?.copyWith(fontSize: 15, color: SaloraColors.ink, fontWeight: FontWeight.w600, fontFeatures: const [FontFeature.tabularFigures()]);
    return Card(
      margin: const EdgeInsets.only(bottom: 16),
      clipBehavior: Clip.antiAlias,
      child: LayoutBuilder(
        builder: (context, box) => SingleChildScrollView(
          scrollDirection: Axis.horizontal,
          child: ConstrainedBox(
            constraints: BoxConstraints(minWidth: box.maxWidth),
            child: DataTable(
              headingRowColor: const WidgetStatePropertyAll(SaloraColors.page),
              headingRowHeight: 52,
              dataRowMinHeight: 44,
              dataRowMaxHeight: 52,
              columnSpacing: 28,
              horizontalMargin: 16,
              columns: [
                DataColumn(label: Text('Recorded', style: head)),
                for (final c in columns) DataColumn(label: Column(mainAxisAlignment: MainAxisAlignment.center, crossAxisAlignment: CrossAxisAlignment.start, children: [Text(c.$1, style: head), Text(c.$2, style: unit)])),
              ],
              rows: [
                for (final r in readings)
                  DataRow(cells: [
                    DataCell(Text(r.recordedAt == null ? '' : stamp(r.recordedAt!), style: style.bodyMedium?.copyWith(color: SaloraColors.muted))),
                    for (final c in columns) DataCell(c.$3(r) == null ? Text('–', semanticsLabel: 'Not measured', style: style.bodyMedium?.copyWith(color: SaloraColors.muted)) : Text(c.$3(r)!, style: value)),
                  ]),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

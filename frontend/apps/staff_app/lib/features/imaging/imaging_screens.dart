import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/work_list.dart';
import '../lab/lab_screens.dart' show labPriorityPill;
import '../lab/lab_worklist_screen.dart' show waited;
import '../nursing/nursing_repository.dart' show dayAndTime;
import '../nursing/ward_part.dart' show openPage;
import '../patients/patient_repository.dart';
import 'imaging_offers_screen.dart';
import 'imaging_repository.dart';
import 'imaging_request_screen.dart';

/// Where a request stands, in words that are right for whoever asked and for the department.
Pill imagingPill(ImagingRow r) => switch (r.needs) {
      'examine' => const Pill('Waiting to be examined', SaloraColors.info, icon: Icons.hourglass_empty),
      'finish' => const Pill('Examination under way', SaloraColors.info, icon: Icons.play_circle_outline),
      'report' => const Pill('Waiting for the report', SaloraColors.info, icon: Icons.edit_note),
      'sign' => const Pill('Report not signed yet', SaloraColors.amber, icon: Icons.draw_outlined),
      _ => r.status == 'cancelled' ? const Pill('Cancelled', SaloraColors.muted, icon: Icons.block) : const Pill('Report ready', SaloraColors.green, icon: Icons.check),
    };

/// Requests under each other. Without [patient] it is clear from the page whose they are. [place] is the part of the menu a request opened from another part belongs to.
Widget imagingRows(BuildContext context, List<ImagingRow> rows, {bool patient = true, String? place, ImagingRepository? repository, required DateTime now, required Future<void> Function(String? said) onBack}) => Rows(
      titleHead: patient ? 'Patient and examination' : 'Examination',
      stateHead: 'State',
      children: [
        for (final r in rows)
          RowCard(
            edge: r.needs == null ? null : r.priority == 'stat' ? SaloraColors.red : r.priority == 'urgent' ? SaloraColors.amber : null,
            title: patient ? r.patientName ?? r.service : r.service,
            text: [
              if (patient && r.patientName != null) r.service,
              [
                if (patient && r.mrn.isNotEmpty) r.mrn,
                if (r.askedBy.isNotEmpty) 'asked for by ${r.askedBy}',
                if (r.createdAt != null) r.needs == null ? dayAndTime(r.createdAt!, now) : waited(r.createdAt!, now),
              ].join(' · '),
              if (r.needs == 'examine' && r.scheduledAt != null) 'Booked for ${dayAndTime(r.scheduledAt!, now)}',
              if (r.needs == 'sign' && r.reporter.isNotEmpty) r.mine ? 'You are writing the report' : '${r.reporter} is writing the report',
            ].join('\n'),
            pills: [if (r.priority != 'routine') labPriorityPill(r.priority), imagingPill(r)],
            onTap: () async => onBack(await openPage(context, ImagingRequestScreen(requestId: r.id, repository: repository), place: place)),
          ),
      ],
    );

/// The imaging department's work, and for a doctor what they asked for themselves.
class ImagingScreen extends StatefulWidget {
  const ImagingScreen({super.key, this.repository, this.lookEvery = const Duration(minutes: 1), this.now = DateTime.now});

  final ImagingRepository? repository;
  final Duration? lookEvery;
  final DateTime Function() now;

  @override
  State<ImagingScreen> createState() => _ImagingScreenState();
}

class _ImagingScreenState extends State<ImagingScreen> {
  final _list = GlobalKey<WorkListState<ImagingRow>>();
  String? _said;

  ImagingRepository get _repo => widget.repository ?? ImagingRepository(context.read<Session>().api);

  static List<(String, String)> _steps(Session s) => [
        if (worksInImaging(s)) ...[
          ('open', 'All open'),
          if (s.can('radiology.manage')) ...[('examine', 'To examine'), ('finish', 'Under way')],
          ('report', 'To report'),
          ('sign', 'To sign'),
          ('reported', 'Reported'),
        ],
        if (asksForImaging(s)) ...[('mine', worksInImaging(s) ? 'Asked for by me' : 'All I asked for'), if (!worksInImaging(s)) ...[('mine reported', 'Report ready'), ('mine open', 'Still open')]],
      ];

  Future<WorkPage<ImagingRow>> _ask(String step, {String? page}) {
    final mine = step.startsWith('mine'), needs = mine ? step.substring(4).trim() : step;
    return _repo.requests(needs: needs.isEmpty ? null : needs, mine: mine, counts: page == null && worksInImaging(context.read<Session>()), page: page);
  }

  Future<void> _offers() async {
    await openPage(context, ImagingOffersScreen(repository: widget.repository));
    if (mounted) await _list.currentState?.refresh();
  }

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>(), steps = _steps(session);
    return Scaffold(
      appBar: AppBar(title: const Text('Radiology'), actions: [
        Desk.of(context)
            ? TextButton.icon(icon: const Icon(Icons.list_alt), label: const Text('Examinations and prices'), onPressed: _offers)
            : IconButton(tooltip: 'Examinations and prices', icon: const Icon(Icons.list_alt), onPressed: _offers),
        IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: () => _list.currentState?.refresh()),
        const SizedBox(width: 12),
      ]),
      body: WorkList<ImagingRow>(
        key: _list,
        steps: steps,
        ask: _ask,
        lookEvery: widget.lookEvery,
        sign: (r) => '${r.id}${r.status}${r.needs}${r.priority}${r.scheduledAt}',
        above: [if (_said != null) Notice(_said!)],
        empty: (step) => Empty(
          icon: Icons.sensor_occupied_outlined,
          title: switch (step) {
            'examine' => 'Nobody is waiting to be examined.',
            'finish' => 'No examination is under way.',
            'report' => 'No report is waiting to be written.',
            'sign' => 'No report is waiting to be signed.',
            'reported' => 'Nothing has been reported yet.',
            'mine' => 'You have not asked for an examination yet.',
            'mine reported' => 'No report is ready for you yet.',
            'mine open' => 'Nothing you asked for is still open.',
            _ => 'No imaging requests are open.',
          },
          text: step.startsWith('mine') ? 'Ask for one from the patient\'s open visit or hospital stay.' : null,
        ),
        rows: (rows, reload) => imagingRows(context, rows, repository: widget.repository, now: widget.now(), onBack: (said) async {
          if (mounted) setState(() => _said = said);
          await reload();
        }),
      ),
    );
  }
}

/// Everything that was asked for one patient, newest first.
class PatientImagingScreen extends StatelessWidget {
  const PatientImagingScreen({super.key, required this.patient, this.repository, this.now = DateTime.now});

  final PatientSummary patient;
  final ImagingRepository? repository;
  final DateTime Function() now;

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: const Text('X-ray and scans')),
        body: LoadView<ImagingPage>(
          load: () => (repository ?? ImagingRepository(context.read<Session>().api)).requests(patientId: patient.id),
          builder: (context, page, reload) => [
            PatientHeader(name: patient.name, lines: [[patient.mrn, if (patient.dateOfBirth.isNotEmpty) 'born ${patient.dateOfBirth}'].join(' · ')]),
            if (page.rows.isEmpty) const Empty(icon: Icons.sensor_occupied_outlined, title: 'No X-rays or scans for this patient.') else imagingRows(context, page.rows, patient: false, repository: repository, now: now(), onBack: (_) => reload()),
            if (page.next != null) const Notice.info('These are the newest 50.'),
          ],
        ),
      );
}

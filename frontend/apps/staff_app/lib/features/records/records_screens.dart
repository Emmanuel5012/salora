import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/session.dart';
import '../../core/ui.dart';
import '../patients/patient_repository.dart';
import '../prescribing/order_screen.dart';
import '../prescribing/prescribing_repository.dart';
import 'document_screen.dart';
import 'records_repository.dart';

/// The server's own word for the state. Colours only for words that clearly mean finished or refused; anything else stays neutral.
Pill recordPill(String status) => Pill(humanise(status), switch (status) {
      'paid' || 'approved' || 'completed' || 'dispensed' || 'accepted' || 'verified' => SaloraColors.green,
      'rejected' || 'cancelled' || 'declined' || 'denied' || 'void' || 'voided' || 'expired' => SaloraColors.red,
      _ => SaloraColors.info,
    });

/// A list that loads rows from the server and opens one as a document. Shared by referrals, counter sales, claims and pre-authorizations.
class _RowList extends StatefulWidget {
  const _RowList({super.key, required this.icon, required this.tone, required this.load, required this.titleOf, required this.subtitleOf, this.open, this.header, this.empty = 'Nothing to show.'});

  final IconData icon;
  final Color tone;

  /// Shown above the rows: a filter, or whose rows they are.
  final Widget? header;
  final Future<List<Rec>> Function(RecordsRepository repo) load;
  final String Function(Rec) titleOf;
  final String Function(Rec) subtitleOf;
  final Widget Function(Rec)? open;
  final String empty;

  @override
  State<_RowList> createState() => _RowListState();
}

class _RowListState extends State<_RowList> {
  List<Rec>? _rows;
  String? _error;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _fetch());
  }

  Future<void> _fetch() async {
    setState(() {
      _error = null;
      _rows = null;
    });
    try {
      final r = await widget.load(RecordsRepository(context.read<Session>().api));
      if (mounted) setState(() => _rows = r);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  @override
  Widget build(BuildContext context) => ScreenList(wide: true, onRefresh: _fetch, children: [
        if (widget.header != null) widget.header!,
        if (_error != null) ErrorBanner(_error!),
        if (_rows == null && _error == null) const Placeholders(),
        if (_rows != null && _rows!.isEmpty) Empty(icon: widget.icon, title: widget.empty),
        Rows(titleHead: 'Details', stateHead: 'State', children: [
          for (final r in _rows ?? const <Rec>[])
            RowCard(
              leading: ToneIcon(widget.icon, widget.tone),
              title: widget.titleOf(r),
              text: widget.subtitleOf(r),
              pills: [if ('${r['status'] ?? ''}'.isNotEmpty) recordPill('${r['status']}')],
              onTap: widget.open == null ? null : () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => widget.open!(r))),
            ),
        ]),
      ]);
}

String recordDate(Object? iso) {
  final d = DateTime.tryParse('$iso')?.toLocal();
  return d == null ? '' : '${d.year}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';
}

/// Referrals made from, or sent to, this facility. Opening one shows the letter.
class ReferralListScreen extends StatefulWidget {
  const ReferralListScreen({super.key});

  @override
  State<ReferralListScreen> createState() => _ReferralListScreenState();
}

class _ReferralListScreenState extends State<ReferralListScreen> {
  String _direction = 'outgoing';

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: const Text('Referrals')),
        body: _RowList(
          key: ValueKey(_direction),
          icon: Icons.forward_to_inbox_outlined,
          tone: SaloraColors.info,
          header: Choices(options: const [('outgoing', 'Sent'), ('incoming', 'Received')], value: _direction, onChanged: (v) => setState(() => _direction = v)),
          load: (r) => r.referrals(direction: _direction),
          titleOf: (r) => '${r['to_name'] ?? r['to_facility_name'] ?? 'Referral'}${r['specialty'] != null ? ' · ${r['specialty']}' : ''}',
          subtitleOf: (r) => [if ('${r['urgency'] ?? ''}'.isNotEmpty) humanise('${r['urgency']}'), recordDate(r['created_at'])].join(' · '),
          open: (r) => DocumentScreen(title: 'Referral letter', load: (repo) => repo.referralLetter('${r['id']}')),
          empty: 'No referrals.',
        ),
      );
}

/// A patient's prescriptions; opening one shows the prescription slip.
class PatientPrescriptionsScreen extends StatelessWidget {
  const PatientPrescriptionsScreen({super.key, required this.patient});

  final PatientSummary patient;

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: const Text('Prescriptions')),
        body: LoadView<List<Order>>(
          load: () => PrescribingRepository(context.read<Session>().api).of(patient.id),
          builder: (context, orders, reload) => [
            PatientHeader(name: patient.name, lines: [[patient.mrn, if (patient.dateOfBirth.isNotEmpty) 'born ${patient.dateOfBirth}'].join(' · ')]),
            if (orders.isEmpty) const Empty(icon: Icons.medication_outlined, title: 'No prescriptions for this patient.'),
            orderRows(context, orders, patient: patient, onBack: (said) {
              if (said != null && context.mounted) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(said)));
              return reload();
            }),
          ],
        ),
      );
}

/// Over-the-counter sales, newest first. Opening one shows the receipt (with discount, VAT and anything returned).
class SalesListScreen extends StatelessWidget {
  const SalesListScreen({super.key});

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: const Text('Counter sales')),
        body: _RowList(
          icon: Icons.point_of_sale_outlined,
          tone: SaloraColors.amber,
          load: (r) => r.sales(),
          titleOf: (r) => '${r['sale_number'] ?? 'Sale'} · ${naira(r['total_minor'])}',
          subtitleOf: (r) => '${humanise('${r['payment_method'] ?? ''}')} · ${recordDate(r['created_at'])}${(r['returned_minor'] ?? 0) != 0 ? ' · returned ${naira(r['returned_minor'])}' : ''}',
          open: (r) => DocumentScreen(title: 'Receipt', load: (repo) => repo.saleReceipt('${r['id']}')),
          empty: 'No counter sales yet.',
        ),
      );
}

/// Insurance claims and pre-authorizations in two tabs. Opening a claim shows the claim form.
class InsuranceScreen extends StatelessWidget {
  const InsuranceScreen({super.key});

  @override
  Widget build(BuildContext context) => DefaultTabController(
        length: 2,
        child: Scaffold(
          appBar: AppBar(title: const Text('Insurance'), bottom: const TabBar(tabs: [Tab(text: 'Claims'), Tab(text: 'Pre-authorizations')])),
          body: TabBarView(children: [
            _RowList(
              icon: Icons.health_and_safety_outlined,
              tone: SaloraColors.brand,
              load: (r) => r.claims(),
              titleOf: (r) => '${r['number'] ?? 'Claim'} · ${naira(r['claimed_minor'] ?? r['total_minor'])}',
              subtitleOf: (r) => recordDate(r['created_at']),
              open: (r) => DocumentScreen(title: 'Claim form', load: (repo) => repo.claimForm('${r['id']}')),
              empty: 'No claims.',
            ),
            _RowList(
              icon: Icons.fact_check_outlined,
              tone: SaloraColors.info,
              load: (r) => r.preAuthorizations(),
              titleOf: (r) => '${r['number'] ?? 'Pre-authorization'}',
              subtitleOf: (r) => recordDate(r['created_at']),
              empty: 'No pre-authorizations.',
            ),
          ]),
        ),
      );
}

/// Records a death. Deliberately plain and asks for confirmation: the server closes the patient's open visits and appointments and the record can only be reversed by someone with that permission.
/// Where someone died, in the server's own terms.
const deathPlaces = {'ward': 'On a ward here', 'ed': 'In the emergency department here', 'clinic': 'In a clinic here', 'in_transit': 'On the way here', 'home': 'At home', 'other': 'Somewhere else'};

class DeathRecordScreen extends StatefulWidget {
  const DeathRecordScreen({super.key, required this.patient, required this.facilityId});

  final PatientSummary patient;
  final String facilityId;

  @override
  State<DeathRecordScreen> createState() => _DeathRecordScreenState();
}

class _DeathRecordScreenState extends State<DeathRecordScreen> {
  String? _place;
  DateTime _at = DateTime.now();
  final _cause = TextEditingController();
  String? _error;
  bool _busy = false;
  Rec? _existing;
  bool _loaded = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) async {
      try {
        final d = await RecordsRepository(context.read<Session>().api).death(widget.patient.id);
        if (mounted) setState(() {
          _existing = d;
          _loaded = true;
        });
      } catch (e) {
        if (mounted) setState(() {
          _error = friendlyError(e);
          _loaded = true;
        });
      }
    });
  }

  @override
  void dispose() {
    _cause.dispose();
    super.dispose();
  }

  Future<void> _pick() async {
    final d = await showDatePicker(context: context, initialDate: _at, firstDate: DateTime(1900), lastDate: DateTime.now());
    if (d == null || !mounted) return;
    final t = await showTimePicker(context: context, initialTime: TimeOfDay.fromDateTime(_at));
    if (t != null) setState(() => _at = DateTime(d.year, d.month, d.day, t.hour, t.minute));
  }

  Future<void> _save() async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (c) => AlertDialog(
        title: const Text('Record this death?'),
        content: Text('${widget.patient.name} will be marked as deceased and their open visits and appointments will be closed.'),
        actions: [TextButton(onPressed: () => Navigator.pop(c, false), child: const Text('Cancel')), FilledButton(onPressed: () => Navigator.pop(c, true), child: const Text('Record'))],
      ),
    );
    if (ok != true || !mounted) return;
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final r = await RecordsRepository(context.read<Session>().api).recordDeath(patientId: widget.patient.id, facilityId: widget.facilityId, diedAt: _at, place: _place!, cause: _cause.text);
      if (mounted) setState(() {
        _existing = r;
        _busy = false;
      });
    } catch (e) {
      if (mounted) setState(() {
        _error = friendlyError(e);
        _busy = false;
      });
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: const Text('Record a death')),
        body: ScreenList(children: [
          PatientHeader(name: widget.patient.name, lines: [[widget.patient.mrn, if (widget.patient.dateOfBirth.isNotEmpty) 'born ${widget.patient.dateOfBirth}'].join(' · ')]),
          if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
          if (!_loaded) const Center(child: CircularProgressIndicator()),
          if (_loaded && _existing != null) Panel(children: [const PanelTitle('A death is already recorded for this patient.'), ...renderDocument(context, _existing!, 0)]),
          if (_loaded && _existing == null) ...[
            DropdownButtonFormField<String>(
              value: _place,
              isExpanded: true,
              decoration: const InputDecoration(labelText: 'Where they died'),
              items: [for (final e in deathPlaces.entries) DropdownMenuItem(value: e.key, child: Text(e.value))],
              onChanged: (v) => setState(() => _place = v ?? _place),
            ),
            const SizedBox(height: 14),
            OutlinedButton.icon(onPressed: _pick, icon: const Icon(Icons.schedule), label: Text('Time of death: ${recordDate(_at.toIso8601String())} ${_at.hour.toString().padLeft(2, '0')}:${_at.minute.toString().padLeft(2, '0')}')),
            const SizedBox(height: 14),
            KeepTyping(fields: [_cause], child: TextField(controller: _cause, maxLines: 3, maxLength: 2000, decoration: const InputDecoration(labelText: 'Cause of death, as known (optional)'))),
            const SizedBox(height: 8),
            FilledButton(onPressed: _busy || _place == null ? null : _save, child: Text(_busy ? 'Saving…' : _place == null ? 'Choose where they died' : 'Record death')),
          ],
        ]),
      );
}

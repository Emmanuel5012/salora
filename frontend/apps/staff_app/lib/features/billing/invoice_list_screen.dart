import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/session.dart';
import '../../core/ui.dart';
import '../appointments/appointment_repository.dart' show AppointmentRepository, FacilityInfo;
import '../patients/patient_repository.dart';
import '../patients/patient_search_screen.dart';
import 'billing_repository.dart';
import 'invoice_screen.dart';
import 'money.dart';

String invoiceStateText(InvoiceRow r) => switch (r.status) {
      'draft' => 'Draft',
      'void' => 'Void',
      _ => switch (r.paymentStatus) { 'paid' => 'Paid', 'partial' => 'Part paid', _ => 'To collect' },
    };

/// The state of an invoice in a coloured word.
Pill invoicePill(InvoiceRow r) {
  final (tone, icon) = switch (r.status) {
    'draft' => (SaloraColors.muted, Icons.edit_note),
    'void' => (SaloraColors.red, Icons.block),
    _ => switch (r.paymentStatus) { 'paid' => (SaloraColors.green, Icons.check), 'partial' => (SaloraColors.info, Icons.timelapse), _ => (SaloraColors.amber, Icons.schedule) },
  };
  return Pill(invoiceStateText(r), tone, icon: icon);
}

/// Invoices: what is still to collect, drafts being built, and everything. People who manage billing can start a new one.
class InvoiceListScreen extends StatefulWidget {
  const InvoiceListScreen({super.key, this.repository, this.facilities});

  final BillingRepository? repository;

  /// Tests supply the facilities; the app asks the server.
  final List<FacilityInfo>? facilities;

  @override
  State<InvoiceListScreen> createState() => _InvoiceListScreenState();
}

class _InvoiceListScreenState extends State<InvoiceListScreen> {
  String _filter = 'unpaid';
  List<InvoiceRow>? _items;
  String? _error;
  int _loadId = 0;

  BillingRepository get _repo => widget.repository ?? BillingRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    final mine = ++_loadId;
    setState(() {
      _error = null;
      _items = null;
    });
    try {
      final list = await _repo.invoices(filter: _filter == 'all' ? null : _filter);
      if (mounted && mine == _loadId) setState(() => _items = list);
    } catch (e) {
      if (mounted && mine == _loadId) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _create() async {
    final patient = await Navigator.of(context).push<PatientSummary>(MaterialPageRoute(builder: (_) => const PatientSearchScreen(pickMode: true)));
    if (patient == null || !mounted) return;
    try {
      final facilities = widget.facilities ?? await AppointmentRepository(context.read<Session>().api).facilities();
      if (!mounted) return;
      final facility = facilities.length == 1 ? facilities.first : await showDialog<FacilityInfo>(context: context, builder: (_) => _FacilityDialog(facilities: facilities));
      if (facility == null || !mounted) return;
      final invoice = await _repo.create(patientId: patient.id, facilityId: facility.id);
      if (!mounted) return;
      await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => InvoiceScreen(invoiceId: invoice.row.id, repository: widget.repository)));
      if (mounted) await _load();
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  @override
  Widget build(BuildContext context) {
    final mayManage = context.watch<Session>().can('billing.manage');
    return WorkScreen(
      title: 'Billing',
      icon: Icons.add,
      label: 'New invoice',
      onPressed: mayManage ? _create : null,
      body: ScreenList(
        wide: true,
        onRefresh: _load,
        underButton: true,
        children: [
          Choices(
            options: const [('unpaid', 'To collect'), ('draft', 'Drafts'), ('all', 'All')],
            value: _filter,
            onChanged: (v) {
              setState(() => _filter = v);
              _load();
            },
          ),
          if (_error != null) ErrorBanner(_error!),
          if (_items == null && _error == null) const Placeholders(),
          if (_items != null && _items!.isEmpty) Empty(icon: Icons.receipt_long_outlined, title: _filter == 'unpaid' ? 'Nothing is waiting to be collected.' : _filter == 'draft' ? 'No drafts.' : 'No invoices yet.'),
          Rows(titleHead: 'Patient and invoice', stateHead: 'State', trailingHead: 'Total', children: [
          for (final r in _items ?? const <InvoiceRow>[])
            RowCard(
              title: r.patientName ?? 'Patient',
              text: r.number ?? 'Draft',
              pills: [invoicePill(r), if (r.status == 'issued' && r.balanceMinor > 0) Pill('${formatNaira(r.balanceMinor)} due', SaloraColors.ink)],
              trailing: Text(formatNaira(r.totalMinor), style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
              onTap: () async {
                await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => InvoiceScreen(invoiceId: r.id, repository: widget.repository)));
                if (mounted) await _load();
              },
            ),
          ]),
        ],
      ),
    );
  }
}

class _FacilityDialog extends StatelessWidget {
  const _FacilityDialog({required this.facilities});

  final List<FacilityInfo> facilities;

  @override
  Widget build(BuildContext context) => SimpleDialog(
        title: const Text('Which facility?'),
        children: [for (final f in facilities) SimpleDialogOption(onPressed: () => Navigator.pop(context, f), child: Text(f.name))],
      );
}

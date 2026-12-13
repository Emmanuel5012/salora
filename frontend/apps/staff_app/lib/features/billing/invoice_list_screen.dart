import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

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
    return Scaffold(
      appBar: AppBar(title: const Text('Billing')),
      floatingActionButton: mayManage ? FloatingActionButton.extended(onPressed: _create, icon: const Icon(Icons.add), label: const Text('New invoice')) : null,
      body: Column(
        children: [
          Padding(
            padding: const EdgeInsets.all(12),
            child: SegmentedButton<String>(
              segments: const [ButtonSegment(value: 'unpaid', label: Text('To collect')), ButtonSegment(value: 'draft', label: Text('Drafts')), ButtonSegment(value: 'all', label: Text('All'))],
              selected: {_filter},
              onSelectionChanged: (s) {
                setState(() => _filter = s.first);
                _load();
              },
            ),
          ),
          Expanded(
            child: RefreshIndicator(
              onRefresh: _load,
              child: ListView(
                padding: const EdgeInsets.only(bottom: 88),
                children: [
                  if (_error != null) Padding(padding: const EdgeInsets.all(12), child: ErrorBanner(_error!)),
                  if (_items == null && _error == null) const Padding(padding: EdgeInsets.all(24), child: Center(child: CircularProgressIndicator())),
                  if (_items != null && _items!.isEmpty) Padding(padding: const EdgeInsets.all(24), child: Center(child: Text(_filter == 'unpaid' ? 'Nothing is waiting to be collected.' : _filter == 'draft' ? 'No drafts.' : 'No invoices yet.'))),
                  for (final r in _items ?? const <InvoiceRow>[])
                    ListTile(
                      leading: Icon(r.status == 'draft' ? Icons.edit_note : r.status == 'void' ? Icons.block : r.balanceMinor > 0 ? Icons.request_quote_outlined : Icons.check_circle_outline),
                      title: Text(r.patientName ?? 'Patient'),
                      subtitle: Text('${r.number ?? 'Draft'} · ${invoiceStateText(r)}${r.status == 'issued' && r.balanceMinor > 0 ? ' · ${formatNaira(r.balanceMinor)} due' : ''}'),
                      trailing: Text(formatNaira(r.totalMinor), style: const TextStyle(fontWeight: FontWeight.w600)),
                      onTap: () async {
                        await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => InvoiceScreen(invoiceId: r.id, repository: widget.repository)));
                        if (mounted) await _load();
                      },
                    ),
                ],
              ),
            ),
          ),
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

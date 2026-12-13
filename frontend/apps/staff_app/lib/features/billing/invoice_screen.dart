import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/api_client.dart';
import '../../core/session.dart';
import '../../core/ui.dart';
import '../../offline/sync_service.dart' show uuid4;
import '../vitals/vitals_screen.dart' show stamp;
import 'billing_repository.dart';
import 'invoice_list_screen.dart' show invoiceStateText;
import 'money.dart';

String _qtyText(double q) => q == q.roundToDouble() ? q.toInt().toString() : q.toString();

bool validQuantity(String s) {
  final t = s.trim();
  return RegExp(r'^\d{1,11}(\.\d{1,3})?$').hasMatch(t) && double.parse(t) > 0;
}

/// One invoice: its lines, totals and payments, and what the person may do (build a draft, issue it, take payment, void it).
/// Prices come from the server (price snapshots); the server enforces every rule, and its messages are shown as they are.
class InvoiceScreen extends StatefulWidget {
  const InvoiceScreen({super.key, required this.invoiceId, this.repository});

  final String invoiceId;
  final BillingRepository? repository;

  @override
  State<InvoiceScreen> createState() => _InvoiceScreenState();
}

class _InvoiceScreenState extends State<InvoiceScreen> {
  InvoiceDetail? _d;
  String? _error;
  String? _notice;
  bool _busy = false;

  // A payment whose outcome is unknown (a lost connection) must be retried with the SAME key, or it could be recorded twice.
  String? _pendingKey;
  String? _pendingSignature;

  BillingRepository get _repo => widget.repository ?? BillingRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load({bool keepMessages = false}) async {
    setState(() {
      if (!keepMessages) {
        _error = null;
        _notice = null;
      }
    });
    try {
      final d = await _repo.invoice(widget.invoiceId);
      if (mounted) setState(() => _d = d);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _run(Future<void> Function() action, String? done) async {
    setState(() {
      _busy = true;
      _error = null;
      _notice = null;
    });
    try {
      await action();
      _notice = done;
    } catch (e) {
      _error = friendlyError(e);
    }
    if (!mounted) return;
    setState(() => _busy = false);
    await _load(keepMessages: true);
  }

  Future<void> _addService() async {
    final choice = await showDialog<(BillableService, String)>(context: context, builder: (_) => _ServiceDialog(repository: _repo));
    if (choice != null) await _run(() => _repo.addService(widget.invoiceId, choice.$1.id, choice.$2), '${choice.$1.name} added.');
  }

  Future<void> _addManual() async {
    final c = await showDialog<_Manual>(context: context, builder: (_) => const _ManualDialog());
    if (c != null) await _run(() => _repo.addManual(widget.invoiceId, description: c.description, category: c.category, quantity: c.quantity, unitPriceMinor: c.unitPriceMinor), 'Charge added.');
  }

  Future<void> _discount(InvoiceDetail d) async {
    final r = await showDialog<(int, String)>(context: context, builder: (_) => _DiscountDialog(current: d.discountMinor, subtotal: d.subtotalMinor));
    if (r != null) await _run(() => _repo.setDiscount(widget.invoiceId, r.$1, r.$2), r.$1 == 0 ? 'Discount removed.' : 'Discount of ${formatNaira(r.$1)} set.');
  }

  Future<void> _issue(InvoiceDetail d) async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (_) => AlertDialog(
        title: const Text('Issue this invoice?'),
        content: Text('The total is ${formatNaira(d.row.totalMinor)}. Once issued the lines and prices are fixed and the patient can be asked to pay.'),
        actions: [TextButton(onPressed: () => Navigator.pop(context, false), child: const Text('Not yet')), FilledButton(onPressed: () => Navigator.pop(context, true), child: const Text('Issue'))],
      ),
    );
    if (ok == true) await _run(() => _repo.issue(widget.invoiceId), 'The invoice is issued.');
  }

  Future<void> _void() async {
    final reason = await showDialog<String>(context: context, builder: (_) => const _VoidDialog());
    if (reason != null) await _run(() => _repo.voidInvoice(widget.invoiceId, reason), 'The invoice is void.');
  }

  Future<void> _pay(InvoiceDetail d) async {
    final p = await showDialog<_Payment>(context: context, builder: (_) => _PaymentDialog(balance: d.balanceMinor));
    if (p == null || !mounted) return;
    final signature = '${p.method}|${p.amountMinor}|${p.reference ?? ''}';
    // Same payment as an attempt whose answer never arrived: reuse its key. Anything different is a new payment with a new key.
    final key = (_pendingKey != null && _pendingSignature == signature) ? _pendingKey! : uuid4();
    setState(() {
      _busy = true;
      _error = null;
      _notice = null;
    });
    try {
      final replayed = await _repo.pay(widget.invoiceId, method: p.method, amountMinor: p.amountMinor, reference: p.reference, idempotencyKey: key);
      _pendingKey = null;
      _pendingSignature = null;
      _notice = replayed ? 'That payment had already been recorded; nothing was charged twice.' : '${formatNaira(p.amountMinor)} received (${methodLabel(p.method)}).';
    } on ApiException catch (e) {
      if (e.isNetwork) {
        _pendingKey = key;                                   // unknown outcome: keep the key for the retry
        _pendingSignature = signature;
        _error = 'The connection was lost, so it is not known whether this payment was recorded. Check the payments below, or press Take payment and enter the same details again: it cannot be recorded twice.';
      } else {
        _pendingKey = null;                                  // a definite refusal: nothing was recorded
        _pendingSignature = null;
        _error = friendlyError(e);
      }
    } catch (e) {
      _error = friendlyError(e);
    }
    if (!mounted) return;
    setState(() => _busy = false);
    await _load(keepMessages: true);
  }

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    final d = _d;
    final scheme = Theme.of(context).colorScheme;
    final mayManage = session.can('billing.manage');
    final mayPay = session.can('payments.take');
    return Scaffold(
      appBar: AppBar(title: Text(d?.row.number ?? 'Invoice')),
      body: RefreshIndicator(
        onRefresh: _load,
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            if (_notice != null) Card(color: scheme.primaryContainer, child: Padding(padding: const EdgeInsets.all(12), child: Text(_notice!))),
            if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 8), child: ErrorBanner(_error!)),
            if (d == null && _error == null) const Padding(padding: EdgeInsets.all(24), child: Center(child: CircularProgressIndicator())),
            if (d != null) ...[
              Text(d.row.patientName ?? 'Patient', style: Theme.of(context).textTheme.titleLarge),
              Text('${d.row.mrn ?? ''}${d.row.mrn == null ? '' : ' · '}${invoiceStateText(d.row)}'),
              if (d.row.status == 'void' && (d.voidReason ?? '').isNotEmpty) Text('Void: ${d.voidReason}', style: TextStyle(color: scheme.error)),
              const SizedBox(height: 12),
              Text('Charges', style: Theme.of(context).textTheme.titleMedium),
              if (d.items.isEmpty) const Padding(padding: EdgeInsets.symmetric(vertical: 8), child: Text('No charges yet.')),
              for (final i in d.items)
                ListTile(
                  dense: true,
                  contentPadding: EdgeInsets.zero,
                  title: Text(i.description),
                  subtitle: Text('${_qtyText(i.quantity)} × ${formatNaira(i.unitPriceMinor)}'),
                  trailing: Row(mainAxisSize: MainAxisSize.min, children: [
                    Text(formatNaira(i.lineTotalMinor)),
                    if (d.isDraft && mayManage) IconButton(tooltip: 'Remove ${i.description}', icon: const Icon(Icons.delete_outline), onPressed: _busy ? null : () => _run(() => _repo.removeItem(widget.invoiceId, i.id), 'Removed.')),
                  ]),
                ),
              const Divider(),
              _Row('Subtotal', formatNaira(d.subtotalMinor)),
              if (d.discountMinor > 0) _Row('Discount${(d.discountReason ?? '').isEmpty ? '' : ' (${d.discountReason})'}', '-${formatNaira(d.discountMinor)}'),
              _Row('Total', formatNaira(d.row.totalMinor), bold: true),
              if (d.paidMinor > 0) _Row('Paid', formatNaira(d.paidMinor)),
              if (d.insurerMinor > 0) _Row('Insurer', formatNaira(d.insurerMinor)),
              if (d.isIssued) _Row('To pay', formatNaira(d.balanceMinor), bold: true),
              const SizedBox(height: 12),
              if (d.isDraft && mayManage)
                Wrap(spacing: 8, runSpacing: 8, children: [
                  OutlinedButton.icon(onPressed: _busy ? null : _addService, icon: const Icon(Icons.add), label: const Text('Add a service')),
                  OutlinedButton.icon(onPressed: _busy ? null : _addManual, icon: const Icon(Icons.edit_outlined), label: const Text('Add another charge')),
                  if (d.items.isNotEmpty) OutlinedButton.icon(onPressed: _busy ? null : () => _discount(d), icon: const Icon(Icons.percent), label: const Text('Discount')),
                ]),
              if (d.isDraft && mayManage) ...[
                const SizedBox(height: 8),
                FilledButton(onPressed: _busy || d.items.isEmpty ? null : () => _issue(d), child: const Text('Issue invoice')),
              ],
              if (d.isIssued && mayPay && d.balanceMinor > 0) FilledButton.icon(onPressed: _busy ? null : () => _pay(d), icon: const Icon(Icons.payments_outlined), label: Text('Take payment (${formatNaira(d.balanceMinor)} due)')),
              if ((d.isDraft || d.isIssued) && mayManage) TextButton(onPressed: _busy ? null : _void, child: const Text('Void invoice')),
              if (d.payments.isNotEmpty) ...[
                const SizedBox(height: 16),
                Text('Payments', style: Theme.of(context).textTheme.titleMedium),
                for (final p in d.payments)
                  ListTile(
                    dense: true,
                    contentPadding: EdgeInsets.zero,
                    title: Text('${formatNaira(p.amountMinor)} · ${methodLabel(p.method)}'),
                    subtitle: Text('Receipt ${p.receipt}${p.receivedAt == null ? '' : ' · ${stamp(p.receivedAt!)}'}${(p.reference ?? '').isEmpty ? '' : ' · ${p.reference}'}'),
                  ),
              ],
            ],
          ],
        ),
      ),
    );
  }
}

class _Row extends StatelessWidget {
  const _Row(this.label, this.value, {this.bold = false});

  final String label;
  final String value;
  final bool bold;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.symmetric(vertical: 2),
        child: Row(children: [Expanded(child: Text(label, style: TextStyle(fontWeight: bold ? FontWeight.w700 : FontWeight.w400))), Text(value, style: TextStyle(fontWeight: bold ? FontWeight.w700 : FontWeight.w400))]),
      );
}

class _ServiceDialog extends StatefulWidget {
  const _ServiceDialog({required this.repository});

  final BillingRepository repository;

  @override
  State<_ServiceDialog> createState() => _ServiceDialogState();
}

class _ServiceDialogState extends State<_ServiceDialog> {
  List<BillableService>? _services;
  String? _error;
  BillableService? _chosen;
  final _qty = TextEditingController(text: '1');

  @override
  void initState() {
    super.initState();
    widget.repository.services().then((s) {
      if (mounted) setState(() => _services = s);
    }).catchError((Object e) {
      if (mounted) setState(() => _error = friendlyError(e));
    });
  }

  @override
  void dispose() {
    _qty.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: const Text('Add a service'),
      content: SizedBox(
        width: 400,
        child: _error != null
            ? ErrorBanner(_error!)
            : _services == null
                ? const SizedBox(height: 80, child: Center(child: CircularProgressIndicator()))
                : Column(mainAxisSize: MainAxisSize.min, children: [
                    Flexible(
                      child: ListView(shrinkWrap: true, children: [
                        if (_services!.isEmpty) const Padding(padding: EdgeInsets.all(8), child: Text('No services have a price yet.')),
                        for (final s in _services!) RadioListTile<BillableService>(dense: true, value: s, groupValue: _chosen, onChanged: (v) => setState(() => _chosen = v), title: Text(s.name), subtitle: Text(formatNaira(s.priceMinor))),
                      ]),
                    ),
                    TextField(controller: _qty, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: const InputDecoration(labelText: 'Quantity'), onChanged: (_) => setState(() {})),
                  ]),
      ),
      actions: [TextButton(onPressed: () => Navigator.pop(context), child: const Text('Cancel')), FilledButton(onPressed: _chosen != null && validQuantity(_qty.text) ? () => Navigator.pop(context, (_chosen!, _qty.text.trim())) : null, child: const Text('Add'))],
    );
  }
}

class _Manual {
  _Manual(this.description, this.category, this.quantity, this.unitPriceMinor);

  final String description;
  final String category;
  final String quantity;
  final int unitPriceMinor;
}

class _ManualDialog extends StatefulWidget {
  const _ManualDialog();

  @override
  State<_ManualDialog> createState() => _ManualDialogState();
}

class _ManualDialogState extends State<_ManualDialog> {
  final _desc = TextEditingController();
  final _qty = TextEditingController(text: '1');
  final _price = TextEditingController();
  String _category = 'other';

  @override
  void dispose() {
    _desc.dispose();
    _qty.dispose();
    _price.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final price = parseNaira(_price.text);
    final ok = _desc.text.trim().isNotEmpty && validQuantity(_qty.text) && price != null;
    return AlertDialog(
      title: const Text('Add another charge'),
      content: SingleChildScrollView(
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          TextField(controller: _desc, maxLength: 255, decoration: const InputDecoration(labelText: 'What is it for?'), onChanged: (_) => setState(() {})),
          DropdownButtonFormField<String>(value: _category, decoration: const InputDecoration(labelText: 'Kind'), items: [for (final c in chargeCategories) DropdownMenuItem(value: c.$1, child: Text(c.$2))], onChanged: (v) => setState(() => _category = v ?? _category)),
          TextField(controller: _qty, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: const InputDecoration(labelText: 'Quantity'), onChanged: (_) => setState(() {})),
          TextField(controller: _price, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: InputDecoration(labelText: 'Price each (₦)', helperText: _price.text.isEmpty ? null : (price == null ? 'Enter an amount like 2500 or 2500.50' : formatNaira(price))), onChanged: (_) => setState(() {})),
        ]),
      ),
      actions: [TextButton(onPressed: () => Navigator.pop(context), child: const Text('Cancel')), FilledButton(onPressed: ok ? () => Navigator.pop(context, _Manual(_desc.text, _category, _qty.text.trim(), price)) : null, child: const Text('Add'))],
    );
  }
}

class _DiscountDialog extends StatefulWidget {
  const _DiscountDialog({required this.current, required this.subtotal});

  final int current;
  final int subtotal;

  @override
  State<_DiscountDialog> createState() => _DiscountDialogState();
}

class _DiscountDialogState extends State<_DiscountDialog> {
  late final _amount = TextEditingController(text: widget.current == 0 ? '' : (widget.current / 100).toStringAsFixed(2));
  final _reason = TextEditingController();

  @override
  void dispose() {
    _amount.dispose();
    _reason.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final blank = _amount.text.trim().isEmpty || _amount.text.trim() == '0';
    final amount = blank ? 0 : parseNaira(_amount.text);
    final reasonOk = amount == 0 || _reason.text.trim().length >= 10;
    final tooBig = amount != null && amount > widget.subtotal;
    return AlertDialog(
      title: const Text('Discount'),
      content: Column(mainAxisSize: MainAxisSize.min, children: [
        TextField(controller: _amount, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: InputDecoration(labelText: 'Discount amount (₦)', helperText: 'Leave empty to remove a discount', errorText: amount == null ? 'Enter an amount like 500 or 500.50' : tooBig ? 'More than the subtotal (${formatNaira(widget.subtotal)})' : null), onChanged: (_) => setState(() {})),
        TextField(controller: _reason, maxLength: 300, decoration: const InputDecoration(labelText: 'Reason', helperText: 'At least 10 characters when giving a discount'), onChanged: (_) => setState(() {})),
      ]),
      actions: [TextButton(onPressed: () => Navigator.pop(context), child: const Text('Cancel')), FilledButton(onPressed: amount != null && !tooBig && reasonOk ? () => Navigator.pop(context, (amount, _reason.text.trim())) : null, child: const Text('Set discount'))],
    );
  }
}

class _VoidDialog extends StatefulWidget {
  const _VoidDialog();

  @override
  State<_VoidDialog> createState() => _VoidDialogState();
}

class _VoidDialogState extends State<_VoidDialog> {
  final _c = TextEditingController();

  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: const Text('Void this invoice?'),
      content: Column(mainAxisSize: MainAxisSize.min, children: [
        const Text('A voided invoice cannot be used again. An invoice with payments on it cannot be voided until they are refunded.'),
        TextField(controller: _c, autofocus: true, maxLength: 500, decoration: const InputDecoration(labelText: 'Reason', helperText: 'At least 10 characters; kept in the record'), onChanged: (_) => setState(() {})),
      ]),
      actions: [TextButton(onPressed: () => Navigator.pop(context), child: const Text('Keep it')), FilledButton(onPressed: _c.text.trim().length >= 10 ? () => Navigator.pop(context, _c.text.trim()) : null, child: const Text('Void invoice'))],
    );
  }
}

class _Payment {
  _Payment(this.method, this.amountMinor, this.reference);

  final String method;
  final int amountMinor;
  final String? reference;
}

class _PaymentDialog extends StatefulWidget {
  const _PaymentDialog({required this.balance});

  final int balance;

  @override
  State<_PaymentDialog> createState() => _PaymentDialogState();
}

class _PaymentDialogState extends State<_PaymentDialog> {
  String _method = 'cash';
  late final _amount = TextEditingController(text: (widget.balance / 100).toStringAsFixed(2));
  final _reference = TextEditingController();

  @override
  void dispose() {
    _amount.dispose();
    _reference.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final amount = parseNaira(_amount.text);
    final tooMuch = amount != null && amount > widget.balance;
    final needsRef = _method != 'cash';
    final ok = amount != null && !tooMuch && (!needsRef || _reference.text.trim().isNotEmpty);
    return AlertDialog(
      title: const Text('Take payment'),
      content: SingleChildScrollView(
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text('${formatNaira(widget.balance)} is due.'),
          const SizedBox(height: 8),
          DropdownButtonFormField<String>(value: _method, decoration: const InputDecoration(labelText: 'How was it paid?'), items: [for (final m in paymentMethods) DropdownMenuItem(value: m.$1, child: Text(m.$2))], onChanged: (v) => setState(() => _method = v ?? _method)),
          TextField(controller: _amount, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: InputDecoration(labelText: 'Amount received (₦)', errorText: amount == null ? 'Enter an amount like 5000 or 5000.50' : tooMuch ? 'More than is due' : null), onChanged: (_) => setState(() {})),
          TextField(controller: _reference, maxLength: 100, decoration: InputDecoration(labelText: needsRef ? 'Reference (receipt or transfer number)' : 'Reference (optional)'), onChanged: (_) => setState(() {})),
        ]),
      ),
      actions: [
        TextButton(onPressed: () => Navigator.pop(context), child: const Text('Cancel')),
        FilledButton(onPressed: ok ? () => Navigator.pop(context, _Payment(_method, amount, _reference.text.trim().isEmpty ? null : _reference.text.trim())) : null, child: Text(amount == null ? 'Record payment' : 'Record ${formatNaira(amount)}')),
      ],
    );
  }
}

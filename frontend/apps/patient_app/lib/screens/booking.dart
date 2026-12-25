import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:salora_core/money.dart';

import '../app.dart';
import '../models.dart';
import '../parts.dart';
import '../patient_api.dart';
import '../words.dart';

/// One booking: its status, paying for it and cancelling it.
class BookingScreen extends StatefulWidget {
  const BookingScreen({super.key, required this.reference});

  final String reference;

  @override
  State<BookingScreen> createState() => _BookingScreenState();
}

class _BookingScreenState extends State<BookingScreen> with Busy, WidgetsBindingObserver {
  Visit? _visit;
  bool _paying = false;

  PatientApi get _api => context.read<PatientApi>();

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    WidgetsBinding.instance.addPostFrameCallback((_) => _show(() => _api.booking(widget.reference)));
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  /// Back from the payment page in the browser: ask the server whether the money arrived.
  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed && _paying && _visit?.mustPay == true) _check();
  }

  Future<void> _show(Future<Visit> Function() load) => run(() async {
        final v = await load();
        if (mounted) setState(() => _visit = v);
      });

  Future<void> _check() => _show(() => _api.checkPayment(widget.reference));

  Future<void> _pay() => run(() async {
        final page = await _api.paymentPage(widget.reference);
        if (page.scheme != 'https' || !await openOutside(page)) {
          if (mounted) setState(() => problem = 'The payment page could not be opened. Please try again.');
          return;
        }
        if (mounted) setState(() => _paying = true);
      });

  Future<void> _cancel() async {
    final paid = _visit?.paymentStatus == 'paid';
    final sure = await ask(context, title: 'Cancel this booking?', text: 'Your time is given to someone else.${paid ? ' The hospital returns your money itself; ask them how long it takes.' : ''}', yes: 'Cancel booking', no: 'Keep it');
    if (sure) await _show(() => _api.cancel(widget.reference));
  }

  @override
  Widget build(BuildContext context) {
    final v = _visit;
    return Scaffold(
      appBar: AppBar(title: const Text('Your booking')),
      body: RefreshIndicator(
        onRefresh: () => _show(() => _api.booking(widget.reference)),
        child: ListView(
          physics: const AlwaysScrollableScrollPhysics(),
          padding: const EdgeInsets.all(16),
          children: [
            if (busy) const LinearProgressIndicator(),
            problemBanner(),
            if (v != null) ...[
              VisitPanel(v),
              if (v.mustPay) ...[
                if (v.payBefore != null) Text('This time is kept for you until ${clock(v.payBefore!)}. The money goes to the hospital.'),
                const SizedBox(height: 8),
                FilledButton(onPressed: busy ? null : _pay, child: Text('Pay ${formatNaira(v.amount!)}')),
                const SizedBox(height: 4),
                const Text('The payment page opens in your browser. Come back here when you have paid.'),
                TextButton(onPressed: busy ? null : _check, child: const Text('I have paid: check now')),
              ],
              if (v.canCancel) Padding(padding: const EdgeInsets.only(top: 16), child: OutlinedButton(onPressed: busy ? null : _cancel, child: const Text('Cancel this booking'))),
            ],
          ],
        ),
      ),
    );
  }
}

/// Everything there is to know about a visit.
class VisitPanel extends StatelessWidget {
  const VisitPanel(this.visit, {super.key});

  final Visit visit;

  @override
  Widget build(BuildContext context) {
    final (label, tone) = visitStatus(visit.status);
    return Panel(children: [
      StepsLine(visitSteps(visit.status, paysOnline: visit.paymentStatus != null && visit.paymentStatus != 'at_hospital')),
      Pill(label, tone),
      Fact('When', whenText(visit.startsAt)),
      Fact('Where', [visit.hospital, if (visit.address.isNotEmpty) visit.address].join('\n')),
      if (visit.service != null) Fact('For', visit.service!),
      if (visit.doctor != null) Fact('With', visit.doctor!),
      if (visit.paymentStatus != null) Fact('Payment', '${visit.amount == null ? '' : '${formatNaira(visit.amount!)}. '}${paymentText(visit.paymentStatus)}'),
      if (visit.reference != null) Fact('Reference', visit.reference!),
      if (visit.message != null) Fact('From the hospital', visit.message!),
      if (visit.hospitalPhone != null)
        Padding(padding: const EdgeInsets.only(top: 8), child: TextButton.icon(icon: const Icon(Icons.call_outlined), label: Text('Call ${visit.hospitalPhone}'), onPressed: () => openOutside(Uri(scheme: 'tel', path: visit.hospitalPhone)))),
    ]);
  }
}

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:salora_core/money.dart';
import 'package:salora_core/theme.dart';

import '../app.dart';
import '../models.dart';
import '../motion.dart';
import '../parts.dart';
import '../patient_api.dart';
import '../words.dart';
import 'facility.dart';

/// One booking: its status, paying for it and cancelling it.
class BookingScreen extends StatefulWidget {
  const BookingScreen({super.key, required this.reference, this.made});

  /// The booking the person has just made: said first, and shown without asking the server again.
  final Visit? made;

  final String reference;

  @override
  State<BookingScreen> createState() => _BookingScreenState();
}

class _BookingScreenState extends State<BookingScreen> with Busy, WidgetsBindingObserver {
  late Visit? _visit = widget.made;
  bool _paying = false;

  PatientApi get _api => context.read<PatientApi>();

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    if (_visit == null) WidgetsBinding.instance.addPostFrameCallback((_) => _show(() => _api.booking(widget.reference)));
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
      bottomNavigationBar: v == null || !v.mustPay
          ? null
          : BottomBar(
              child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                FilledButton(onPressed: busy ? null : _pay, child: Text('Pay ${formatNaira(v.amount!)}')),
                TextButton(onPressed: busy ? null : _check, child: const Text('I have paid: check now')),
              ]),
            ),
      body: Reading(
        child: RefreshIndicator(
          onRefresh: () => _show(() => _api.booking(widget.reference)),
          child: ListView(
            physics: const AlwaysScrollableScrollPhysics(),
            padding: const EdgeInsets.all(16),
            children: [
              SizedBox(height: 4, child: busy && v != null ? const LinearProgressIndicator() : null),
              problemBanner(),
              if (v == null && busy) waiting,
              if (v == null && !busy) TextButton(onPressed: () => _show(() => _api.booking(widget.reference)), child: const Text('Try again')),
              if (v != null) ...[
                if (widget.made != null) _Made(v),
                VisitPanel(v),
                if (v.mustPay) ...[
                  if (v.payBefore != null) Notice.info('This time is kept for you until ${clock(v.payBefore!)}. The money goes to the hospital.'),
                  const Text('The payment page opens in your browser. Come back here when you have paid.'),
                ],
                if (v.canCancel) Padding(padding: const EdgeInsets.only(top: 16), child: OutlinedButton(onPressed: busy ? null : _cancel, child: const Text('Cancel this booking'))),
                if (isOver(v) && v.hospitalSlug != null)
                  Padding(padding: const EdgeInsets.only(top: 8), child: OutlinedButton(onPressed: () => open<void>(context, FacilityScreen(slug: v.hospitalSlug!, name: v.hospital)), child: const Text('Book here again'))),
              ],
            ],
          ),
        ),
      ),
    );
  }
}

/// Said once, right after booking: what has happened, and what has not happened yet.
class _Made extends StatelessWidget {
  const _Made(this.v);

  final Visit v;

  @override
  Widget build(BuildContext context) {
    final (icon, tone, title, text) = switch (v.status) {
      'unpaid' => (Icons.schedule, SaloraColors.amber, 'Your time is kept for you', 'Pay to send your booking to the hospital.'),
      'new' || 'requested' => (Icons.check, SaloraColors.green, 'Your booking is sent', 'It is not final until the hospital confirms it. You will see that here.'),
      'confirmed' => (Icons.check, SaloraColors.green, 'Your visit is confirmed', 'The hospital is expecting you.'),
      _ => (null, null, null, null),
    };
    if (icon == null) return const SizedBox();
    return Semantics(
      liveRegion: true,
      child: Padding(
        padding: const EdgeInsets.only(top: 8, bottom: 20),
        child: Column(children: [
          DoneMark(color: tone!, icon: icon),
          const SizedBox(height: 14),
          Text(title!, textAlign: TextAlign.center, style: Theme.of(context).textTheme.headlineSmall?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w800)),
          const SizedBox(height: 4),
          Text(text!, textAlign: TextAlign.center),
        ]),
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
    final ink = Theme.of(context).textTheme.titleLarge?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700);
    return Panel(children: [
      StepsLine(visitSteps(visit.status, paysOnline: visit.paymentStatus != null && visit.paymentStatus != 'at_hospital')),
      Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        if (visit.startsAt != null) ...[DateTile(visit.startsAt!, quiet: isOver(visit)), const SizedBox(width: 12)],
        Expanded(child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [Text(whenText(visit.startsAt), style: ink), const SizedBox(height: 6), Pill(label, tone)])),
      ]),
      const Divider(height: 28),
      Fact('Where', [visit.hospital, if (visit.address.isNotEmpty) visit.address].join('\n')),
      if (visit.service != null) Fact('For', visit.service!),
      if (visit.doctor != null) Fact('With', visit.doctor!),
      if (visit.paymentStatus != null) Fact('Payment', '${visit.amount == null ? '' : '${formatNaira(visit.amount!)}. '}${paymentText(visit.paymentStatus)}'),
      if (visit.reference != null) Fact('Reference', visit.reference!),
      if (visit.message != null) Fact('From the hospital', visit.message!),
      if (visit.hospitalPhone != null)
        Padding(padding: const EdgeInsets.only(top: 14), child: OutlinedButton.icon(icon: const Icon(Icons.call_outlined), label: Text('Call ${visit.hospitalPhone}'), onPressed: () => openOutside(Uri(scheme: 'tel', path: visit.hospitalPhone)))),
    ]);
  }
}

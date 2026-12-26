import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:salora_core/theme.dart';

import '../models.dart';
import '../parts.dart';
import '../patient_api.dart';
import '../words.dart';
import 'booking.dart';

class VisitsScreen extends StatelessWidget {
  const VisitsScreen({super.key});

  static const _over = {'completed', 'declined', 'cancelled', 'expired', 'no_show'};

  static bool _past(Visit v) => _over.contains(v.status) || (v.startsAt != null && DateTime.parse(v.startsAt!).add(const Duration(hours: 12)).isBefore(DateTime.now()));

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: const Text('Appointments')),
        body: LoadView<Records<Visit>>(
          load: context.read<PatientApi>().visits,
          builder: (context, r, reload) {
            final next = r.items.where((v) => !_past(v)).toList()..sort((a, b) => (a.startsAt ?? '9').compareTo(b.startsAt ?? '9'));
            final past = r.items.where(_past).toList();
            return [
              const Heading('Coming up'),
              if (next.isEmpty) const Empty(icon: Icons.event_outlined, title: 'Nothing booked', text: 'Use Find to book a time at a hospital.'),
              if (next.isNotEmpty) _VisitCard(next.first, reload, first: true),
              for (final v in next.skip(1)) _VisitCard(v, reload),
              if (past.isNotEmpty) const Heading('Earlier'),
              for (final v in past) _VisitCard(v, reload),
            ];
          },
        ),
      );
}

class _VisitCard extends StatelessWidget {
  const _VisitCard(this.visit, this.reload, {this.first = false});

  final Visit visit;
  final Future<void> Function() reload;

  /// The nearest visit is said large, on a dark card.
  final bool first;

  @override
  Widget build(BuildContext context) {
    final (label, tone) = visitStatus(visit.status);
    final text = Theme.of(context).textTheme;
    final what = [visit.hospital, visit.service, visit.doctor].whereType<String>().join(' · ');
    return Panel(
      color: first ? SaloraColors.indigo : null,
      onTap: () async {
        await Navigator.of(context).push(MaterialPageRoute<void>(
            builder: (_) => visit.reference != null
                ? BookingScreen(reference: visit.reference!)
                : Scaffold(appBar: AppBar(title: const Text('Your appointment')), body: ListView(padding: const EdgeInsets.all(16), children: [VisitPanel(visit)]))));
        await reload();
      },
      children: [
        if (first) ...[
          Pill(label, tone),
          const SizedBox(height: 10),
          Text(whenText(visit.startsAt), style: text.titleLarge?.copyWith(color: Colors.white, fontWeight: FontWeight.w700)),
          const SizedBox(height: 4),
          Text(what, style: const TextStyle(color: SaloraColors.onDark)),
          const SizedBox(height: 10),
          Row(children: [
            Flexible(child: Text(visit.mustPay ? 'Pay now' : 'See this visit', style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w700))),
            const Icon(Icons.chevron_right, color: Colors.white),
          ]),
        ] else ...[
          Text(whenText(visit.startsAt), style: text.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
          Text(what),
          const SizedBox(height: 8),
          Pill(label, tone),
        ],
      ],
    );
  }
}

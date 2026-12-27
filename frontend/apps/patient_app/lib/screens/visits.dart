import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:salora_core/theme.dart';

import '../models.dart';
import '../parts.dart';
import '../patient_api.dart';
import '../words.dart';
import 'booking.dart';

class VisitsScreen extends StatelessWidget {
  const VisitsScreen({super.key, required this.onFind});

  final VoidCallback onFind;

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: const Text('Appointments')),
        body: Reading(
          child: LoadView<Records<Visit>>(
            load: context.read<PatientApi>().visits,
            waiting: waiting,
            builder: (context, r, reload) {
              final next = comingUp(r.items);
              final past = r.items.where(isOver).toList();
              return [
                const Heading('Coming up'),
                if (next.isEmpty) Empty(icon: Icons.event_outlined, title: 'Nothing booked', text: 'Find a place, pick a free time, and see here when it is confirmed.', action: FilledButton(onPressed: onFind, child: const Text('Find a place'))),
                for (final (n, v) in next.indexed) VisitCard(v, reload, first: n == 0),
                if (past.isNotEmpty) const Heading('Earlier'),
                for (final v in past) VisitCard(v, reload),
                if (r.items.length >= r.limit) Text('Showing the newest ${r.limit}. Ask the hospital for anything older.'),
              ];
            },
          ),
        ),
      );
}

class VisitCard extends StatelessWidget {
  const VisitCard(this.visit, this.reload, {super.key, this.first = false, this.discreet = false});

  final Visit visit;
  final Future<void> Function() reload;

  /// The nearest visit is said large, on a dark card.
  final bool first;

  /// Says when and where, but not what for: on the page the app opens with, somebody may be looking over a shoulder.
  final bool discreet;

  @override
  Widget build(BuildContext context) {
    final (label, tone) = visitStatus(visit.status);
    final text = Theme.of(context).textTheme;
    final what = [visit.hospital, if (!discreet) ...[visit.service, visit.doctor]].whereType<String>().join(' · ');
    return Panel(
      color: first ? SaloraColors.indigo : null,
      onTap: () async {
        await open<void>(
            context,
            visit.reference != null
                ? BookingScreen(reference: visit.reference!)
                : Scaffold(appBar: AppBar(title: const Text('Your appointment')), body: Reading(child: ListView(padding: const EdgeInsets.all(16), children: [VisitPanel(visit)]))));
        await reload();
      },
      children: first
          ? [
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
            ]
          : [
              Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                if (visit.startsAt != null) ...[DateTile(visit.startsAt!, quiet: isOver(visit)), const SizedBox(width: 12)],
                Expanded(
                  child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    Text(whenText(visit.startsAt), style: text.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
                    Text(what),
                    const SizedBox(height: 8),
                    Pill(label, tone),
                  ]),
                ),
                const Icon(Icons.chevron_right, color: SaloraColors.muted),
              ]),
            ],
    );
  }
}

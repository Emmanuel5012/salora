import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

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
              if (next.isEmpty) const Text('Nothing booked. Use Find to book a time at a hospital.'),
              for (final v in next) _VisitCard(v, reload),
              if (past.isNotEmpty) const Heading('Earlier'),
              for (final v in past) _VisitCard(v, reload),
            ];
          },
        ),
      );
}

class _VisitCard extends StatelessWidget {
  const _VisitCard(this.visit, this.reload);

  final Visit visit;
  final Future<void> Function() reload;

  @override
  Widget build(BuildContext context) {
    final (label, tone) = visitStatus(visit.status);
    return Panel(
      onTap: () async {
        await Navigator.of(context).push(MaterialPageRoute<void>(
            builder: (_) => visit.reference != null
                ? BookingScreen(reference: visit.reference!)
                : Scaffold(appBar: AppBar(title: const Text('Your appointment')), body: ListView(padding: const EdgeInsets.all(16), children: [VisitPanel(visit)]))));
        await reload();
      },
      children: [
        Text(whenText(visit.startsAt), style: Theme.of(context).textTheme.titleMedium),
        Text([visit.hospital, visit.service, visit.doctor].whereType<String>().join(' · ')),
        const SizedBox(height: 8),
        Pill(label, tone),
      ],
    );
  }
}

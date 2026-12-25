import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:salora_core/money.dart';
import 'package:salora_core/theme.dart';

import '../app.dart';
import '../models.dart';
import '../parts.dart';
import '../patient_api.dart';
import '../session.dart';
import 'book.dart';
import 'sign_in.dart';

class FacilityPills extends StatelessWidget {
  const FacilityPills(this.facility, {super.key});

  final Facility facility;

  @override
  Widget build(BuildContext context) => Wrap(spacing: 8, runSpacing: 6, children: [
        if (facility.onlineBooking) const Pill('Book a time here', SaloraColors.teal),
        if (facility.verified) const Pill('Verified', SaloraColors.blue),
        if (facility.emergency) const Pill('Emergency services', SaloraColors.coral),
      ]);
}

class FacilityScreen extends StatelessWidget {
  const FacilityScreen({super.key, required this.slug, required this.name});

  final String slug, name;

  Future<void> _book(BuildContext context, Facility f) async {
    final nav = Navigator.of(context);
    if (!context.read<PatientSession>().signedIn && await nav.push(MaterialPageRoute<bool>(builder: (_) => const SignInScreen(why: 'Sign in or create an account to book.'))) != true) return;
    await nav.push(MaterialPageRoute<void>(builder: (_) => BookScreen(facility: f)));
  }

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: Text(name)),
        body: LoadView<Facility>(
          load: () => context.read<PatientApi>().facility(slug),
          builder: (context, f, _) => [
            Text(f.name, style: Theme.of(context).textTheme.headlineSmall?.copyWith(fontWeight: FontWeight.w700)),
            Text('${sentence(f.type)} · ${f.place}'),
            const SizedBox(height: 8),
            FacilityPills(f),
            const SizedBox(height: 16),
            if (f.onlineBooking)
              FilledButton.icon(icon: const Icon(Icons.event_available), label: const Text('Book a time'), onPressed: () => _book(context, f))
            else
              const Text('This place does not take online bookings yet. Please call them.'),
            if (f.phone != null)
              Padding(padding: const EdgeInsets.only(top: 8), child: OutlinedButton.icon(icon: const Icon(Icons.call_outlined), label: Text('Call ${f.phone}'), onPressed: () => openOutside(Uri(scheme: 'tel', path: f.phone)))),
            if (f.description ?? f.summary case final about?) Padding(padding: const EdgeInsets.only(top: 16), child: Text(about)),
            if (f.address != null) Fact('Address', '${f.address}, ${f.place}'),
            if (f.hours.isNotEmpty) Fact('Opening hours', f.hours.join('\n')),
            if (f.services.isNotEmpty) ...[
              const Heading('Services'),
              for (final s in f.services)
                Panel(children: [
                  Text(s.name, style: Theme.of(context).textTheme.titleSmall),
                  Text(s.onlinePrice != null ? '${formatNaira(s.onlinePrice!)}, paid when you book' : s.priceFrom != null ? 'From ${formatNaira(s.priceFrom!)}. Pay at the hospital' : 'Ask the hospital for the price'),
                ]),
            ],
            if (f.doctors.isNotEmpty) ...[
              const Heading('Doctors'),
              for (final d in f.doctors) ListTile(contentPadding: EdgeInsets.zero, leading: const ToneIcon(Icons.person_outline, SaloraColors.blue), title: Text(d.name), subtitle: d.specialty == null ? null : Text(d.specialty!)),
            ],
          ],
        ),
      );
}

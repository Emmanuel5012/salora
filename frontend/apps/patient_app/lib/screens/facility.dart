import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:salora_core/money.dart';
import 'package:salora_core/theme.dart';

import '../app.dart';
import '../models.dart';
import '../parts.dart';
import '../patient_api.dart';
import '../session.dart';
import '../words.dart';
import 'book.dart';
import 'sign_in.dart';

/// Says which listings the Salora team has checked, and which it has not.
class VerifiedPill extends StatelessWidget {
  const VerifiedPill(this.verified, {super.key});

  final bool verified;

  @override
  Widget build(BuildContext context) => verified ? const Pill('Verified listing', SaloraColors.green, icon: Icons.verified_user_outlined) : const Pill('Not verified yet', SaloraColors.muted, icon: Icons.info_outline);
}

class FacilityPills extends StatelessWidget {
  const FacilityPills(this.facility, {super.key});

  final Facility facility;

  @override
  Widget build(BuildContext context) => Wrap(spacing: 8, runSpacing: 6, children: [
        VerifiedPill(facility.verified),
        if (facility.onlineBooking) const Pill('Book a time here', SaloraColors.info, icon: Icons.event_available),
        if (facility.emergency) const Pill('Emergency services', SaloraColors.amber, icon: Icons.emergency_outlined),
      ]);
}

class DoctorDetails extends StatelessWidget {
  const DoctorDetails(this.d, {super.key});

  final Doctor d;

  @override
  Widget build(BuildContext context) => Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        TitleRow(leading: Initials(d.name.replaceFirst(RegExp(r'^(Dr|Prof|Mr|Mrs|Ms)\.? '), ''), person: true), title: d.name, subtitle: d.specialty),
        if (d.years != null) IconLine(Icons.work_outline, "${d.years} ${d.years == 1 ? "year's" : "years'"} experience"),
        if (d.languages.isNotEmpty) IconLine(Icons.language, 'Speaks ${d.languages.join(', ')}'),
        if (d.bio != null) Padding(padding: const EdgeInsets.only(top: 8), child: Text(d.bio!)),
      ]);
}

class ServiceDetails extends StatelessWidget {
  const ServiceDetails(this.s, {super.key});

  final Service s;

  @override
  Widget build(BuildContext context) {
    final results = turnaround(s.turnaroundHours);
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      Text(s.name, style: Theme.of(context).textTheme.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
      const SizedBox(height: 2),
      Text(
        s.onlinePrice != null ? '${formatNaira(s.onlinePrice!)}, paid when you book' : s.priceFrom != null ? 'From ${formatNaira(s.priceFrom!)}. Pay at the hospital' : 'Ask the hospital for the price',
        style: const TextStyle(color: SaloraColors.brandStrong, fontWeight: FontWeight.w600),
      ),
      if (s.description != null) Padding(padding: const EdgeInsets.only(top: 6), child: Text(s.description!)),
      if (results != null) IconLine(Icons.schedule, results),
      if (s.prepare != null) IconLine(Icons.checklist, 'Before you come: ${s.prepare}'),
    ]);
  }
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
          builder: (context, f, _) {
            final today = hoursToday(f.hours);
            return [
              Panel(children: [
                TitleRow(leading: Initials(f.name), title: f.name, subtitle: '${typeLabel(f.type)} · ${f.place}'),
                const SizedBox(height: 12),
                FacilityPills(f),
                if (f.address != null) IconLine(Icons.location_on_outlined, '${f.address}, ${f.place}'),
                if (today != null) IconLine(Icons.schedule, 'Today: $today'),
                const SizedBox(height: 16),
                if (f.onlineBooking)
                  SizedBox(width: double.infinity, child: FilledButton.icon(icon: const Icon(Icons.event_available), label: const Text('Book a time'), onPressed: () => _book(context, f)))
                else
                  const Text('This place does not take online bookings yet. Please call them.'),
                const SizedBox(height: 8),
                Wrap(spacing: 8, runSpacing: 8, children: [
                  if (f.phone != null) OutlinedButton.icon(icon: const Icon(Icons.call_outlined), label: Text('Call ${f.phone}'), onPressed: () => openOutside(Uri(scheme: 'tel', path: f.phone))),
                  if (f.latitude != null && f.longitude != null)
                    OutlinedButton.icon(icon: const Icon(Icons.directions_outlined), label: const Text('Directions'), onPressed: () => openOutside(Uri.https('www.openstreetmap.org', '/directions', {'to': '${f.latitude},${f.longitude}'}))),
                ]),
              ]),
              if (f.description ?? f.summary case final about?) ...[const Heading('About'), Text(about)],
              if (f.services.isNotEmpty) ...[
                const Heading('Services and tests'),
                for (final s in f.services) Panel(children: [ServiceDetails(s)]),
              ],
              if (f.doctors.isNotEmpty) ...[
                const Heading('Doctors'),
                const Padding(padding: EdgeInsets.only(bottom: 8), child: Text('Listed by the facility, with their agreement.')),
                for (final d in f.doctors) Panel(children: [DoctorDetails(d)]),
              ],
              if (f.hours.isNotEmpty) ...[
                const Heading('Opening hours'),
                Panel(children: [
                  for (final (:day, :hours) in f.hours)
                    Padding(
                      padding: const EdgeInsets.symmetric(vertical: 4),
                      child: Row(children: [
                        Expanded(child: Text(day, style: TextStyle(fontWeight: isToday(day) ? FontWeight.w700 : null))),
                        const SizedBox(width: 12),
                        Flexible(child: Text(hours, textAlign: TextAlign.end, style: TextStyle(fontWeight: isToday(day) ? FontWeight.w700 : null))),
                      ]),
                    ),
                  const SizedBox(height: 4),
                  Text('Given by the facility. Call to confirm.', style: Theme.of(context).textTheme.bodySmall),
                ]),
              ],
              if (f.insurers.isNotEmpty) ...[
                const Heading('Insurance accepted'),
                Panel(children: [for (final i in f.insurers) IconLine(Icons.shield_outlined, i), const SizedBox(height: 8), Text('Ask whether your own plan covers the visit.', style: Theme.of(context).textTheme.bodySmall)]),
              ],
            ];
          },
        ),
      );
}

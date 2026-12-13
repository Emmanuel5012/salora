import 'package:flutter/material.dart';

import '../../offline/offline_manager.dart';
import '../vitals/vitals_form.dart';
import '../vitals/vitals_repository.dart';
import '../vitals/vitals_screen.dart' show stamp;

/// Records vital signs for a patient from the data held on this phone. Nothing goes to the server from here: the reading waits in the outbox.
class OfflineVitalsScreen extends StatelessWidget {
  const OfflineVitalsScreen({super.key, required this.manager, required this.patientId});

  final OfflineManager manager;
  final String patientId;

  @override
  Widget build(BuildContext context) {
    return ListenableBuilder(
      listenable: manager,
      builder: (context, _) {
        final p = manager.data.patients[patientId];
        if (manager.state != OfflineState.ready || p == null) {
          return Scaffold(appBar: AppBar(title: const Text('Vitals')), body: const Padding(padding: EdgeInsets.all(16), child: Text('Locked, or this patient is no longer available on the phone. Go back and unlock.')));
        }
        final encounters = manager.data.openEncountersFor(patientId);
        final encounter = encounters.isEmpty ? null : encounters.first;     // newest open visit
        final mine = manager.data.outbox.where((o) => o.patientId == patientId).toList().reversed.toList();
        final recent = manager.data.vitals.values.where((v) => v['patient_id'] == patientId && v['entered_in_error'] != true).toList()..sort((a, b) => '${b['recorded_at']}'.compareTo('${a['recorded_at']}'));
        return Scaffold(
          appBar: AppBar(title: Text('${p['first_name']} ${p['last_name']}')),
          body: ListView(
            padding: const EdgeInsets.all(16),
            children: [
              // The identity is repeated on the form itself: the right patient matters more than anything else on this screen.
              Card(child: Padding(padding: const EdgeInsets.all(12), child: Text('${p['first_name']} ${p['last_name']}\n${p['mrn']} · born ${p['date_of_birth'] ?? '?'} · ${p['sex'] ?? ''}', style: Theme.of(context).textTheme.titleMedium))),
              Card(color: Theme.of(context).colorScheme.secondaryContainer, child: const Padding(padding: EdgeInsets.all(12), child: Text('Offline: readings are saved on this phone and sent when you are online.'))),
              const SizedBox(height: 12),
              if (((p['allergies'] as List?) ?? const []).isNotEmpty)
                Card(color: Theme.of(context).colorScheme.errorContainer, child: Padding(padding: const EdgeInsets.all(12), child: Text('Allergies: ${(p['allergies'] as List).map((a) => '${a['allergen']} (${a['severity']})').join(', ')}'))),
              if (encounter == null)
                const Padding(
                  padding: EdgeInsets.symmetric(vertical: 12),
                  child: Text('This patient has no open visit on the phone, so a reading has nowhere to go. Ask for a visit to be opened, then sync.'),
                )
              else ...[
                Text('Goes to the visit started ${encounter['started_at'] ?? ''}${encounters.length > 1 ? ' (the newest of ${encounters.length} open visits)' : ''}.', style: const TextStyle(fontSize: 12)),
                const SizedBox(height: 8),
                VitalsForm(
                  successMessage: 'Saved on this phone. It will be sent when you are online.',
                  onSubmit: (values, notes) => manager.recordVital(patientId: patientId, encounterId: encounter['id'] as String, values: values, notes: notes),
                ),
              ],
              if (mine.isNotEmpty) ...[
                const SizedBox(height: 20),
                Text('Saved on this phone', style: Theme.of(context).textTheme.titleMedium),
                for (final o in mine)
                  ListTile(
                    dense: true,
                    contentPadding: EdgeInsets.zero,
                    leading: Icon(o.status == 'pending' ? Icons.schedule : Icons.warning_amber_rounded),
                    title: Text(summaryOf(o.payload)),
                    subtitle: Text('${stamp(o.createdAt.toLocal())}${o.status == 'pending' ? ' · waiting to be sent' : ' · needs attention (see Outbox)'}'),
                  ),
              ],
              if (recent.isNotEmpty) ...[
                const SizedBox(height: 20),
                Text('Recent readings (as of the last sync)', style: Theme.of(context).textTheme.titleMedium),
                for (final v in recent.take(5)) ListTile(dense: true, contentPadding: EdgeInsets.zero, title: Text(summaryOf(v)), subtitle: Text('${v['recorded_at'] ?? ''}')),
              ],
            ],
          ),
        );
      },
    );
  }
}

String summaryOf(Map<String, dynamic> v) {
  final r = VitalReading(null, {for (final f in VitalField.all) if (v[f.key] != null) f.key: v[f.key]}, null).summary;
  final notes = v['notes'];
  final base = r.isEmpty ? '(no values)' : r;
  return notes is String && notes.isNotEmpty ? '$base · "$notes"' : base;
}
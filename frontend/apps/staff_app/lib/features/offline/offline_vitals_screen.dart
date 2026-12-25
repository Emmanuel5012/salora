import 'package:flutter/material.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../offline/offline_manager.dart';
import '../vitals/vitals_form.dart';
import '../vitals/vitals_repository.dart';
import '../vitals/vitals_screen.dart' show stamp;

String _when(Object? iso) {
  final at = DateTime.tryParse('${iso ?? ''}');
  return at == null ? '${iso ?? ''}' : stamp(at.toLocal());
}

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
          return Scaffold(appBar: AppBar(title: const Text('Vitals')), body: const ScreenList(children: [Empty(icon: Icons.lock_outline, title: 'Locked, or this patient is no longer available on the phone. Go back and unlock.')]));
        }
        final encounters = manager.data.openEncountersFor(patientId);
        final encounter = encounters.isEmpty ? null : encounters.first;     // newest open visit
        final mine = manager.data.outbox.where((o) => o.patientId == patientId).toList().reversed.toList();
        final recent = manager.data.vitals.values.where((v) => v['patient_id'] == patientId && v['entered_in_error'] != true).toList()..sort((a, b) => '${b['recorded_at']}'.compareTo('${a['recorded_at']}'));
        return Scaffold(
          appBar: AppBar(title: const Text('Vital signs')),
          body: ScreenList(
            children: [
              // The identity is repeated on the form itself: the right patient matters more than anything else on this screen.
              PatientHeader(name: '${p['first_name']} ${p['last_name']}', lines: ['${p['mrn']} · born ${p['date_of_birth'] ?? '?'} · ${p['sex'] ?? ''}']),
              if (((p['allergies'] as List?) ?? const []).isNotEmpty)
                Notice('Allergies: ${(p['allergies'] as List).map((a) => '${a['allergen']} (${a['severity']})').join(', ')}', icon: Icons.warning_amber_rounded, tone: SaloraColors.red),
              const Notice('Offline: readings are saved on this phone and sent when you are online.', icon: Icons.cloud_off_outlined, tone: SaloraColors.amber),
              if (encounter == null)
                const Empty(icon: Icons.meeting_room_outlined, title: 'No open visit', text: 'This patient has no open visit on the phone, so a reading has nowhere to go. Ask for a visit to be opened, then sync.')
              else ...[
                Text('Goes to the visit started ${_when(encounter['started_at'])}${encounters.length > 1 ? ' (the newest of ${encounters.length} open visits)' : ''}.', style: const TextStyle(fontSize: 12)),
                const SizedBox(height: 8),
                VitalsForm(
                  successMessage: 'Saved on this phone. It will be sent when you are online.',
                  onSubmit: (values, notes) => manager.recordVital(patientId: patientId, encounterId: encounter['id'] as String, values: values, notes: notes),
                ),
              ],
              if (mine.isNotEmpty) ...[
                const Heading('Saved on this phone'),
                for (final o in mine)
                  RowCard(
                    leading: ToneIcon(o.status == 'pending' ? Icons.schedule : Icons.warning_amber_rounded, o.status == 'pending' ? SaloraColors.amber : SaloraColors.red),
                    title: summaryOf(o.payload),
                    text: '${stamp(o.createdAt.toLocal())}${o.status == 'pending' ? ' · waiting to be sent' : ' · needs attention (see Outbox)'}',
                  ),
              ],
              if (recent.isNotEmpty) ...[
                const Heading('Recent readings (as of the last sync)'),
                for (final v in recent.take(5)) RowCard(title: summaryOf(v), text: '${v['recorded_at'] ?? ''}'),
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
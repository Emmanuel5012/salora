import 'package:flutter/material.dart';

import '../../offline/offline_manager.dart';
import '../../offline/offline_models.dart';
import '../vitals/vitals_screen.dart' show stamp;
import 'offline_vitals_screen.dart' show summaryOf;

/// Everything this phone has saved and the server has not yet accepted, with the reason when it was not.
class OutboxScreen extends StatelessWidget {
  const OutboxScreen({super.key, required this.manager});

  final OfflineManager manager;

  static String explain(String? reason) => switch (reason) {
        'encounter_closed' => 'The visit was closed before this reading reached the server, so it was not added. Enter it again if it still matters.',
        'device_offline_too_long' => 'This phone was offline for too long, so the reading was held for review instead of being added automatically.',
        'validation_failed' => 'The server refused these values. Check them and enter the reading again.',
        'forbidden' => 'You are not allowed to record this.',
        'not_found' => 'The patient or visit no longer exists on the server.',
        'outside_device_scope' => 'This phone is not set up for that facility.',
        'possible_duplicate' => 'This looks like a patient who may already be registered, so nothing was created. Ask a colleague to search for them online and register only if they are really new.',
        'invalid_state' => 'The appointment could not be checked in (it may already be checked in or cancelled).',
        'queue_facility_mismatch' => 'That queue is not at the appointment\'s facility.',
        'http_422' => 'The server refused it, for example because the queue is closed or the appointment is not today.',
        null => '',
        _ => 'The server did not accept it ($reason).',
      };

  /// One line saying what the item is, by kind.
  static String describe(OutboxItem o, OfflineManager manager) {
    final who = o.patientName ?? 'Patient';
    return switch (o.type) {
      'patient.register' => 'Register $who (born ${o.payload['date_of_birth']})',
      'appointment.check_in' => 'Check in $who${manager.data.queues['${o.payload['queue_id']}'] == null ? '' : ' to ${manager.data.queues['${o.payload['queue_id']}']!['name']}'}',
      _ => '$who: ${summaryOf(o.payload)}',
    };
  }

  @override
  Widget build(BuildContext context) {
    return ListenableBuilder(
      listenable: manager,
      builder: (context, _) {
        if (manager.state != OfflineState.ready) {
          // Locked: the in-memory list is empty, which must NOT read as "nothing is waiting".
          return Scaffold(appBar: AppBar(title: const Text('Outbox')), body: const Padding(padding: EdgeInsets.all(16), child: Text('Locked. Go back and unlock to see what is waiting.')));
        }
        final items = manager.data.outbox.reversed.toList();
        return Scaffold(
          appBar: AppBar(title: const Text('Outbox')),
          body: items.isEmpty
              ? const Center(child: Text('Nothing is waiting.'))
              : ListView(
                  children: [
                    for (final o in items)
                      Card(
                        margin: const EdgeInsets.symmetric(horizontal: 12, vertical: 4),
                        color: o.status == 'pending' ? null : Theme.of(context).colorScheme.errorContainer,
                        child: ListTile(
                          leading: Icon(o.status == 'pending' ? Icons.schedule : Icons.warning_amber_rounded),
                          title: Text(describe(o, manager)),
                          subtitle: Text(o.status == 'pending' ? 'Waiting to be sent · ${stamp(o.createdAt.toLocal())}' : '${explain(o.reason)}\nRecorded ${stamp(o.createdAt.toLocal())}'),
                          isThreeLine: o.status != 'pending',
                          trailing: o.status == 'pending' ? null : TextButton(onPressed: () => _dismiss(context, o.id), child: const Text('Done')),
                        ),
                      ),
                  ],
                ),
        );
      },
    );
  }

  Future<void> _dismiss(BuildContext context, String id) async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (_) => AlertDialog(
        title: const Text('Remove from the list?'),
        content: const Text('Only do this once the reading has been entered again or you are sure it is not needed. It cannot be brought back.'),
        actions: [TextButton(onPressed: () => Navigator.pop(context, false), child: const Text('Keep')), FilledButton(onPressed: () => Navigator.pop(context, true), child: const Text('Remove'))],
      ),
    );
    if (ok == true) await manager.dismissOutboxItem(id);
  }
}

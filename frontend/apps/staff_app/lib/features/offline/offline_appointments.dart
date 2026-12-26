import 'package:flutter/material.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../../offline/offline_manager.dart';

/// Today's appointments held on the phone, with "Check in" where the person may do it. A check-in made offline waits in the outbox; the
/// server gives the queue ticket when it accepts it.
class OfflineAppointments extends StatelessWidget {
  const OfflineAppointments({super.key, required this.manager});

  final OfflineManager manager;

  static String time(String? iso) {
    final t = DateTime.tryParse(iso ?? '')?.toLocal();
    return t == null ? '' : '${t.hour.toString().padLeft(2, '0')}:${t.minute.toString().padLeft(2, '0')}';
  }

  static String statusText(String status) => switch (status) {
        'requested' => 'Not confirmed',
        'confirmed' => 'Booked',
        'checked_in' => 'Arrived',
        'in_progress' => 'With the clinician',
        'completed' => 'Done',
        'cancelled' => 'Cancelled',
        'no_show' => 'Did not come',
        _ => status,
      };

  @override
  Widget build(BuildContext context) {
    final appts = manager.data.appointments.values.where((a) => a['status'] != 'cancelled').toList()..sort((a, b) => '${a['starts_at']}'.compareTo('${b['starts_at']}'));
    if (appts.isEmpty) return const SizedBox.shrink();
    final mayCheckIn = manager.session.can('queues.manage');
    final waiting = {for (final o in manager.data.outbox) if (o.type == 'appointment.check_in' && o.status == 'pending') '${o.payload['appointment_id']}'};
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Heading('Appointments (${appts.length})'),
        for (final a in appts)
          Builder(builder: (context) {
            final p = manager.data.patients['${a['patient_id']}'];
            final id = '${a['id']}';
            final queues = manager.data.queues.values.where((q) => q['facility_id'] == a['facility_id']).toList();
            final canCheckIn = mayCheckIn && a['status'] == 'confirmed' && !waiting.contains(id) && queues.isNotEmpty;
            return RowCard(
              leading: const ToneIcon(Icons.event_available_outlined, SaloraColors.info),
              title: p == null ? 'Patient' : '${p['first_name']} ${p['last_name']}',
              text: '${time(a['starts_at'] as String?)} · ${statusText('${a['status']}')}${p?['mrn'] == null ? '' : ' · ${p!['mrn']}'}',
              pills: [if (waiting.contains(id)) const Pill('Check-in waiting to be sent', SaloraColors.amber, icon: Icons.schedule)],
              actions: [if (canCheckIn) FilledButton.tonal(onPressed: () => _checkIn(context, a, queues), child: const Text('Check in'))],
            );
          }),
      ],
    );
  }

  Future<void> _checkIn(BuildContext context, Map<String, dynamic> appt, List<Map<String, dynamic>> queues) async {
    final p = manager.data.patients['${appt['patient_id']}'];
    final choice = await showDialog<(String, String)>(context: context, builder: (_) => _CheckInDialog(name: p == null ? 'this patient' : '${p['first_name']} ${p['last_name']}', queues: queues));
    if (choice == null || !context.mounted) return;
    try {
      await manager.checkIn(appointmentId: '${appt['id']}', queueId: choice.$1, priority: choice.$2);
      if (context.mounted) ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text('Saved on this phone. The queue ticket is given when it is sent.')));
    } catch (e) {
      if (context.mounted) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(e is StateError ? e.message : friendlyError(e))));
    }
  }
}

class _CheckInDialog extends StatefulWidget {
  const _CheckInDialog({required this.name, required this.queues});

  final String name;
  final List<Map<String, dynamic>> queues;

  @override
  State<_CheckInDialog> createState() => _CheckInDialogState();
}

class _CheckInDialogState extends State<_CheckInDialog> {
  late String _queue = '${widget.queues.first['id']}';
  String _priority = 'normal';

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      scrollable: true,
      title: Text('Check in ${widget.name}'),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          DropdownButtonFormField<String>(
            isExpanded: true,
            value: _queue,
            decoration: const InputDecoration(labelText: 'Queue'),
            items: [for (final q in widget.queues) DropdownMenuItem(value: '${q['id']}', child: Text('${q['name']}'))],
            onChanged: (v) => setState(() => _queue = v ?? _queue),
          ),
          const SizedBox(height: 12),
          DropdownButtonFormField<String>(
            isExpanded: true,
            value: _priority,
            decoration: const InputDecoration(labelText: 'Priority'),
            items: const [DropdownMenuItem(value: 'normal', child: Text('Normal')), DropdownMenuItem(value: 'urgent', child: Text('Urgent')), DropdownMenuItem(value: 'emergency', child: Text('Emergency'))],
            onChanged: (v) => setState(() => _priority = v ?? _priority),
          ),
        ],
      ),
      actions: [TextButton(onPressed: () => Navigator.pop(context), child: const Text('Cancel')), FilledButton(onPressed: () => Navigator.pop(context, (_queue, _priority)), child: const Text('Check in'))],
    );
  }
}

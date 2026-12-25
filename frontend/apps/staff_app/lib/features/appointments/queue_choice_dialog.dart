import 'package:flutter/material.dart';

/// Asks which queue and how urgent, for a check-in. Returns (queueId, priority), or null when cancelled.
class QueueChoiceDialog extends StatefulWidget {
  const QueueChoiceDialog({super.key, required this.name, required this.queues});

  final String name;
  final List<({String id, String name})> queues;

  @override
  State<QueueChoiceDialog> createState() => _QueueChoiceDialogState();
}

class _QueueChoiceDialogState extends State<QueueChoiceDialog> {
  late String _queue = widget.queues.first.id;
  String _priority = 'normal';

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      scrollable: true,
      title: Text('Check in ${widget.name}'),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          DropdownButtonFormField<String>(
            isExpanded: true,
            value: _queue,
            decoration: const InputDecoration(labelText: 'Queue'),
            items: [for (final q in widget.queues) DropdownMenuItem(value: q.id, child: Text(q.name))],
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

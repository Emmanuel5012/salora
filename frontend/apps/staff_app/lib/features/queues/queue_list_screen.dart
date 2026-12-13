import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/session.dart';
import '../../core/ui.dart';
import 'queue_board_screen.dart';
import 'queue_repository.dart';

class QueueListScreen extends StatefulWidget {
  const QueueListScreen({super.key, this.repository});

  final QueueRepository? repository;

  @override
  State<QueueListScreen> createState() => _QueueListScreenState();
}

class _QueueListScreenState extends State<QueueListScreen> {
  List<QueueInfo>? _queues;
  String? _error;

  QueueRepository get _repo => widget.repository ?? QueueRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    setState(() => _error = null);
    try {
      final q = await _repo.queues();
      if (mounted) setState(() => _queues = q);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Queues')),
      body: RefreshIndicator(
        onRefresh: _load,
        child: ListView(
          children: [
            if (_error != null) Padding(padding: const EdgeInsets.all(12), child: ErrorBanner(_error!)),
            if (_queues == null && _error == null) const Padding(padding: EdgeInsets.all(24), child: Center(child: CircularProgressIndicator())),
            if (_queues != null && _queues!.isEmpty) const Padding(padding: EdgeInsets.all(24), child: Center(child: Text('No queues at your facilities yet.'))),
            for (final q in _queues ?? const <QueueInfo>[])
              ListTile(
                leading: const Icon(Icons.format_list_numbered),
                title: Text(q.name),
                subtitle: Text(q.status == 'open' ? 'Open' : q.status),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => QueueBoardScreen(queue: q, repository: widget.repository))),
              ),
          ],
        ),
      ),
    );
  }
}

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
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
      body: ScreenList(
        wide: true,
        onRefresh: _load,
        children: [
          if (_error != null) ErrorBanner(_error!),
          if (_queues == null && _error == null) const Placeholders(),
          if (_queues != null && _queues!.isEmpty) const Empty(icon: Icons.format_list_numbered, title: 'No queues at your facilities yet.'),
          Rows(titleHead: 'Queue', stateHead: 'State', children: [
            for (final q in _queues ?? const <QueueInfo>[])
              RowCard(
                leading: const ToneIcon(Icons.format_list_numbered, SaloraColors.accent),
                title: q.name,
                pills: [q.status == 'open' ? const Pill('Open', SaloraColors.green, icon: Icons.check) : Pill(q.status, SaloraColors.muted)],
                onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => QueueBoardScreen(queue: q, repository: widget.repository))),
              ),
          ]),
        ],
      ),
    );
  }
}

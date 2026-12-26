import 'package:flutter/material.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../vitals/vitals_screen.dart' show stamp;
import 'work_alerts.dart';

/// The person's own messages, in a panel at the right of the page. Closes with the kind of the message that was opened, so the workspace can go there.
Future<String?> showNotices(BuildContext context, WorkAlerts alerts) => showGeneralDialog<String>(
      context: context,
      barrierDismissible: true,
      barrierLabel: 'Close notifications',
      barrierColor: const Color(0x66171527),
      transitionDuration: SaloraMotion.of(context, SaloraMotion.steady),
      transitionBuilder: (context, a, _, child) => SlideTransition(position: Tween(begin: const Offset(0.25, 0), end: Offset.zero).animate(CurvedAnimation(parent: a, curve: Curves.easeOutCubic)), child: FadeTransition(opacity: a, child: child)),
      pageBuilder: (context, _, __) => Align(alignment: Alignment.centerRight, child: SizedBox(width: 420, child: _NoticePanel(alerts))),
    );

class _NoticePanel extends StatefulWidget {
  const _NoticePanel(this.alerts);

  final WorkAlerts alerts;

  @override
  State<_NoticePanel> createState() => _NoticePanelState();
}

class _NoticePanelState extends State<_NoticePanel> with Busy {
  List<StaffNotice>? _items;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final list = await widget.alerts.notices();
      if (mounted) setState(() => _items = list);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  @override
  Widget build(BuildContext context) {
    final style = Theme.of(context).textTheme;
    final items = _items;
    return Material(
      color: Colors.white,
      child: SafeArea(
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(24, 16, 12, 8),
            child: Row(children: [
              Expanded(child: Semantics(header: true, child: Text('Notifications', style: style.titleLarge?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)))),
              IconButton(tooltip: 'Close', autofocus: true, icon: const Icon(Icons.close), onPressed: () => Navigator.pop(context)),
            ]),
          ),
          Expanded(
            child: ListView(padding: const EdgeInsets.fromLTRB(16, 8, 16, 24), children: [
              problemBanner(),
              if (_error != null) ErrorBanner(_error!),
              if (items == null && _error == null) const Placeholders(),
              if (items != null && items.isEmpty) const Empty(icon: Icons.notifications_none, title: 'Nothing new.', text: 'Messages about your work appear here.'),
              if (items != null && items.any((n) => !n.read))
                Align(
                  alignment: Alignment.centerRight,
                  child: TextButton(
                    onPressed: busy
                        ? null
                        : () => run(() async {
                              await widget.alerts.markAllRead();
                              await _load();
                            }),
                    child: const Text('Mark all as read'),
                  ),
                ),
              for (final n in items ?? const <StaffNotice>[])
                Panel(
                  onTap: () async {
                    if (!n.read) await run(() => widget.alerts.markRead(n.id));
                    if (context.mounted) Navigator.pop(context, n.kind);
                  },
                  children: [
                    if (!n.read) const Padding(padding: EdgeInsets.only(bottom: 6), child: Pill('New', SaloraColors.brandStrong)),
                    Text(n.title, style: style.titleSmall?.copyWith(color: SaloraColors.ink, fontWeight: n.read ? FontWeight.w500 : FontWeight.w700)),
                    if (n.body.isNotEmpty) Text(n.body),
                    if (n.at != null) Padding(padding: const EdgeInsets.only(top: 4), child: Text(stamp(n.at!), style: style.bodySmall?.copyWith(color: SaloraColors.muted))),
                  ],
                ),
            ]),
          ),
        ]),
      ),
    );
  }
}

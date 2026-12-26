import 'dart:async';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../app.dart' show OfflineScope;
import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../l10n/tr.dart';
import '../../offline/offline_manager.dart';
import '../offline/offline_screen.dart';
import 'places.dart';

/// Offline mode serves vital signs (nurses, doctors), registration and check-in (front desk). The device must be allowed to hold patients.
bool mayWorkOffline(Session session) => session.can('patients.view') && (session.can('vitals.record') || session.can('patients.register') || session.can('queues.manage'));

class HomeScreen extends StatelessWidget {
  const HomeScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    final m = session.current!;
    final offline = OfflineScope.of(context);
    final words = tr(context);
    final groups = [
      for (final (title, places) in placesFor(session, words))
        (title, <Widget>[if (title == words.sectionPhones && offline != null && mayWorkOffline(session)) _OfflineTile(offline), for (final p in places) _Tile(p.icon, p.tone, p.title, p.hint, p.open)]),
    ];
    return Scaffold(
      appBar: AppBar(
        title: Text(m.organizationName),
        actions: [
          if (session.memberships.length > 1) IconButton(tooltip: words.switchOrganization, icon: const Icon(Icons.swap_horiz), onPressed: () => confirmLosingOfflineData(context, 'Switching organization', session.switchOrganization)),
          IconButton(tooltip: words.signOut, icon: const Icon(Icons.logout), onPressed: () => confirmLosingOfflineData(context, 'Signing out', session.logout)),
        ],
      ),
      body: ScreenList(children: [
        ColorBand(title: words.homeHello(session.userName ?? ''), subtitle: m.roles.join(' · ')),
        for (final (title, tiles) in groups)
          if (tiles.isNotEmpty) ...[Heading(title), _Tiles(tiles)],
        if (groups.every((g) => g.$2.isEmpty)) Padding(padding: const EdgeInsets.only(top: 16), child: Empty(icon: Icons.hourglass_empty, title: words.noScreens)),
      ]),
    );
  }
}

/// Entries two across, three on a tablet, and one under the other when the text is enlarged.
class _Tiles extends StatelessWidget {
  const _Tiles(this.tiles);

  final List<Widget> tiles;

  @override
  Widget build(BuildContext context) => LayoutBuilder(builder: (context, box) {
        final across = largeText(context) || box.maxWidth < 280 ? 1 : box.maxWidth > 620 ? 3 : 2;
        return Column(children: [
          for (var i = 0; i < tiles.length; i += across)
            Padding(
              padding: const EdgeInsets.only(bottom: 12),
              child: IntrinsicHeight(
                child: Row(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                  for (var j = i; j < i + across; j++) ...[if (j > i) const SizedBox(width: 12), Expanded(child: j < tiles.length ? tiles[j] : const SizedBox())],
                ]),
              ),
            ),
        ]);
      });
}

class _Tile extends StatelessWidget {
  const _Tile(this.icon, this.tone, this.title, this.hint, this.open, {this.alert = false});

  final IconData icon;
  final Color tone;
  final String title, hint;
  final Widget Function() open;

  /// The hint says something needs doing.
  final bool alert;

  @override
  Widget build(BuildContext context) {
    final style = Theme.of(context).textTheme;
    return Card(
      margin: EdgeInsets.zero,
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => open())),
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            ToneIcon(icon, tone),
            const SizedBox(height: 12),
            Text(title, style: style.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
            const SizedBox(height: 2),
            Text(hint, style: style.bodySmall?.copyWith(color: alert ? SaloraColors.red : SaloraColors.muted, fontWeight: alert ? FontWeight.w700 : null)),
          ]),
        ),
      ),
    );
  }
}

/// Says how much is still on this phone. Only builds that support offline mode have it (the web build and most tests do not).
class _OfflineTile extends StatelessWidget {
  const _OfflineTile(this.manager);

  final OfflineManager manager;

  @override
  Widget build(BuildContext context) => ListenableBuilder(
        listenable: manager,
        builder: (context, _) => _Tile(
          Icons.cloud_off_outlined,
          SaloraColors.amber,
          'Offline mode',
          manager.state == OfflineState.ready ? '${manager.unsentCount} waiting to be sent${manager.needsAttentionCount > 0 ? ' · ${manager.needsAttentionCount} need attention' : ''}' : 'Vital signs, registration and check-in without a connection',
          () => OfflineScreen(manager: manager),
          alert: manager.state == OfflineState.ready && manager.needsAttentionCount > 0,
        ),
      );
}

/// Signing out (or changing organization) erases the offline data on this phone. If readings are still waiting to be accepted by the server
/// they would be lost, so say so first.
Future<void> confirmLosingOfflineData(BuildContext context, String what, FutureOr<void> Function() proceed) async {
  final manager = OfflineScope.of(context);
  final waiting = manager?.outboxTotal ?? 0;
  if (waiting == 0) {
    await proceed();
    return;
  }
  final ok = await showDialog<bool>(
    context: context,
    builder: (context) => AlertDialog(
      title: Text('$what will erase $waiting reading(s)'),
      content: const Text('Readings saved offline have not all been accepted by the server yet. Connect and sync first if you can. If you continue, they are lost for good.'),
      actions: [TextButton(onPressed: () => Navigator.pop(context, false), child: const Text('Cancel')), FilledButton(onPressed: () => Navigator.pop(context, true), child: const Text('Continue anyway'))],
    ),
  );
  if (ok == true) await proceed();
}

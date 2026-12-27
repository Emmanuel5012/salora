import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';

import '../../app.dart' show OfflineScope;
import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../l10n/tr.dart';
import '../offline/offline_screen.dart';
import '../patients/patient_detail_screen.dart';
import '../patients/patient_repository.dart';
import 'dashboard.dart';
import 'home_screen.dart';
import 'notice_panel.dart';
import 'patient_finder.dart';
import 'places.dart';
import 'work_alerts.dart';

/// The app on a computer: a menu at the left, a bar along the top, and the chosen screen beside them. In a narrow window the menu and the bar go away
/// and it looks like the phone app, without losing the open screen or anything typed into it.
class Workspace extends StatefulWidget {
  const Workspace({super.key, this.alertsEvery = const Duration(minutes: 1)});

  /// From this width there is room for the menu.
  static const from = 1024.0;

  /// Tests turn the repeated question off.
  final Duration? alertsEvery;

  static WorkspaceState? of(BuildContext context) => context.findAncestorStateOfType<WorkspaceState>();

  @override
  State<Workspace> createState() => WorkspaceState();
}

class WorkspaceState extends State<Workspace> {
  final _nav = GlobalKey<NavigatorState>();
  final _asks = <Future<bool> Function()>[];
  final _find = FocusNode(debugLabel: 'Find a patient');
  final _backHome = ValueNotifier(0);
  late final _trail = _Trail(_moved);
  late final _alerts = WorkAlerts(context.read<Session>(), every: widget.alertsEvery)..start();
  bool? _slim;
  int _depth = 0;

  @override
  void initState() {
    super.initState();
    HardwareKeyboard.instance.addHandler(_key);
  }

  /// Ctrl K (or Cmd K) goes to the search from anywhere, whatever is selected, but not while a dialog waits for an answer.
  bool _key(KeyEvent e) {
    final keys = HardwareKeyboard.instance;
    if (e is! KeyDownEvent || e.logicalKey != LogicalKeyboardKey.keyK || !(keys.isControlPressed || keys.isMetaPressed)) return false;
    if (!mounted || MediaQuery.sizeOf(context).width < Workspace.from || !(ModalRoute.of(context)?.isCurrent ?? true)) return false;
    _find.requestFocus();
    return true;
  }

  @override
  void dispose() {
    HardwareKeyboard.instance.removeHandler(_key);
    _alerts.dispose();
    _find.dispose();
    _backHome.dispose();
    super.dispose();
  }

  void _moved() => WidgetsBinding.instance.addPostFrameCallback((_) {
        if (!mounted) return;
        final depth = _trail.routes.length;
        if (depth == 1 && _depth > 1) _backHome.value++;           // back on the dashboard: its numbers may be old
        if (depth != _depth) _alerts.refresh();
        setState(() => _depth = depth);
      });

  Future<bool> _mayLeave() async {
    for (final ask in List.of(_asks)) {
      if (!await ask()) return false;
    }
    return mounted;
  }

  /// Opens a part of the menu by its id ('home' for the dashboard).
  Future<void> go(String id) async {
    if (!await _mayLeave()) return;
    if (!mounted) return;
    if (id == 'home') return _nav.currentState!.popUntil((r) => r.isFirst);
    final session = context.read<Session>();
    for (final (_, places) in placesFor(session, tr(context))) {
      for (final p in places) {
        if (p.id == id) return _open(id, p.open);
      }
    }
  }

  Future<void> openPatient(PatientSummary p) async {
    if (await _mayLeave()) _open('patients', () => PatientDetailScreen(patient: p));
  }

  void _open(String id, Widget Function() screen) => _nav.currentState!.pushAndRemoveUntil(MaterialPageRoute<void>(settings: RouteSettings(name: id), builder: (_) => screen()), (r) => r.isFirst);

  Future<void> _notices() async {
    final kind = await showNotices(context, _alerts);
    if (kind == 'critical_result' && mounted) await go('critical');
    if (const ['booking_new', 'booking_cancelled'].contains(kind) && mounted) await go('appointments');
    if (const ['imaging_request', 'imaging_report'].contains(kind) && mounted) await go('radiology');
    if (kind == 'emergency_red' && mounted) await go('emergency');
    if (kind == 'operation' && mounted) await go('theatre');
    if (kind == 'leave_request' && mounted) await go('staff');
    if (const ['shift', 'leave_decided', 'appraisal'].contains(kind) && mounted) await go('mywork');
  }

  Future<void> _leave(String what, FutureOr<void> Function() proceed) async {
    if (await _mayLeave() && mounted) await confirmLosingOfflineData(context, what, proceed);
  }

  @override
  Widget build(BuildContext context) {
    final width = MediaQuery.sizeOf(context).width;
    final desk = width >= Workspace.from;
    final base = Theme.of(context);
    final page = LeaveGuards(
      asks: _asks,
      child: Desk(
        on: desk,
        child: Theme(
          data: !desk
              ? base
              : base.copyWith(
                  visualDensity: const VisualDensity(horizontal: -1, vertical: -1),
                  appBarTheme: base.appBarTheme.copyWith(toolbarHeight: 72, titleSpacing: ScreenList.deskEdge, centerTitle: false, titleTextStyle: base.appBarTheme.titleTextStyle?.copyWith(fontSize: 24)),
                  pageTransitionsTheme: PageTransitionsTheme(builders: {for (final p in TargetPlatform.values) p: const FadePages()}),
                ),
          child: NavigatorPopHandler(
            onPop: () => _nav.currentState?.maybePop(),
            child: Navigator(
              key: _nav,
              observers: [_trail],
              onGenerateRoute: (s) => MaterialPageRoute<void>(settings: s, builder: (context) => Desk.of(context) ? Dashboard(again: _backHome) : const HomeScreen()),
            ),
          ),
        ),
      ),
    );
    if (!desk) return page;
    final session = context.watch<Session>();
    final slim = _slim ?? width < 1240;
    return Material(
      color: SaloraColors.page,
      child: Row(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        _Menu(here: _trail.here, slim: slim, onSlim: () => setState(() => _slim = !slim), go: go),
        Expanded(
          child: Column(children: [
            _Bar(alerts: _alerts, find: _find, session: session, onPatient: openPatient, onCritical: () => go('critical'), onNotices: _notices, onLeave: _leave),
            // A page hides whatever was drawn before it from screen readers. In a container of its own that is only the page behind it, not the menu.
            Expanded(child: Semantics(container: true, explicitChildNodes: true, child: page)),
          ]),
        ),
      ]),
    );
  }
}

/// Which screens are open, so the menu can mark where the person is.
class _Trail extends NavigatorObserver {
  _Trail(this._changed);

  final VoidCallback _changed;
  final routes = <Route<dynamic>>[];

  String get here => routes.map((r) => r.settings.name).firstWhere((n) => n != null && n != '/', orElse: () => null) ?? 'home';

  @override
  void didPush(Route<dynamic> route, Route<dynamic>? previousRoute) {
    routes.add(route);
    _changed();
  }

  @override
  void didPop(Route<dynamic> route, Route<dynamic>? previousRoute) => _gone(route);

  @override
  void didRemove(Route<dynamic> route, Route<dynamic>? previousRoute) => _gone(route);

  @override
  void didReplace({Route<dynamic>? newRoute, Route<dynamic>? oldRoute}) {
    final i = oldRoute == null ? -1 : routes.indexOf(oldRoute);
    if (newRoute != null) i < 0 ? routes.add(newRoute) : routes[i] = newRoute;
    _changed();
  }

  void _gone(Route<dynamic> route) {
    routes.remove(route);
    _changed();
  }
}

class _Menu extends StatelessWidget {
  const _Menu({required this.here, required this.slim, required this.onSlim, required this.go});

  final String here;
  final bool slim;
  final VoidCallback onSlim;
  final ValueChanged<String> go;

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    final words = tr(context);
    final style = Theme.of(context).textTheme;
    final offline = OfflineScope.of(context);
    return Semantics(
      container: true,
      label: 'Menu',
      explicitChildNodes: true,
      child: Container(
        width: slim ? 80 : 264,
        decoration: const BoxDecoration(color: Colors.white, border: Border(right: BorderSide(color: SaloraColors.line))),
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          SizedBox(
            height: _Bar.height,
            child: Padding(
              padding: EdgeInsets.symmetric(horizontal: slim ? 19 : 18),
              child: Row(children: [
                ExcludeSemantics(child: Container(width: 40, height: 40, decoration: BoxDecoration(gradient: SaloraColors.band, borderRadius: BorderRadius.circular(12)), child: const Icon(Icons.add_rounded, size: 30, color: Colors.white))),
                if (!slim) ...[
                  const SizedBox(width: 12),
                  Expanded(
                    child: Column(mainAxisAlignment: MainAxisAlignment.center, crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Text('Salora', style: style.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w800, height: 1.2)),
                      Tooltip(message: session.current?.organizationName ?? '', child: Text(session.current?.organizationName ?? '', maxLines: 1, overflow: TextOverflow.ellipsis, style: style.bodySmall?.copyWith(color: SaloraColors.muted))),
                    ]),
                  ),
                ],
              ]),
            ),
          ),
          Expanded(
            child: ListView(padding: const EdgeInsets.fromLTRB(12, 8, 12, 12), children: [
              _MenuEntry(icon: Icons.space_dashboard_outlined, title: words.home, slim: slim, here: here == 'home', onTap: () => go('home')),
              for (final (title, places) in placesFor(session, words))
                if (places.isNotEmpty) ...[
                  if (slim) const Padding(padding: EdgeInsets.symmetric(vertical: 8), child: Divider(height: 1)) else Padding(padding: const EdgeInsets.fromLTRB(12, 18, 12, 6), child: Text(title, style: style.labelMedium?.copyWith(color: SaloraColors.muted, fontWeight: FontWeight.w600))),
                  for (final p in places) _MenuEntry(icon: p.icon, title: p.title, slim: slim, here: here == p.id, onTap: () => go(p.id)),
                ],
              // Above everything else, as on a phone: it keeps working when the login has ended.
              if (offline != null && mayWorkOffline(session)) _MenuEntry(icon: Icons.cloud_off_outlined, title: 'Offline mode', slim: slim, here: false, onTap: () => Navigator.of(context, rootNavigator: true).push(MaterialPageRoute<void>(builder: (_) => OfflineScreen(manager: offline)))),
            ]),
          ),
          const Divider(height: 1),
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
            child: Align(alignment: slim ? Alignment.center : Alignment.centerRight, child: IconButton(tooltip: slim ? 'Show the names in the menu' : 'Make the menu smaller', icon: Icon(slim ? Icons.keyboard_double_arrow_right : Icons.keyboard_double_arrow_left), onPressed: onSlim)),
          ),
        ]),
      ),
    );
  }
}

class _MenuEntry extends StatelessWidget {
  const _MenuEntry({required this.icon, required this.title, required this.slim, required this.here, required this.onTap});

  final IconData icon;
  final String title;
  final bool slim, here;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final tone = here ? SaloraColors.brandStrong : SaloraColors.text;
    // One thing for a screen reader: its name, that it is a button, and whether this is where the person is.
    final entry = MergeSemantics(
      child: Semantics(
      button: true,
      selected: here,
      label: slim ? title : null,
      child: Material(
        type: MaterialType.transparency,
        child: InkWell(
          onTap: onTap,
          borderRadius: BorderRadius.circular(SaloraRadius.field),
          child: AnimatedContainer(
            duration: SaloraMotion.of(context, SaloraMotion.quick),
            constraints: const BoxConstraints(minHeight: 44),
            padding: EdgeInsets.symmetric(horizontal: slim ? 0 : 12, vertical: 8),
            decoration: BoxDecoration(color: here ? SaloraColors.brandSoft : SaloraColors.brandSoft.withOpacity(0), borderRadius: BorderRadius.circular(SaloraRadius.field)),
            child: slim
                ? Icon(icon, size: 22, color: tone)
                : Row(children: [
                    Icon(icon, size: 21, color: here ? SaloraColors.brandStrong : SaloraColors.muted),
                    const SizedBox(width: 12),
                    Expanded(child: Text(title, style: Theme.of(context).textTheme.bodyMedium?.copyWith(color: tone, fontWeight: here ? FontWeight.w700 : FontWeight.w500))),
                    if (here) Container(width: 4, height: 18, decoration: BoxDecoration(color: SaloraColors.brand, borderRadius: BorderRadius.circular(2))),
                  ]),
          ),
        ),
      ),
      ),
    );
    return Padding(padding: const EdgeInsets.symmetric(vertical: 1), child: slim ? Tooltip(message: title, excludeFromSemantics: true, child: entry) : entry);
  }
}

class _Bar extends StatelessWidget {
  const _Bar({required this.alerts, required this.find, required this.session, required this.onPatient, required this.onCritical, required this.onNotices, required this.onLeave});

  static const height = 68.0;

  final WorkAlerts alerts;
  final FocusNode find;
  final Session session;
  final ValueChanged<PatientSummary> onPatient;
  final VoidCallback onCritical, onNotices;
  final Future<void> Function(String what, FutureOr<void> Function() proceed) onLeave;

  @override
  Widget build(BuildContext context) {
    final style = Theme.of(context).textTheme;
    final words = tr(context);
    final name = session.userName ?? '';
    return Container(
      constraints: const BoxConstraints(minHeight: height),
      padding: const EdgeInsets.symmetric(horizontal: ScreenList.deskEdge, vertical: 8),
      decoration: const BoxDecoration(color: Colors.white, border: Border(bottom: BorderSide(color: SaloraColors.line))),
      child: Row(children: [
        Expanded(child: Align(alignment: Alignment.centerLeft, child: session.can('patients.view') ? ConstrainedBox(constraints: const BoxConstraints(maxWidth: 480), child: PatientFinder(focus: find, onPatient: onPatient)) : null)),
        const SizedBox(width: 16),
        ListenableBuilder(
          listenable: alerts,
          builder: (context, _) => Row(mainAxisSize: MainAxisSize.min, children: [
            if ((alerts.critical ?? 0) > 0)
              Semantics(
                liveRegion: true,
                child: FilledButton.icon(
                  style: FilledButton.styleFrom(backgroundColor: SaloraColors.red, foregroundColor: Colors.white),
                  onPressed: onCritical,
                  icon: const Icon(Icons.warning_amber_rounded),
                  label: Text(alerts.critical == 1 ? '1 critical result' : '${alerts.critical} critical results'),
                ),
              ),
            const SizedBox(width: 8),
            IconButton(
              tooltip: alerts.unread == 0 ? 'Notifications' : 'Notifications, ${alerts.unread} new',
              onPressed: onNotices,
              icon: Badge(isLabelVisible: alerts.unread > 0, label: Text(alerts.unread > 99 ? '99+' : '${alerts.unread}'), backgroundColor: SaloraColors.brandStrong, child: const Icon(Icons.notifications_none)),
            ),
          ]),
        ),
        const SizedBox(width: 8),
        PopupMenuButton<VoidCallback>(
          tooltip: 'Your account',
          offset: const Offset(0, 52),
          onSelected: (act) => act(),
          itemBuilder: (_) => [
            PopupMenuItem(enabled: false, child: Text(session.userEmail ?? name, style: style.bodySmall?.copyWith(color: SaloraColors.muted))),
            const PopupMenuDivider(),
            if (session.memberships.length > 1) PopupMenuItem(value: () => onLeave('Switching organization', session.switchOrganization), child: Row(children: [const Icon(Icons.swap_horiz), const SizedBox(width: 12), Text(words.switchOrganization)])),
            PopupMenuItem(value: () => onLeave('Signing out', session.logout), child: Row(children: [const Icon(Icons.logout), const SizedBox(width: 12), Text(words.signOut)])),
          ],
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
            child: Row(mainAxisSize: MainAxisSize.min, children: [
              SizedBox(width: 40, height: 40, child: FittedBox(child: Initials(name, person: true))),
              const SizedBox(width: 10),
              ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 180),
                child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text(name, maxLines: 1, overflow: TextOverflow.ellipsis, style: style.bodyMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
                  Text(session.current?.roles.join(' · ') ?? '', maxLines: 1, overflow: TextOverflow.ellipsis, style: style.bodySmall?.copyWith(color: SaloraColors.muted)),
                ]),
              ),
              const Icon(Icons.expand_more, color: SaloraColors.muted),
            ]),
          ),
        ),
      ]),
    );
  }
}

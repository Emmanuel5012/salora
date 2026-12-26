import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:provider/provider.dart';

import 'core/session.dart';
import 'core/theme.dart';
import 'offline/offline_manager.dart';
import 'features/auth/login_screen.dart';
import 'features/auth/mfa_screen.dart';
import 'features/auth/organization_screen.dart';
import 'features/home/home_screen.dart';
import 'features/home/workspace.dart';
import 'l10n/app_localizations.dart';

class SaloraApp extends StatelessWidget {
  const SaloraApp({super.key, required this.session, this.offline});

  final Session session;

  /// Offline mode, when the build supports it. Tests of the other screens leave it out.
  final OfflineManager? offline;

  @override
  Widget build(BuildContext context) {
    return ChangeNotifierProvider<Session>.value(
      value: session,
      child: OfflineScope(
        manager: offline,
        child: _LockWhenAway(
          manager: offline,
          child: MaterialApp(
        title: 'Salora Staff',
        localizationsDelegates: const [AppLocalizations.delegate, GlobalMaterialLocalizations.delegate, GlobalWidgetsLocalizations.delegate, GlobalCupertinoLocalizations.delegate],
        supportedLocales: AppLocalizations.supportedLocales,
        debugShowCheckedModeBanner: false,
        theme: saloraTheme(),
        home: const AuthGate(),
          ),
        ),
      ),
    );
  }
}

/// Gives screens the offline manager (or null when this build has none). It is not a Provider: a Provider refuses Listenable values,
/// and screens listen to the manager themselves where they need updates.
class OfflineScope extends InheritedWidget {
  const OfflineScope({super.key, required this.manager, required super.child});

  final OfflineManager? manager;

  static OfflineManager? of(BuildContext context) => context.getInheritedWidgetOfExactType<OfflineScope>()?.manager;

  @override
  bool updateShouldNotify(OfflineScope oldWidget) => manager != oldWidget.manager;
}

/// Locks offline data when the app has been in the background for a couple of minutes.
class _LockWhenAway extends StatefulWidget {
  const _LockWhenAway({required this.manager, required this.child});

  final OfflineManager? manager;
  final Widget child;

  @override
  State<_LockWhenAway> createState() => _LockWhenAwayState();
}

class _LockWhenAwayState extends State<_LockWhenAway> with WidgetsBindingObserver {
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.paused) widget.manager?.appPaused();
    if (state == AppLifecycleState.resumed) widget.manager?.appResumed();
  }

  @override
  Widget build(BuildContext context) => widget.child;
}

/// Shows the screen that matches where the person is in signing in.
class AuthGate extends StatefulWidget {
  const AuthGate({super.key});

  @override
  State<AuthGate> createState() => _AuthGateState();
}

class _AuthGateState extends State<AuthGate> {
  /// On in a browser, and once a window has been wide enough for the menu. It stays on after that, so making the window narrow does not close the open
  /// screen. A phone never gets there.
  bool _workspace = kIsWeb;

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    _workspace = _workspace || MediaQuery.sizeOf(context).width >= Workspace.from;
    return switch (session.status) {
      SessionStatus.restoring => const Scaffold(body: Center(child: CircularProgressIndicator())),
      SessionStatus.loggedOut => const LoginScreen(),
      SessionStatus.mfaRequired => const MfaScreen(),
      SessionStatus.chooseOrganization => const OrganizationScreen(),
      SessionStatus.ready => _workspace ? Workspace(key: ValueKey(session.current!.organizationId)) : const HomeScreen(),
    };
  }
}

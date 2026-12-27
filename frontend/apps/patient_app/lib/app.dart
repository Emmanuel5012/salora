import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:provider/provider.dart';
import 'package:salora_core/theme.dart';
import 'package:url_launcher/url_launcher.dart';

import 'motion.dart';
import 'patient_api.dart';
import 'screens/account.dart';
import 'screens/home.dart';
import 'screens/records.dart';
import 'screens/sign_in.dart';
import 'screens/visits.dart';
import 'session.dart';

/// The marketplace website, for the privacy notice. Emulators reach the development machine at 10.0.2.2.
const siteUrl = String.fromEnvironment('SALORA_SITE', defaultValue: 'http://10.0.2.2:3000');

/// Opens a web page or the dialler outside the app. Replaced in tests.
Future<bool> Function(Uri) openOutside = (uri) => launchUrl(uri, mode: LaunchMode.externalApplication);

class PatientApp extends StatelessWidget {
  const PatientApp({super.key, required this.session});

  final PatientSession session;

  @override
  Widget build(BuildContext context) => MultiProvider(
        providers: [ChangeNotifierProvider<PatientSession>.value(value: session), Provider<PatientApi>(create: (_) => PatientApi(session.api))],
        child: MaterialApp(
          title: 'Salora Patient',
          debugShowCheckedModeBanner: false,
          theme: saloraTheme().copyWith(pageTransitionsTheme: calmPages),
          // British English writes dates day first, as in Nigeria (Flutter has no Nigerian English).
          locale: const Locale('en', 'GB'),
          supportedLocales: const [Locale('en', 'GB')],
          localizationsDelegates: const [GlobalMaterialLocalizations.delegate, GlobalWidgetsLocalizations.delegate, GlobalCupertinoLocalizations.delegate],
          home: const Shell(),
        ),
      );
}

class Shell extends StatefulWidget {
  const Shell({super.key});

  @override
  State<Shell> createState() => _ShellState();
}

class _ShellState extends State<Shell> {
  int _tab = 0;
  int _record = 0;                 // which list of My records opens
  int _expiries = 0;
  late final PatientSession _session = context.read<PatientSession>();

  @override
  void initState() {
    super.initState();
    _session.addListener(_sessionChanged);
  }

  @override
  void dispose() {
    _session.removeListener(_sessionChanged);
    super.dispose();
  }

  void _go(int tab, {int record = 0}) => setState(() {
        _tab = tab;
        _record = record;
      });

  /// The sign-in ran out while a personal screen was open: close it and say why.
  void _sessionChanged() {
    if (_session.expiries == _expiries) return;
    _expiries = _session.expiries;
    Navigator.of(context).popUntil((r) => r.isFirst);
    ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text('You were signed out. Please sign in again.')));
  }

  @override
  Widget build(BuildContext context) {
    final session = context.watch<PatientSession>();
    if (session.restoring) return const Scaffold(body: Center(child: CircularProgressIndicator()));
    return Scaffold(
      // The home page stays as it was while people look elsewhere; the personal tabs are built anew each time, so they are always up to date.
      body: IndexedStack(index: _tab == 0 ? 0 : 1, children: [
        HomeScreen(
          shown: _tab == 0,
          onVisits: () => _go(1),
          onRecords: (n) => _go(2, record: n),
          onAccount: () => _go(3),
        ),
        if (_tab == 0)
          const SizedBox()
        else if (!session.signedIn)
          Changes(child: SignInPrompt(key: ValueKey(_tab), title: const ['', 'Appointments', 'My records', 'Account'][_tab]))
        else
          Changes(child: KeyedSubtree(key: ValueKey(_tab), child: switch (_tab) { 1 => VisitsScreen(onFind: () => _go(0)), 2 => RecordsScreen(first: _record), _ => const AccountScreen() })),
      ]),
      bottomNavigationBar: NavigationBar(
        selectedIndex: _tab,
        animationDuration: stillness(context) ? Duration.zero : steady,
        onDestinationSelected: _go,
        destinations: const [
          NavigationDestination(icon: Icon(Icons.home_outlined), selectedIcon: Icon(Icons.home), label: 'Home'),
          NavigationDestination(icon: Icon(Icons.event_outlined), selectedIcon: Icon(Icons.event), label: 'Appointments'),
          NavigationDestination(icon: Icon(Icons.folder_shared_outlined), selectedIcon: Icon(Icons.folder_shared), label: 'My records'),
          NavigationDestination(icon: Icon(Icons.person_outline), selectedIcon: Icon(Icons.person), label: 'Account'),
        ],
      ),
    );
  }
}

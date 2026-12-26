import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:provider/provider.dart';
import 'package:salora_core/theme.dart';
import 'package:url_launcher/url_launcher.dart';

import 'patient_api.dart';
import 'screens/account.dart';
import 'screens/find.dart';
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
          theme: saloraTheme(),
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
      // The search keeps its text while people look elsewhere; the personal tabs are built anew each time, so they are always up to date.
      body: IndexedStack(index: _tab == 0 ? 0 : 1, children: [
        const FindScreen(),
        if (_tab == 0)
          const SizedBox()
        else if (!session.signedIn)
          SignInPrompt(title: const ['', 'Appointments', 'My records', 'Account'][_tab])
        else
          switch (_tab) { 1 => const VisitsScreen(), 2 => const RecordsScreen(), _ => const AccountScreen() },
      ]),
      bottomNavigationBar: NavigationBar(
        selectedIndex: _tab,
        onDestinationSelected: (i) => setState(() => _tab = i),
        destinations: const [
          NavigationDestination(icon: Icon(Icons.search), label: 'Find'),
          NavigationDestination(icon: Icon(Icons.event_outlined), selectedIcon: Icon(Icons.event), label: 'Appointments'),
          NavigationDestination(icon: Icon(Icons.folder_shared_outlined), selectedIcon: Icon(Icons.folder_shared), label: 'My records'),
          NavigationDestination(icon: Icon(Icons.person_outline), selectedIcon: Icon(Icons.person), label: 'Account'),
        ],
      ),
    );
  }
}

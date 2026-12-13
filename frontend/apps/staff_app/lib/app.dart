import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import 'core/session.dart';
import 'features/auth/login_screen.dart';
import 'features/auth/mfa_screen.dart';
import 'features/auth/organization_screen.dart';
import 'features/home/home_screen.dart';

class SaloraApp extends StatelessWidget {
  const SaloraApp({super.key, required this.session});

  final Session session;

  @override
  Widget build(BuildContext context) {
    return ChangeNotifierProvider<Session>.value(
      value: session,
      child: MaterialApp(
        title: 'Salora Staff',
        debugShowCheckedModeBanner: false,
        theme: ThemeData(colorSchemeSeed: const Color(0xFF0F766E), useMaterial3: true, visualDensity: VisualDensity.standard),
        darkTheme: ThemeData(colorSchemeSeed: const Color(0xFF0F766E), brightness: Brightness.dark, useMaterial3: true),
        home: const AuthGate(),
      ),
    );
  }
}

/// Shows the screen that matches where the person is in signing in.
class AuthGate extends StatelessWidget {
  const AuthGate({super.key});

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    return switch (session.status) {
      SessionStatus.restoring => const Scaffold(body: Center(child: CircularProgressIndicator())),
      SessionStatus.loggedOut => const LoginScreen(),
      SessionStatus.mfaRequired => const MfaScreen(),
      SessionStatus.chooseOrganization => const OrganizationScreen(),
      SessionStatus.ready => const HomeScreen(),
    };
  }
}

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:salora_core/theme.dart';

import '../parts.dart';
import '../patient_api.dart';
import '../words.dart';

/// Shows the short-lived code that a hospital's front desk types in after checking the person's ID. Nothing else opens a medical record.
class ConnectScreen extends StatefulWidget {
  const ConnectScreen({super.key});

  @override
  State<ConnectScreen> createState() => _ConnectScreenState();
}

class _ConnectScreenState extends State<ConnectScreen> with Busy {
  ({String code, String expiresAt})? _code;

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: const Text('Connect a hospital')),
        body: ListView(padding: const EdgeInsets.all(16), children: [
          const Text('Your prescriptions, bills and released lab results stay hidden until the hospital has checked that you are you. You do this once at each hospital:'),
          const SizedBox(height: 12),
          const Text('1. Go to the hospital\'s front desk with your ID.'),
          const SizedBox(height: 6),
          const Text('2. Press the button below and show them the code.'),
          const SizedBox(height: 6),
          const Text('3. They check your ID and connect you.'),
          const SizedBox(height: 16),
          const Card(color: SaloraColors.coralSoft, margin: EdgeInsets.zero, child: Padding(padding: EdgeInsets.all(12), child: Text('Never give this code to someone who calls or messages you. It is only for the hospital\'s desk.'))),
          const SizedBox(height: 16),
          problemBanner(),
          if (_code != null)
            Panel(children: [
              Center(child: SelectableText(_code!.code, style: Theme.of(context).textTheme.headlineMedium?.copyWith(fontWeight: FontWeight.w700, letterSpacing: 3))),
              Center(child: Text('Works until ${clock(_code!.expiresAt)}')),
            ]),
          FilledButton(
            onPressed: busy
                ? null
                : () => run(() async {
                      final c = await context.read<PatientApi>().connectCode();
                      if (mounted) setState(() => _code = c);
                    }),
            child: Text(_code == null ? 'Get a code' : 'Get a new code'),
          ),
        ]),
      );
}

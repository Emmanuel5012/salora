import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/ui.dart';

class MfaScreen extends StatefulWidget {
  const MfaScreen({super.key});

  @override
  State<MfaScreen> createState() => _MfaScreenState();
}

class _MfaScreenState extends State<MfaScreen> {
  final _code = TextEditingController();
  bool _busy = false;
  String? _error;

  @override
  void dispose() {
    _code.dispose();
    super.dispose();
  }

  Future<void> _verify() async {
    if (_code.text.trim().length < 6) {
      setState(() => _error = 'Enter the 6-digit code from your authenticator app, or a recovery code.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await context.read<Session>().verifyMfa(_code.text);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => SignInFrame(subtitle: 'Two-step verification', children: [
        const Text('Open your authenticator app and enter the current code for Salora.'),
        const SizedBox(height: 16),
        if (_error != null) ...[ErrorBanner(_error!), const SizedBox(height: 16)],
        TextField(
          controller: _code,
          keyboardType: TextInputType.number,
          autofocus: true,
          textAlign: TextAlign.center,
          style: const TextStyle(fontSize: 24, letterSpacing: 6),
          onSubmitted: (_) => _verify(),
          decoration: const InputDecoration(labelText: 'Code'),
        ),
        const SizedBox(height: 20),
        FilledButton(onPressed: _busy ? null : _verify, child: _busy ? buttonSpinner : const Text('Verify')),
        const SizedBox(height: 4),
        TextButton(onPressed: _busy ? null : () => context.read<Session>().logout(), child: const Text('Cancel and sign out')),
      ]);
}

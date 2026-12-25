import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import 'package:salora_core/theme.dart';
import 'package:salora_core/ui.dart';

import '../parts.dart';
import '../session.dart';
import '../words.dart';
import 'register.dart';

/// What the personal tabs show to someone who is not signed in.
class SignInPrompt extends StatelessWidget {
  const SignInPrompt({super.key, required this.title});

  final String title;

  @override
  Widget build(BuildContext context) {
    final notice = context.watch<PatientSession>().notice;
    return Scaffold(
      appBar: AppBar(title: Text(title)),
      body: ListView(padding: const EdgeInsets.all(16), children: [
        const ColorBand(title: 'Your health in one place', subtitle: 'One free account for every hospital on Salora.'),
        const SizedBox(height: 12),
        const Panel(children: [
          IconLine(Icons.event_available, 'Book a real time at a hospital, and see when it is confirmed'),
          IconLine(Icons.medication_outlined, 'See your prescriptions and bills'),
          IconLine(Icons.science_outlined, 'See lab results once your clinician has released them'),
        ]),
        const SizedBox(height: 4),
        if (notice != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(notice)),
        FilledButton(onPressed: () => Navigator.of(context).push(MaterialPageRoute<bool>(builder: (_) => const SignInScreen())), child: const Text('Sign in')),
        const SizedBox(height: 8),
        OutlinedButton(onPressed: () => Navigator.of(context).push(MaterialPageRoute<bool>(builder: (_) => const RegisterScreen())), child: const Text('Create an account')),
      ]),
    );
  }
}

/// Closes with true once the person is signed in (also when they made an account instead).
class SignInScreen extends StatefulWidget {
  const SignInScreen({super.key, this.why});

  final String? why;

  @override
  State<SignInScreen> createState() => _SignInScreenState();
}

class _SignInScreenState extends State<SignInScreen> with Busy {
  final _form = GlobalKey<FormState>();
  final _email = TextEditingController(), _password = TextEditingController();

  @override
  void dispose() {
    _email.dispose();
    _password.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (!_form.currentState!.validate()) return;
    await run(() async {
      await context.read<PatientSession>().signIn(_email.text, _password.text);
      TextInput.finishAutofillContext();
      if (mounted) Navigator.of(context).pop(true);
    });
  }

  Future<void> _register() async {
    final nav = Navigator.of(context);
    if (await nav.push(MaterialPageRoute<bool>(builder: (_) => const RegisterScreen())) == true) nav.pop(true);
  }

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: const Text('Sign in')),
        body: AutofillGroup(
          child: Form(
            key: _form,
            child: ListView(padding: const EdgeInsets.all(16), children: [
              if (widget.why != null) Padding(padding: const EdgeInsets.only(bottom: 16), child: Text(widget.why!)),
              problemBanner(),
              TextFormField(controller: _email, keyboardType: TextInputType.emailAddress, autocorrect: false, autofillHints: const [AutofillHints.username], textInputAction: TextInputAction.next, validator: emailProblem, decoration: const InputDecoration(labelText: 'Email address', errorMaxLines: 2)),
              const SizedBox(height: 12),
              PasswordField(controller: _password, label: 'Password', validator: (v) => (v ?? '').isEmpty ? 'Enter your password.' : null, onDone: _submit),
              const SizedBox(height: 16),
              FilledButton(onPressed: busy ? null : _submit, child: Text(busy ? 'Signing in…' : 'Sign in')),
              TextButton(onPressed: busy ? null : _register, child: const Text('Create an account')),
            ]),
          ),
        ),
      );
}

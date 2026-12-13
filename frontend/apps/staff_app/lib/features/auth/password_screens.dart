import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/session.dart';
import '../../core/ui.dart';
import 'password_repository.dart';

/// Step one of a forgotten password: the person gives their email address and a code is sent to it. The answer is the same whether or not
/// an account exists, so this screen cannot be used to find out who has one.
class ForgotPasswordScreen extends StatefulWidget {
  const ForgotPasswordScreen({super.key, this.email, this.repository});

  final String? email;
  final PasswordRepository? repository;

  @override
  State<ForgotPasswordScreen> createState() => _ForgotPasswordScreenState();
}

class _ForgotPasswordScreenState extends State<ForgotPasswordScreen> {
  late final _email = TextEditingController(text: widget.email);
  String? _error;
  bool _busy = false;

  PasswordRepository get _repo => widget.repository ?? PasswordRepository(context.read<Session>().api);

  @override
  void dispose() {
    _email.dispose();
    super.dispose();
  }

  Future<void> _send() async {
    if (!_email.text.contains('@')) return setState(() => _error = 'Enter the email address of your account.');
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await _repo.requestCode(_email.text);
      if (!mounted) return;
      final done = await Navigator.of(context).push<bool>(MaterialPageRoute(builder: (_) => ResetPasswordScreen(email: _email.text.trim(), repository: widget.repository, justSent: true)));
      if (done == true && mounted) Navigator.of(context).pop(true);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Forgot password')),
      body: ListView(
        padding: const EdgeInsets.all(24),
        children: [
          const Text('Enter the email address of your account. If it has one, we send a code to it that lets you choose a new password.'),
          const SizedBox(height: 16),
          TextField(controller: _email, keyboardType: TextInputType.emailAddress, autofocus: true, decoration: const InputDecoration(labelText: 'Email', border: OutlineInputBorder())),
          const SizedBox(height: 16),
          if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 8), child: ErrorBanner(_error!)),
          FilledButton(onPressed: _busy ? null : _send, child: Text(_busy ? 'Sending…' : 'Send me a code')),
          TextButton(
            onPressed: () async {
              final done = await Navigator.of(context).push<bool>(MaterialPageRoute(builder: (_) => ResetPasswordScreen(email: _email.text.trim(), repository: widget.repository)));
              if (done == true && context.mounted) Navigator.of(context).pop(true);
            },
            child: const Text('I already have a code'),
          ),
        ],
      ),
    );
  }
}

/// Step two: the code from the email and a new password. The same screen serves an invited person choosing their first password.
/// Returns true to the caller when the password was set.
class ResetPasswordScreen extends StatefulWidget {
  const ResetPasswordScreen({super.key, this.email, this.repository, this.justSent = false});

  final String? email;
  final PasswordRepository? repository;

  /// A code was just requested from the previous screen.
  final bool justSent;

  @override
  State<ResetPasswordScreen> createState() => _ResetPasswordScreenState();
}

class _ResetPasswordScreenState extends State<ResetPasswordScreen> {
  late final _email = TextEditingController(text: widget.email);
  final _code = TextEditingController();
  final _password = TextEditingController();
  final _confirm = TextEditingController();
  bool _hide = true;
  String? _error;
  bool _busy = false;

  PasswordRepository get _repo => widget.repository ?? PasswordRepository(context.read<Session>().api);

  @override
  void dispose() {
    for (final c in [_email, _code, _password, _confirm]) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _save() async {
    if (!_email.text.contains('@')) return setState(() => _error = 'Enter the email address of your account.');
    if (_code.text.trim().length < 8) return setState(() => _error = 'Enter the code from the email.');
    final problem = checkNewPassword(_password.text, _confirm.text);
    if (problem != null) return setState(() => _error = problem);
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await _repo.reset(email: _email.text, code: _code.text, password: _password.text, confirmation: _confirm.text);
      if (mounted) Navigator.of(context).pop(true);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Choose a new password')),
      body: ListView(
        padding: const EdgeInsets.all(24),
        children: [
          if (widget.justSent) const Padding(padding: EdgeInsets.only(bottom: 16), child: Text('If that address has an account, a code was sent to it. It works once and expires in 30 minutes. Check your spam folder if it does not arrive.')),
          TextField(controller: _email, keyboardType: TextInputType.emailAddress, decoration: const InputDecoration(labelText: 'Email', border: OutlineInputBorder())),
          const SizedBox(height: 12),
          TextField(controller: _code, autocorrect: false, enableSuggestions: false, textCapitalization: TextCapitalization.characters, decoration: const InputDecoration(labelText: 'Code from the email', hintText: 'XXXXX-XXXXX', border: OutlineInputBorder())),
          const SizedBox(height: 12),
          TextField(
            controller: _password,
            obscureText: _hide,
            decoration: InputDecoration(
              labelText: 'New password',
              helperText: 'At least 12 characters, with capital and small letters and a number',
              border: const OutlineInputBorder(),
              suffixIcon: IconButton(tooltip: _hide ? 'Show password' : 'Hide password', icon: Icon(_hide ? Icons.visibility : Icons.visibility_off), onPressed: () => setState(() => _hide = !_hide)),
            ),
          ),
          const SizedBox(height: 12),
          TextField(controller: _confirm, obscureText: _hide, onSubmitted: (_) => _save(), decoration: const InputDecoration(labelText: 'New password again', border: OutlineInputBorder())),
          const SizedBox(height: 16),
          if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 8), child: ErrorBanner(_error!)),
          FilledButton(onPressed: _busy ? null : _save, child: Text(_busy ? 'Saving…' : 'Set password')),
        ],
      ),
    );
  }
}

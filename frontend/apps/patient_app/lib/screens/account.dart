import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:salora_core/theme.dart';

import '../app.dart';
import '../models.dart';
import '../parts.dart';
import '../session.dart';
import '../words.dart';
import 'connect.dart';

class AccountScreen extends StatelessWidget {
  const AccountScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final session = context.read<PatientSession>();
    return Scaffold(
      appBar: AppBar(title: const Text('Account')),
      body: Reading(
        child: LoadView<Account>(
          load: session.account,
          waiting: waiting,
          builder: (context, a, reload) => [
            ColorBand(title: '${a.firstName} ${a.lastName}', subtitle: a.email),
            const SizedBox(height: 12),
            _Group([_Entry(Icons.local_hospital_outlined, SaloraColors.brand, 'Connect a hospital', 'So it can show you your records here', () => open<void>(context, const ConnectScreen()))]),
            const Heading('Your details'),
            _Group([
              _Entry(Icons.phone_outlined, SaloraColors.info, 'Change mobile number', a.phone, () async {
                await open<void>(context, ChangePhoneScreen(current: a.phone));
                await reload();
              }),
              _Entry(Icons.lock_outline, SaloraColors.accent, 'Change password', null, () => open<void>(context, const ChangePasswordScreen())),
              ListTile(leading: const ToneIcon(Icons.cake_outlined, SaloraColors.muted), title: const Text('Date of birth'), subtitle: Text(fullDate(a.dateOfBirth))),
            ]),
            Text('Your name and date of birth cannot be changed here, because hospitals check them against your ID.', style: Theme.of(context).textTheme.bodySmall),
            const Heading('Privacy'),
            _Group([
              _Entry(Icons.privacy_tip_outlined, SaloraColors.green, 'Privacy notice', 'Opens in your browser', () => openOutside(Uri.parse('$siteUrl/privacy'))),
              _Entry(Icons.person_off_outlined, SaloraColors.red, 'Close my account', null, () => open<void>(context, const CloseAccountScreen())),
            ]),
            OutlinedButton(onPressed: session.signOut, child: const Text('Sign out')),
          ],
        ),
      ),
    );
  }
}

/// Entries that belong together, on one card.
class _Group extends StatelessWidget {
  const _Group(this.entries);

  final List<Widget> entries;

  @override
  Widget build(BuildContext context) => Card(
        margin: const EdgeInsets.only(bottom: 12),
        clipBehavior: Clip.antiAlias,
        child: Column(children: [for (final (n, e) in entries.indexed) ...[if (n > 0) const Divider(height: 1, indent: 72), e]]),
      );
}

class _Entry extends StatelessWidget {
  const _Entry(this.icon, this.tone, this.text, this.about, this.onTap);

  final IconData icon;
  final Color tone;
  final String text;
  final String? about;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) =>
      ListTile(leading: ToneIcon(icon, tone), title: Text(text), subtitle: about == null ? null : Text(about!), trailing: const Icon(Icons.chevron_right), onTap: onTap);
}

/// A small form on its own screen: what it asks, what it does, and what it says when done.
abstract class _FormState<W extends StatefulWidget> extends State<W> with Busy {
  final form = GlobalKey<FormState>();

  String get title;
  String get button;
  List<Widget> fields();
  Future<String> send(PatientSession session);

  Future<void> submit() async {
    if (!form.currentState!.validate()) return;
    await run(() async {
      final messenger = ScaffoldMessenger.of(context);
      final nav = Navigator.of(context);
      final said = await send(context.read<PatientSession>());
      messenger.showSnackBar(SnackBar(content: Text(said)));
      nav.pop();
    });
  }

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: Text(title)),
        body: Reading(child: Form(
          key: form,
          child: ListView(padding: const EdgeInsets.all(16), children: [
            problemBanner(),
            for (final f in fields()) Padding(padding: const EdgeInsets.only(bottom: 12), child: f),
            FilledButton(onPressed: busy ? null : submit, child: Text(busy ? 'Please wait…' : button)),
          ]),
        )),
      );
}

class ChangePhoneScreen extends StatefulWidget {
  const ChangePhoneScreen({super.key, required this.current});

  final String current;

  @override
  State<ChangePhoneScreen> createState() => _ChangePhoneState();
}

class _ChangePhoneState extends _FormState<ChangePhoneScreen> {
  late final _phone = TextEditingController(text: widget.current);

  @override
  void dispose() {
    _phone.dispose();
    super.dispose();
  }

  @override
  String get title => 'Change mobile number';
  @override
  String get button => 'Save';
  @override
  List<Widget> fields() => [TextFormField(controller: _phone, keyboardType: TextInputType.phone, autofillHints: const [AutofillHints.telephoneNumber], validator: phoneProblem, decoration: const InputDecoration(labelText: 'Mobile number', errorMaxLines: 2))];
  @override
  Future<String> send(PatientSession session) async {
    await session.changePhone(nigerianMobile(_phone.text)!);
    return 'Mobile number saved.';
  }
}

class ChangePasswordScreen extends StatefulWidget {
  const ChangePasswordScreen({super.key});

  @override
  State<ChangePasswordScreen> createState() => _ChangePasswordState();
}

class _ChangePasswordState extends _FormState<ChangePasswordScreen> {
  final _old = TextEditingController(), _new = TextEditingController();

  @override
  void dispose() {
    _old.dispose();
    _new.dispose();
    super.dispose();
  }

  @override
  String get title => 'Change password';
  @override
  String get button => 'Change password';
  @override
  List<Widget> fields() => [
        PasswordField(controller: _old, label: 'Current password', validator: (v) => (v ?? '').isEmpty ? 'Enter your current password.' : null),
        PasswordField(controller: _new, label: 'New password', helper: 'At least 10 characters, with letters and a number. Other phones and browsers are signed out.', validator: passwordProblem, isNew: true),
      ];
  @override
  Future<String> send(PatientSession session) async {
    await session.changePassword(_old.text, _new.text);
    return 'Password changed.';
  }
}

class CloseAccountScreen extends StatefulWidget {
  const CloseAccountScreen({super.key});

  @override
  State<CloseAccountScreen> createState() => _CloseAccountState();
}

class _CloseAccountState extends _FormState<CloseAccountScreen> {
  final _password = TextEditingController();

  @override
  void dispose() {
    _password.dispose();
    super.dispose();
  }

  @override
  String get title => 'Close my account';
  @override
  String get button => 'Close my account for good';
  @override
  List<Widget> fields() => [
        const Text('Your account and its details are removed, and hospitals are disconnected from it. This cannot be undone. Cancel any upcoming bookings first. The hospitals keep their own medical records about you, as the law requires.'),
        PasswordField(controller: _password, label: 'Your password', validator: (v) => (v ?? '').isEmpty ? 'Enter your password.' : null),
      ];
  @override
  Future<String> send(PatientSession session) async {
    await session.closeAccount(_password.text);
    return 'Your account is closed.';
  }
}

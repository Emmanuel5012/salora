import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';

import '../app.dart';
import '../parts.dart';
import '../session.dart';
import '../words.dart';

class RegisterScreen extends StatefulWidget {
  const RegisterScreen({super.key});

  @override
  State<RegisterScreen> createState() => _RegisterScreenState();
}

class _RegisterScreenState extends State<RegisterScreen> with Busy {
  final _form = GlobalKey<FormState>();
  final _first = TextEditingController(), _last = TextEditingController(), _email = TextEditingController(), _phone = TextEditingController(), _password = TextEditingController(), _born = TextEditingController();
  DateTime? _date;
  String? _sex;
  bool _consent = false;

  @override
  void dispose() {
    for (final c in [_first, _last, _email, _phone, _password, _born]) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _pickDate() async {
    final latest = latestBirthDate();
    // Typing a birth date is quicker than paging a calendar back through decades.
    final d = await showDatePicker(context: context, initialDate: _date ?? DateTime(1990), firstDate: DateTime(1900, 1, 2), lastDate: latest, initialEntryMode: DatePickerEntryMode.input, helpText: 'Date of birth', errorInvalidText: 'You must be at least 18 to have your own account.', fieldLabelText: 'Day / month / year');
    if (d == null || !mounted) return;
    setState(() {
      _date = d;
      _born.text = fullDate(_iso(d));
    });
  }

  static String _iso(DateTime d) => '${d.year.toString().padLeft(4, '0')}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';

  Future<void> _submit() async {
    final ok = _form.currentState!.validate();
    if (!ok || _sex == null || !_consent) {
      return setState(() => problem = !ok ? 'Some answers need another look.' : _sex == null ? 'Choose your sex.' : 'Please agree so we can make your account.');
    }
    await run(() async {
      await context.read<PatientSession>().register({'first_name': _first.text.trim(), 'last_name': _last.text.trim(), 'email': _email.text.trim(), 'phone': nigerianMobile(_phone.text)!, 'date_of_birth': _iso(_date!), 'sex': _sex!, 'password': _password.text, 'consent': true});
      TextInput.finishAutofillContext();
      if (mounted) Navigator.of(context).pop(true);
    });
  }

  Widget _box(TextEditingController c, String label, String? Function(String?) check, {String? hint, TextInputType? keyboard, String? helper}) => Padding(
        padding: const EdgeInsets.only(bottom: 12),
        child: TextFormField(
          controller: c,
          validator: check,
          keyboardType: keyboard,
          autocorrect: false,
          textCapitalization: keyboard == null ? TextCapitalization.words : TextCapitalization.none,
          textInputAction: TextInputAction.next,
          autofillHints: hint == null ? null : [hint],
          decoration: InputDecoration(labelText: label, helperText: helper, helperMaxLines: 2, errorMaxLines: 2),
        ),
      );

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: const Text('Create an account')),
        body: Reading(child: AutofillGroup(
          child: Form(
            key: _form,
            child: SingleChildScrollView(
              padding: const EdgeInsets.all(16),
              child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                const Padding(padding: EdgeInsets.only(bottom: 16), child: Text('Use your own details, as they are on your ID. A hospital compares them with your ID before it shows you your records.')),
                const Heading('About you'),
                _box(_first, 'First name', nameProblem, hint: AutofillHints.givenName),
                _box(_last, 'Last name', nameProblem, hint: AutofillHints.familyName),
                const Heading('How to reach you'),
                _box(_email, 'Email address', emailProblem, hint: AutofillHints.username, keyboard: TextInputType.emailAddress),
                _box(_phone, 'Mobile number', phoneProblem, hint: AutofillHints.telephoneNumber, keyboard: TextInputType.phone, helper: 'The hospital may call you about a booking.'),
                const Heading('What hospitals check'),
                TextFormField(controller: _born, readOnly: true, onTap: _pickDate, validator: (_) => _date == null ? 'Enter your date of birth.' : null, decoration: const InputDecoration(labelText: 'Date of birth', suffixIcon: Icon(Icons.edit_calendar_outlined))),
                const SizedBox(height: 12),
                SegmentedButton<String>(segments: const [ButtonSegment(value: 'female', label: Text('Female')), ButtonSegment(value: 'male', label: Text('Male'))], selected: {if (_sex != null) _sex!}, emptySelectionAllowed: true, onSelectionChanged: (s) => setState(() => _sex = s.firstOrNull)),
                const SizedBox(height: 12),
                const Heading('Your sign-in'),
                PasswordField(controller: _password, label: 'Password', helper: 'At least 10 characters, with letters and a number.', validator: passwordProblem, isNew: true),
                CheckboxListTile(
                  contentPadding: EdgeInsets.zero,
                  controlAffinity: ListTileControlAffinity.leading,
                  value: _consent,
                  onChanged: (v) => setState(() => _consent = v ?? false),
                  title: const Text('I agree that Salora keeps these details for my account and passes them to a hospital when I book there. I have read the privacy notice.'),
                ),
                Align(alignment: Alignment.centerLeft, child: TextButton(onPressed: () => openOutside(Uri.parse('$siteUrl/privacy')), child: const Text('Read the privacy notice'))),
                problemBanner(),
                FilledButton(onPressed: busy ? null : _submit, child: Text(busy ? 'Creating your account…' : 'Create account')),
              ]),
            ),
          ),
        )),
      );
}

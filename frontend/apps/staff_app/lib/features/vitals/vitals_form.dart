import 'package:flutter/material.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/api_client.dart';
import '../../core/ui.dart';
import 'vitals_repository.dart';

/// The measurement form, shared by the online and the offline screens. It validates, guards against double taps, and hands the numbers
/// to [onSubmit]; where they go (the server, or the outbox on this device) is the caller's business.
class VitalsForm extends StatefulWidget {
  const VitalsForm({super.key, required this.onSubmit, this.successMessage = 'Vital signs saved.', this.onUncertain});

  /// Throw to report a failure. An [ApiException] that [ApiException.isNetwork] means "the request may or may not have arrived".
  final Future<void> Function(Map<String, Object?> values, String notes) onSubmit;
  final String successMessage;

  /// Called after a dropped connection, so the caller can refresh what the person needs to check before sending again.
  final Future<void> Function()? onUncertain;

  @override
  State<VitalsForm> createState() => _VitalsFormState();
}

class _VitalsFormState extends State<VitalsForm> {
  final _form = GlobalKey<FormState>();
  final _controllers = {for (final f in VitalField.all) f.key: TextEditingController()};
  final _notes = TextEditingController();
  String? _error;
  bool _saving = false;
  bool _unsure = false;

  @override
  void dispose() {
    for (final c in _controllers.values) {
      c.dispose();
    }
    _notes.dispose();
    super.dispose();
  }

  String? _validator(VitalField f, String? text) {
    String? err;
    f.parse(text ?? '', (m) => err = m);
    return err;
  }

  String? _pairProblem() {
    final s = _controllers['systolic_mmhg']!.text.trim();
    final d = _controllers['diastolic_mmhg']!.text.trim();
    if (s.isEmpty != d.isEmpty) return 'Enter both blood pressure numbers';
    if (s.isNotEmpty) {
      final sn = int.tryParse(s);
      final dn = int.tryParse(d);
      if (sn != null && dn != null && dn >= sn) return 'Diastolic must be lower than systolic';
    }
    return null;
  }

  Future<void> _save() async {
    if (!_form.currentState!.validate()) return;
    final pair = _pairProblem();
    final values = <String, Object?>{};
    for (final f in VitalField.all) {
      final n = f.parse(_controllers[f.key]!.text, (_) {});
      if (n != null) values[f.key] = n;
    }
    if (pair != null) return setState(() => _error = pair);
    if (values.isEmpty) return setState(() => _error = 'Enter at least one measurement.');
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      await widget.onSubmit(values, _notes.text);
      for (final c in _controllers.values) {
        c.clear();
      }
      _notes.clear();
      _unsure = false;
      if (mounted) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(widget.successMessage)));
    } catch (e) {
      if (e is ApiException && e.isNetwork) {
        // The reading may have been saved before the connection dropped. Never invite a blind retry.
        _unsure = true;
        await widget.onUncertain?.call();
        if (mounted) setState(() => _error = 'The connection dropped. Your reading may or may not have been saved: check the list below before sending it again. Your entries are still on the screen.');
      } else if (mounted) {
        setState(() => _error = friendlyError(e));
      }
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    // The unit is always in the box, also before typing: glucose in mmol/L read as mg/dL would be badly wrong.
    Widget field(VitalField f) => Padding(
          padding: const EdgeInsets.only(bottom: 14),
          child: TextFormField(
            controller: _controllers[f.key],
            keyboardType: TextInputType.numberWithOptions(decimal: !f.integer),
            textInputAction: TextInputAction.next,
            decoration: InputDecoration(
              labelText: f.label,
              errorMaxLines: 3,
              floatingLabelBehavior: FloatingLabelBehavior.always,
              suffixIcon: Padding(padding: const EdgeInsets.symmetric(horizontal: 12), child: Text(f.unit, style: const TextStyle(color: SaloraColors.muted))),
              suffixIconConstraints: const BoxConstraints(),
            ),
            validator: (v) => _validator(f, v),
          ),
        );
    return KeepTyping(
      fields: [..._controllers.values, _notes],
      child: Form(
      key: _form,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Panel(children: [
            const PanelTitle('New reading'),
            Text('Leave blank what was not measured. Limits only catch typing slips; they are not normal ranges.', style: Theme.of(context).textTheme.bodySmall?.copyWith(color: SaloraColors.muted)),
            const SizedBox(height: 16),
            Pair(field(VitalField.systolic), field(VitalField.diastolic)),
            Pair(field(VitalField.pulse), field(VitalField.temperature)),
            Pair(field(VitalField.respiratory), field(VitalField.spo2)),
            const Divider(height: 8),
            const SizedBox(height: 16),
            Pair(field(VitalField.weight), field(VitalField.height)),
            Pair(field(VitalField.glucose), field(VitalField.pain)),
            TextFormField(controller: _notes, maxLength: 500, maxLines: 2, decoration: const InputDecoration(labelText: 'Notes (optional)')),
          ]),
          if (_error != null) ...[ErrorBanner(_error!), const SizedBox(height: 12)],
          FilledButton(onPressed: _saving ? null : _save, child: _saving ? buttonSpinner : Text(_unsure ? 'Save again' : 'Save vital signs')),
        ],
      ),
      ),
    );
  }
}

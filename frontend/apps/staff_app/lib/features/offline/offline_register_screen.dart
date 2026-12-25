import 'package:flutter/material.dart';

import '../patients/person_fields.dart';
import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../../offline/offline_manager.dart';
import '../../offline/sync_service.dart';

/// Registers a new patient on the phone when there is no connection. The patient has no MRN yet: the server gives it when it accepts the
/// registration, and the person sees it under "Done" on the offline screen after the next sync.
class OfflineRegisterScreen extends StatefulWidget {
  const OfflineRegisterScreen({super.key, required this.manager});

  final OfflineManager manager;

  @override
  State<OfflineRegisterScreen> createState() => _OfflineRegisterScreenState();
}

class _OfflineRegisterScreenState extends State<OfflineRegisterScreen> {
  final _first = TextEditingController();
  final _middle = TextEditingController();
  final _last = TextEditingController();
  final _dob = TextEditingController();
  final _phone = TextEditingController();
  String _sex = '';
  String? _error;
  String? _saved;
  bool _saving = false;

  @override
  void dispose() {
    for (final c in [_first, _middle, _last, _dob, _phone]) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _pickDate() async {
    final now = DateTime.now();
    final initial = DateTime.tryParse(_dob.text.trim()) ?? DateTime(now.year - 30, now.month, now.day);
    final d = await showDatePicker(context: context, initialDate: initial.isAfter(now) ? now : initial, firstDate: DateTime(1900), lastDate: now);
    if (d != null) _dob.text = '${d.year}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';
  }

  Future<void> _save() async {
    final problem = SyncService.checkRegistration(firstName: _first.text, lastName: _last.text, dateOfBirth: _dob.text, sex: _sex);
    if (problem != null) return setState(() => _error = problem);
    setState(() {
      _saving = true;
      _error = null;
      _saved = null;
    });
    try {
      await widget.manager.registerPatient(firstName: _first.text, middleName: _middle.text, lastName: _last.text, dateOfBirth: _dob.text, sex: _sex, phone: _phone.text);
      if (!mounted) return;
      final name = '${_first.text.trim()} ${_last.text.trim()}';
      for (final c in [_first, _middle, _last, _dob, _phone]) {
        c.clear();
      }
      setState(() {
        _sex = '';
        _saved = '$name is saved on this phone. The MRN is given when it is sent. Check the outbox after syncing.';
      });
    } catch (e) {
      if (mounted) setState(() => _error = e is StateError ? e.message : friendlyError(e));
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Register new patient')),
      body: ScreenList(
        children: [
          const Notice('The patient gets a record number (MRN) only when this reaches the server. If they look like someone already registered, you will be asked to check in the Outbox.', icon: Icons.cloud_off_outlined, tone: SaloraColors.amber),
          PersonFields(first: _first, middle: _middle, last: _last, dob: _dob, sex: _sex, onSex: (v) => setState(() => _sex = v), onPickDate: _pickDate),
          TextField(controller: _phone, keyboardType: TextInputType.phone, decoration: const InputDecoration(labelText: 'Phone (optional)')),
          const SizedBox(height: 16),
          if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
          if (_saved != null) Notice(_saved!),
          FilledButton(onPressed: _saving ? null : _save, child: Text(_saving ? 'Saving…' : 'Save on this phone')),
        ],
      ),
    );
  }
}

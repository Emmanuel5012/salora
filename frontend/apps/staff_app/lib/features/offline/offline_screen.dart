import 'dart:async';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../l10n/tr.dart';

import '../../core/session.dart';
import '../../core/ui.dart';
import '../../offline/offline_manager.dart';
import 'offline_appointments.dart';
import 'offline_register_screen.dart';
import 'offline_vitals_screen.dart';
import 'outbox_screen.dart';

/// Entry point of offline mode. What it shows depends only on where the device is in its lifecycle ([OfflineState]).
class OfflineScreen extends StatefulWidget {
  const OfflineScreen({super.key, required this.manager});

  final OfflineManager manager;

  @override
  State<OfflineScreen> createState() => _OfflineScreenState();
}

class _OfflineScreenState extends State<OfflineScreen> {
  Timer? _expiry;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => widget.manager.init());
    // A phone left open on this screen must still stop showing data once it is too old.
    _expiry = Timer.periodic(const Duration(seconds: 30), (_) => widget.manager.checkExpiry());
  }

  @override
  void dispose() {
    _expiry?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return ListenableBuilder(
      listenable: widget.manager,
      builder: (context, _) {
        final m = widget.manager;
        return Scaffold(
          appBar: AppBar(title: const Text('Offline mode')),
          body: ListView(
            padding: const EdgeInsets.all(16),
            children: [
              if (m.busy) const LinearProgressIndicator(),
              if (m.message != null) ...[ErrorBanner(m.message!), const SizedBox(height: 12)],
              switch (m.state) {
                OfflineState.unsupported => const Text('Offline mode is only available in the phone app. A browser has no safe place to keep patient data.'),
                OfflineState.notSetUp => _SetUp(manager: m),
                OfflineState.awaitingApproval => _Awaiting(manager: m),
                OfflineState.needsPin => _ChoosePin(manager: m),
                OfflineState.locked => _Unlock(manager: m),
                OfflineState.mustSync => _MustSync(manager: m),
                OfflineState.ready => _Ready(manager: m),
              },
            ],
          ),
        );
      },
    );
  }
}

class _SetUp extends StatefulWidget {
  const _SetUp({required this.manager});

  final OfflineManager manager;

  @override
  State<_SetUp> createState() => _SetUpState();
}

class _SetUpState extends State<_SetUp> {
  final _name = TextEditingController(text: 'My work phone');
  List<({String id, String name})>? _facilities;
  String? _facility;
  String? _error;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  @override
  void dispose() {
    _name.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    try {
      final res = await context.read<Session>().api.get('facilities');
      final list = [for (final f in (res['data'] as List).cast<Map<String, dynamic>>()) (id: f['id'] as String, name: (f['name'] ?? f['id']) as String)];
      if (mounted) {
        setState(() {
          _facilities = list;
          _facility = list.isEmpty ? null : list.first.id;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  @override
  Widget build(BuildContext context) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        const Text('Work without a connection', style: TextStyle(fontSize: 18, fontWeight: FontWeight.w600)),
        const SizedBox(height: 8),
        const Text('This keeps today\'s patients for ONE facility on this phone, encrypted and behind a PIN, so you can record vital signs, register new patients and check in appointments when the network is down. '
            'What you save is sent when you are online again. Patient data is erased if the phone is removed by an administrator, after too many wrong PINs, '
            'when you sign out, or if it stays offline for more than 3 days.'),
        const SizedBox(height: 16),
        if (_error != null) ErrorBanner(_error!),
        TextField(controller: _name, decoration: const InputDecoration(labelText: 'Name for this phone', border: OutlineInputBorder())),
        const SizedBox(height: 12),
        if (_facilities == null && _error == null) const Center(child: CircularProgressIndicator()),
        if (_facilities != null)
          DropdownButtonFormField<String>(
            value: _facility,
            decoration: const InputDecoration(labelText: 'Facility', border: OutlineInputBorder()),
            items: [for (final f in _facilities!) DropdownMenuItem(value: f.id, child: Text(f.name))],
            onChanged: (v) => setState(() => _facility = v),
          ),
        const SizedBox(height: 16),
        FilledButton(
          onPressed: (_facility == null || widget.manager.busy) ? null : () => widget.manager.requestDevice(name: _name.text.trim().isEmpty ? 'My work phone' : _name.text.trim(), facilityId: _facility!),
          child: const Text('Ask for approval'),
        ),
      ],
    );
  }
}

class _Awaiting extends StatelessWidget {
  const _Awaiting({required this.manager});

  final OfflineManager manager;

  @override
  Widget build(BuildContext context) => Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          const Text('Waiting for approval', style: TextStyle(fontSize: 18, fontWeight: FontWeight.w600)),
          const SizedBox(height: 8),
          const Text('Someone else with permission to manage devices must approve this phone. You cannot approve your own.'),
          const SizedBox(height: 16),
          FilledButton(onPressed: manager.busy ? null : manager.checkApproval, child: const Text('Check again')),
        ],
      );
}

class _ChoosePin extends StatefulWidget {
  const _ChoosePin({required this.manager});

  final OfflineManager manager;

  @override
  State<_ChoosePin> createState() => _ChoosePinState();
}

class _ChoosePinState extends State<_ChoosePin> {
  final _a = TextEditingController();
  final _b = TextEditingController();
  String? _error;

  @override
  void dispose() {
    _a.dispose();
    _b.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          const Text('Choose a PIN', style: TextStyle(fontSize: 18, fontWeight: FontWeight.w600)),
          const SizedBox(height: 8),
          const Text('6 digits. You will need it to open patient data on this phone. After 5 wrong tries the data is erased. If you forget it, the data must be erased and loaded again.'),
          const SizedBox(height: 16),
          if (_error != null) ...[ErrorBanner(_error!), const SizedBox(height: 12)],
          TextField(controller: _a, obscureText: true, keyboardType: TextInputType.number, maxLength: 6, decoration: const InputDecoration(labelText: 'PIN', border: OutlineInputBorder())),
          TextField(controller: _b, obscureText: true, keyboardType: TextInputType.number, maxLength: 6, decoration: const InputDecoration(labelText: 'Repeat PIN', border: OutlineInputBorder())),
          const SizedBox(height: 12),
          FilledButton(
            onPressed: () async {
              if (_a.text != _b.text) return setState(() => _error = 'The two PINs are different.');
              setState(() => _error = null);
              await widget.manager.setPin(_a.text);
              if (widget.manager.state == OfflineState.mustSync) await widget.manager.syncNow();
            },
            child: const Text('Save PIN and load today\'s patients'),
          ),
        ],
      );
}

class _Unlock extends StatefulWidget {
  const _Unlock({required this.manager});

  final OfflineManager manager;

  @override
  State<_Unlock> createState() => _UnlockState();
}

class _UnlockState extends State<_Unlock> {
  final _pin = TextEditingController();

  @override
  void dispose() {
    _pin.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          const Text('Locked', style: TextStyle(fontSize: 18, fontWeight: FontWeight.w600)),
          const SizedBox(height: 12),
          TextField(
            controller: _pin,
            obscureText: true,
            autofocus: true,
            keyboardType: TextInputType.number,
            maxLength: 6,
            textAlign: TextAlign.center,
            style: const TextStyle(fontSize: 24, letterSpacing: 8),
            onSubmitted: (_) => _go(),
            decoration: const InputDecoration(labelText: 'PIN', border: OutlineInputBorder()),
          ),
          FilledButton(onPressed: _go, child: const Text('Unlock')),
          FutureBuilder<bool>(
            future: widget.manager.biometricEnabled,
            builder: (context, snap) => snap.data == true
                ? OutlinedButton.icon(onPressed: widget.manager.unlockWithBiometric, icon: const Icon(Icons.fingerprint), label: Text(tr(context).useBiometric))
                : const SizedBox.shrink(),
          ),
        ],
      );

  Future<void> _go() async {
    final text = _pin.text;
    _pin.clear();
    await widget.manager.unlock(text);
  }
}

class _MustSync extends StatelessWidget {
  const _MustSync({required this.manager});

  final OfflineManager manager;

  @override
  Widget build(BuildContext context) => Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(manager.data.hasWorkingSet ? 'Connect to refresh' : 'Load today\'s patients', style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w600)),
          const SizedBox(height: 8),
          Text(manager.data.hasWorkingSet
              ? 'The data on this phone is more than 3 days old, so it is not shown. Connect to the internet and sync to continue. Readings you saved are kept and will be sent.'
              : 'Connect to the internet and sync to load the patients for today.'),
          const SizedBox(height: 16),
          FilledButton(onPressed: manager.busy ? null : manager.syncNow, child: const Text('Sync now')),
          TextButton(onPressed: manager.lock, child: const Text('Lock')),
        ],
      );
}

/// Fingerprint/face unlock for the offline data. The PIN keeps working either way.
class _BiometricSwitch extends StatefulWidget {
  const _BiometricSwitch({required this.manager});

  final OfflineManager manager;

  @override
  State<_BiometricSwitch> createState() => _BiometricSwitchState();
}

class _BiometricSwitchState extends State<_BiometricSwitch> {
  bool? _on;

  @override
  void initState() {
    super.initState();
    widget.manager.biometricEnabled.then((v) => mounted ? setState(() => _on = v) : null);
  }

  @override
  Widget build(BuildContext context) => SwitchListTile(
        title: const Text('Unlock with fingerprint or face'),
        subtitle: const Text('Your PIN still works. The phone checks your fingerprint or face; this app never stores it.'),
        value: _on ?? false,
        onChanged: _on == null
            ? null
            : (want) async {
                if (want) {
                  final ok = await widget.manager.enableBiometric();
                  if (mounted) setState(() => _on = ok);
                } else {
                  await widget.manager.disableBiometric();
                  if (mounted) setState(() => _on = false);
                }
              },
      );
}

class _Ready extends StatelessWidget {
  const _Ready({required this.manager});

  final OfflineManager manager;

  String _when(DateTime? d) => d == null ? 'never' : '${d.toLocal().year}-${d.toLocal().month.toString().padLeft(2, '0')}-${d.toLocal().day.toString().padLeft(2, '0')} ${d.toLocal().hour.toString().padLeft(2, '0')}:${d.toLocal().minute.toString().padLeft(2, '0')}';

  @override
  Widget build(BuildContext context) {
    final patients = manager.data.patients.values.toList()..sort((a, b) => '${a['last_name']}${a['first_name']}'.compareTo('${b['last_name']}${b['first_name']}'));
    final registering = [for (final o in manager.data.outbox) if (o.type == 'patient.register' && o.status == 'pending') o];
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Card(
          child: Padding(
            padding: const EdgeInsets.all(16),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text('Last synced: ${_when(manager.data.lastSyncAt)}'),
                Text('Usable until: ${_when(manager.validUntil)}'),
                const SizedBox(height: 4),
                Text('${manager.unsentCount} item(s) waiting to be sent'),
                if (manager.needsAttentionCount > 0) Text('${manager.needsAttentionCount} need your attention', style: TextStyle(color: Theme.of(context).colorScheme.error, fontWeight: FontWeight.w600)),
              ],
            ),
          ),
        ),
        const SizedBox(height: 8),
        Row(children: [
          Expanded(child: FilledButton.icon(onPressed: manager.busy ? null : manager.syncNow, icon: const Icon(Icons.sync), label: const Text('Sync now'))),
          const SizedBox(width: 8),
          OutlinedButton(onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => OutboxScreen(manager: manager))), child: const Text('Outbox')),
        ]),
        FutureBuilder<bool>(
          future: Future.wait([manager.biometricEnabled, manager.biometric.available]).then((v) => v[0] || v[1]),
          builder: (context, snap) => snap.data == true ? _BiometricSwitch(manager: manager) : const SizedBox.shrink(),
        ),
        if (manager.lastReport != null && !manager.lastReport!.clean)
          Padding(
            padding: const EdgeInsets.only(top: 8),
            child: Text(manager.lastReport!.offline ? 'No connection: nothing was lost, it will be sent when you are online.' : (manager.lastReport!.problem ?? ''), style: const TextStyle(fontStyle: FontStyle.italic)),
          ),
        if (manager.session.can('patients.register'))
          Padding(
            padding: const EdgeInsets.only(top: 8),
            child: OutlinedButton.icon(
              onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => OfflineRegisterScreen(manager: manager))),
              icon: const Icon(Icons.person_add_alt_1_outlined),
              label: const Text('Register new patient'),
            ),
          ),
        if (manager.data.results.isNotEmpty)
          Card(
            margin: const EdgeInsets.only(top: 12),
            color: Theme.of(context).colorScheme.primaryContainer,
            child: Padding(
              padding: const EdgeInsets.all(12),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  const Text('Done (last 24 hours)', style: TextStyle(fontWeight: FontWeight.w600)),
                  for (final r in manager.data.results.reversed.take(8)) Text('• ${r.text}'),
                ],
              ),
            ),
          ),
        if (registering.isNotEmpty) ...[
          const SizedBox(height: 16),
          Text('Waiting to be registered (${registering.length})', style: Theme.of(context).textTheme.titleMedium),
          for (final o in registering)
            ListTile(
              contentPadding: EdgeInsets.zero,
              leading: const Icon(Icons.person_add_alt_1_outlined),
              title: Text(o.patientName ?? 'New patient'),
              subtitle: Text('Born ${o.payload['date_of_birth']} · no MRN yet'),
            ),
        ],
        OfflineAppointments(manager: manager),
        const SizedBox(height: 16),
        Text('Patients on this phone (${patients.length})', style: Theme.of(context).textTheme.titleMedium),
        if (patients.isEmpty) const Padding(padding: EdgeInsets.only(top: 8), child: Text('Nobody is on today\'s list for this facility yet.')),
        for (final p in patients)
          ListTile(
            contentPadding: EdgeInsets.zero,
            title: Text('${p['first_name']} ${p['last_name']}'),
            subtitle: Text('${p['mrn']}${(p['allergies'] as List?)?.isNotEmpty == true ? ' · ALLERGIES: ${(p['allergies'] as List).map((a) => a['allergen']).join(', ')}' : ''}'),
            // Only people who may record vital signs get the vitals screen; the server refuses anyone else's readings anyway.
            trailing: manager.session.can('vitals.record') ? const Icon(Icons.monitor_heart_outlined) : null,
            onTap: manager.session.can('vitals.record') ? () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => OfflineVitalsScreen(manager: manager, patientId: p['id'] as String))) : null,
          ),
        const SizedBox(height: 16),
        Row(mainAxisAlignment: MainAxisAlignment.spaceBetween, children: [
          TextButton.icon(onPressed: manager.lock, icon: const Icon(Icons.lock_outline), label: const Text('Lock now')),
          TextButton(
            onPressed: () async {
              final unsent = manager.unsentCount + manager.needsAttentionCount;
              final ok = await showDialog<bool>(
                context: context,
                builder: (_) => AlertDialog(
                  title: const Text('Remove offline data?'),
                  content: Text(unsent == 0 ? 'All patient data and the PIN are erased from this phone.' : 'You have $unsent reading(s) that have not been accepted by the server. They will be LOST. Sync first if you can.'),
                  actions: [TextButton(onPressed: () => Navigator.pop(context, false), child: const Text('Cancel')), FilledButton(onPressed: () => Navigator.pop(context, true), child: const Text('Erase'))],
                ),
              );
              if (ok == true) await manager.wipeAll(reason: 'Offline data was erased from this phone.');
            },
            child: const Text('Remove from this phone'),
          ),
        ]),
      ],
    );
  }
}

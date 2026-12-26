import 'dart:async';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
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
          body: ScreenList(
            children: [
              if (m.busy) const Padding(padding: EdgeInsets.only(bottom: 12), child: LinearProgressIndicator()),
              if (m.message != null) ...[ErrorBanner(m.message!), const SizedBox(height: 12)],
              switch (m.state) {
                OfflineState.unsupported => const Empty(icon: Icons.phonelink_off_outlined, title: 'Not in a browser', text: 'Offline mode is only available in the phone app. A browser has no safe place to keep patient data.'),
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

/// Where the phone is in setting up offline work.
class _Step extends StatelessWidget {
  const _Step(this.icon, this.title);

  final IconData icon;
  final String title;

  @override
  Widget build(BuildContext context) => Padding(padding: const EdgeInsets.only(bottom: 12), child: TitleRow(leading: ToneIcon(icon, SaloraColors.brand), title: title));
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
        const Panel(children: [
          _Step(Icons.cloud_off_outlined, 'Work without a connection'),
          Text('Record vital signs, register new patients and check in appointments when the network is down. What you save is sent when you are online again.'),
          IconLine(Icons.lock_outline, 'Keeps today\'s patients for ONE facility on this phone, encrypted and behind a PIN.'),
          IconLine(Icons.delete_outline, 'Patient data is erased if an administrator removes the phone, after too many wrong PINs, when you sign out, or if it stays offline for more than 3 days.'),
        ]),
        if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
        TextField(controller: _name, decoration: const InputDecoration(labelText: 'Name for this phone')),
        const SizedBox(height: 14),
        if (_facilities == null && _error == null) const Center(child: CircularProgressIndicator()),
        if (_facilities != null)
          DropdownButtonFormField<String>(
            value: _facility,
            isExpanded: true,
            decoration: const InputDecoration(labelText: 'Facility'),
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
  Widget build(BuildContext context) => Panel(children: [
        const _Step(Icons.hourglass_empty, 'Waiting for approval'),
        const Text('Someone else with permission to manage devices must approve this phone. You cannot approve your own.'),
        const SizedBox(height: 16),
        SizedBox(width: double.infinity, child: FilledButton(onPressed: manager.busy ? null : manager.checkApproval, child: const Text('Check again'))),
      ]);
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
  Widget build(BuildContext context) => Panel(children: [
        const _Step(Icons.pin_outlined, 'Choose a PIN'),
        const Text('6 digits. You will need it to open patient data on this phone. After 5 wrong tries the data is erased. If you forget it, the data must be erased and loaded again.'),
        const SizedBox(height: 16),
        if (_error != null) ...[ErrorBanner(_error!), const SizedBox(height: 12)],
        TextField(controller: _a, obscureText: true, keyboardType: TextInputType.number, maxLength: 6, decoration: const InputDecoration(labelText: 'PIN')),
        const SizedBox(height: 8),
        TextField(controller: _b, obscureText: true, keyboardType: TextInputType.number, maxLength: 6, decoration: const InputDecoration(labelText: 'Repeat PIN')),
        const SizedBox(height: 12),
        SizedBox(
          width: double.infinity,
          child: FilledButton(
            onPressed: () async {
              if (_a.text != _b.text) return setState(() => _error = 'The two PINs are different.');
              setState(() => _error = null);
              await widget.manager.setPin(_a.text);
              if (widget.manager.state == OfflineState.mustSync) await widget.manager.syncNow();
            },
            child: const Text('Save PIN and load today\'s patients', textAlign: TextAlign.center),
          ),
        ),
      ]);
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
  Widget build(BuildContext context) => Panel(children: [
        const _Step(Icons.lock_outline, 'Locked'),
        TextField(
          controller: _pin,
          obscureText: true,
          autofocus: true,
          keyboardType: TextInputType.number,
          maxLength: 6,
          textAlign: TextAlign.center,
          style: const TextStyle(fontSize: 24, letterSpacing: 8),
          onSubmitted: (_) => _go(),
          decoration: const InputDecoration(labelText: 'PIN'),
        ),
        const SizedBox(height: 8),
        SizedBox(width: double.infinity, child: FilledButton(onPressed: _go, child: const Text('Unlock'))),
        FutureBuilder<bool>(
          future: widget.manager.biometricEnabled,
          builder: (context, snap) => snap.data == true
              ? Padding(padding: const EdgeInsets.only(top: 8), child: SizedBox(width: double.infinity, child: OutlinedButton.icon(onPressed: widget.manager.unlockWithBiometric, icon: const Icon(Icons.fingerprint), label: Text(tr(context).useBiometric))))
              : const SizedBox.shrink(),
        ),
      ]);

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
  Widget build(BuildContext context) => Panel(children: [
        _Step(Icons.sync, manager.data.hasWorkingSet ? 'Connect to refresh' : 'Load today\'s patients'),
        Text(manager.data.hasWorkingSet
            ? 'The data on this phone is more than 3 days old, so it is not shown. Connect to the internet and sync to continue. Readings you saved are kept and will be sent.'
            : 'Connect to the internet and sync to load the patients for today.'),
        const SizedBox(height: 16),
        SizedBox(width: double.infinity, child: FilledButton(onPressed: manager.busy ? null : manager.syncNow, child: const Text('Sync now'))),
        Center(child: TextButton(onPressed: manager.lock, child: const Text('Lock'))),
      ]);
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
    final mayRecord = manager.session.can('vitals.record');
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Panel(children: [
          Text('${manager.unsentCount} item(s) waiting to be sent', style: Theme.of(context).textTheme.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
          if (manager.needsAttentionCount > 0) Padding(padding: const EdgeInsets.only(top: 8), child: Pill('${manager.needsAttentionCount} need your attention', SaloraColors.red, icon: Icons.warning_amber_rounded)),
          IconLine(Icons.sync, 'Last synced: ${_when(manager.data.lastSyncAt)}'),
          IconLine(Icons.schedule, 'Usable until: ${_when(manager.validUntil)}'),
          const SizedBox(height: 16),
          Pair(
            SizedBox(width: double.infinity, child: FilledButton.icon(onPressed: manager.busy ? null : manager.syncNow, icon: const Icon(Icons.sync), label: const Text('Sync now'))),
            SizedBox(width: double.infinity, child: OutlinedButton(onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => OutboxScreen(manager: manager))), child: const Text('Outbox'))),
          ),
        ]),
        if (manager.lastReport != null && !manager.lastReport!.clean)
          Notice(manager.lastReport!.offline ? 'No connection: nothing was lost, it will be sent when you are online.' : (manager.lastReport!.problem ?? ''), icon: Icons.cloud_off_outlined, tone: SaloraColors.amber),
        if (manager.session.can('patients.register'))
          Padding(
            padding: const EdgeInsets.only(bottom: 12),
            child: OutlinedButton.icon(
              onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => OfflineRegisterScreen(manager: manager))),
              icon: const Icon(Icons.person_add_alt_1_outlined),
              label: const Text('Register new patient'),
            ),
          ),
        if (manager.data.results.isNotEmpty)
          Panel(color: SaloraColors.brandSoft, children: [
            const PanelTitle('Done (last 24 hours)'),
            for (final r in manager.data.results.reversed.take(8)) Text('• ${r.text}'),
          ]),
        if (registering.isNotEmpty) ...[
          Heading('Waiting to be registered (${registering.length})'),
          for (final o in registering) RowCard(leading: Initials(o.patientName ?? 'New patient', person: true), title: o.patientName ?? 'New patient', text: 'Born ${o.payload['date_of_birth']} · no MRN yet'),
        ],
        OfflineAppointments(manager: manager),
        Heading('Patients on this phone (${patients.length})'),
        if (patients.isEmpty) const Empty(icon: Icons.people_alt_outlined, title: 'Nobody is on today\'s list for this facility yet.'),
        for (final p in patients)
          RowCard(
            leading: Initials('${p['first_name']} ${p['last_name']}', person: true),
            title: '${p['first_name']} ${p['last_name']}',
            text: '${p['mrn']}',
            pills: [if ((p['allergies'] as List?)?.isNotEmpty == true) Pill('ALLERGIES: ${(p['allergies'] as List).map((a) => a['allergen']).join(', ')}', SaloraColors.red, icon: Icons.warning_amber_rounded)],
            // Only people who may record vital signs get the vitals screen; the server refuses anyone else's readings anyway.
            trailing: mayRecord ? const Icon(Icons.monitor_heart_outlined, color: SaloraColors.brand) : null,
            onTap: mayRecord ? () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => OfflineVitalsScreen(manager: manager, patientId: p['id'] as String))) : null,
          ),
        const SizedBox(height: 8),
        FutureBuilder<bool>(
          future: Future.wait([manager.biometricEnabled, manager.biometric.available]).then((v) => v[0] || v[1]),
          builder: (context, snap) => snap.data == true ? Card(margin: const EdgeInsets.only(bottom: 8), clipBehavior: Clip.antiAlias, child: _BiometricSwitch(manager: manager)) : const SizedBox.shrink(),
        ),
        Wrap(alignment: WrapAlignment.spaceBetween, children: [
          TextButton.icon(onPressed: manager.lock, icon: const Icon(Icons.lock_outline), label: const Text('Lock now')),
          TextButton(
            style: TextButton.styleFrom(foregroundColor: SaloraColors.red),
            onPressed: () async {
              final unsent = manager.unsentCount + manager.needsAttentionCount;
              final ok = await showDialog<bool>(
                context: context,
                builder: (context) => AlertDialog(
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

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/session.dart';
import '../../core/ui.dart';
import '../vitals/vitals_screen.dart' show stamp;
import 'pharmacy_repository.dart';
import 'prescription_screen.dart';

/// Prescriptions waiting for the pharmacy: first a pharmacist's check, then dispensing.
class PharmacyQueueScreen extends StatefulWidget {
  const PharmacyQueueScreen({super.key, this.repository});

  final PharmacyRepository? repository;

  @override
  State<PharmacyQueueScreen> createState() => _PharmacyQueueScreenState();
}

class _PharmacyQueueScreenState extends State<PharmacyQueueScreen> {
  String _status = 'issued';
  List<PrescriptionRow>? _items;
  String? _error;
  int _loadId = 0;

  PharmacyRepository get _repo => widget.repository ?? PharmacyRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    final mine = ++_loadId;
    setState(() {
      _error = null;
      _items = null;
    });
    try {
      final list = await _repo.queue(status: _status);
      if (mounted && mine == _loadId) setState(() => _items = list);
    } catch (e) {
      if (mounted && mine == _loadId) setState(() => _error = e is Exception ? friendlyError(e) : 'Something went wrong.');
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Pharmacy')),
      body: ScreenList(
        wide: true,
        onRefresh: _load,
        children: [
          Choices(
            options: const [('issued', 'To check'), ('verified', 'Ready to dispense')],
            value: _status,
            onChanged: (v) {
              setState(() => _status = v);
              _load();
            },
          ),
          if (_error != null) ErrorBanner(_error!),
          if (_items == null && _error == null) const Placeholders(),
          if (_items != null && _items!.isEmpty) Empty(icon: Icons.local_pharmacy_outlined, title: _status == 'issued' ? 'Nothing is waiting to be checked.' : 'Nothing is ready to dispense.'),
          Rows(titleHead: 'Patient', stateHead: 'Medicines', children: [
          for (final r in _items ?? const <PrescriptionRow>[])
            RowCard(
              leading: Initials(r.patientName ?? 'Patient', person: true),
              title: r.patientName ?? 'Patient',
              text: [if (r.mrn != null) r.mrn!, if (r.createdAt != null) stamp(r.createdAt!)].join(' · '),
              pills: [Pill('${r.itemCount} item(s)', SaloraColors.green, icon: Icons.medication_outlined)],
              onTap: () async {
                await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => PrescriptionScreen(prescriptionId: r.id, repository: widget.repository)));
                if (mounted) await _load();
              },
            ),
          ]),
        ],
      ),
    );
  }
}

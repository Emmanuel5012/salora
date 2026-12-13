import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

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
      body: Column(
        children: [
          Padding(
            padding: const EdgeInsets.all(12),
            child: SegmentedButton<String>(
              segments: const [ButtonSegment(value: 'issued', label: Text('To check')), ButtonSegment(value: 'verified', label: Text('Ready to dispense'))],
              selected: {_status},
              onSelectionChanged: (s) {
                setState(() => _status = s.first);
                _load();
              },
            ),
          ),
          Expanded(
            child: RefreshIndicator(
              onRefresh: _load,
              child: ListView(
                children: [
                  if (_error != null) Padding(padding: const EdgeInsets.all(12), child: ErrorBanner(_error!)),
                  if (_items == null && _error == null) const Padding(padding: EdgeInsets.all(24), child: Center(child: CircularProgressIndicator())),
                  if (_items != null && _items!.isEmpty) Padding(padding: const EdgeInsets.all(24), child: Center(child: Text(_status == 'issued' ? 'Nothing is waiting to be checked.' : 'Nothing is ready to dispense.'))),
                  for (final r in _items ?? const <PrescriptionRow>[])
                    ListTile(
                      leading: const Icon(Icons.medication_outlined),
                      title: Text(r.patientName ?? 'Patient'),
                      subtitle: Text('${r.mrn ?? ''}${r.mrn == null ? '' : ' · '}${r.itemCount} item(s)${r.createdAt == null ? '' : ' · ${stamp(r.createdAt!)}'}'),
                      trailing: const Icon(Icons.chevron_right),
                      onTap: () async {
                        await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => PrescriptionScreen(prescriptionId: r.id, repository: widget.repository)));
                        if (mounted) await _load();
                      },
                    ),
                ],
              ),
            ),
          ),
        ],
      ),
    );
  }
}

import 'dart:async';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/session.dart';
import '../../core/ui.dart';
import 'patient_detail_screen.dart';
import 'patient_repository.dart';
import 'register_patient_screen.dart';

class PatientSearchScreen extends StatefulWidget {
  const PatientSearchScreen({super.key, this.repository, this.pickMode = false});

  /// When true, tapping a result returns it to the caller instead of opening the patient.
  final bool pickMode;

  /// Tests inject a repository; the app builds one from the session.
  final PatientRepository? repository;

  @override
  State<PatientSearchScreen> createState() => _PatientSearchScreenState();
}

class _PatientSearchScreenState extends State<PatientSearchScreen> {
  final _controller = TextEditingController();
  Timer? _debounce;
  List<PatientSummary> _results = const [];
  bool _loading = false;
  bool _searched = false;
  String? _error;
  int _generation = 0;

  PatientRepository get _repo => widget.repository ?? PatientRepository(context.read<Session>().api);

  @override
  void dispose() {
    _debounce?.cancel();
    _controller.dispose();
    super.dispose();
  }

  void _onChanged(String text) {
    _debounce?.cancel();
    if (text.trim().length < 2) {
      setState(() {
        _results = const [];
        _searched = false;
        _error = null;
      });
      return;
    }
    _debounce = Timer(const Duration(milliseconds: 350), () => _search(text));
  }

  Future<void> _search(String text) async {
    final generation = ++_generation;      // a slow older answer must never overwrite a newer one
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final r = await _repo.search(text);
      if (!mounted || generation != _generation) return;
      setState(() {
        _results = r;
        _searched = true;
      });
    } catch (e) {
      if (mounted && generation == _generation) setState(() => _error = friendlyError(e));
    } finally {
      if (mounted && generation == _generation) setState(() => _loading = false);
    }
  }

  /// Whether the signed-in person may register patients. A screen shown without a session (some tests) offers nothing.
  bool _mayRegister(BuildContext context) {
    try {
      return Provider.of<Session>(context).can('patients.register');
    } on ProviderNotFoundException {
      return false;
    }
  }

  @override
  Widget build(BuildContext context) {
    final today = DateTime.now();
    return Scaffold(
      appBar: AppBar(title: Text(widget.pickMode ? 'Choose a patient' : 'Patients')),
      // Registering is for people who may register; the server enforces it too. Not offered while choosing a patient for something else.
      floatingActionButton: !widget.pickMode && _mayRegister(context)
          ? FloatingActionButton.extended(
              onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => RegisterPatientScreen(repository: widget.repository))),
              icon: const Icon(Icons.person_add_alt_1),
              label: const Text('Register'),
            )
          : null,
      body: Column(
        children: [
          Padding(
            padding: const EdgeInsets.all(12),
            child: TextField(
              controller: _controller,
              autofocus: true,
              textInputAction: TextInputAction.search,
              onChanged: _onChanged,
              onSubmitted: (v) => v.trim().length >= 2 ? _search(v) : null,
              decoration: const InputDecoration(prefixIcon: Icon(Icons.search), labelText: 'Name, MRN or phone number', border: OutlineInputBorder()),
            ),
          ),
          if (_loading) const LinearProgressIndicator(),
          if (_error != null) Padding(padding: const EdgeInsets.symmetric(horizontal: 12), child: ErrorBanner(_error!)),
          Expanded(
            child: _results.isEmpty
                ? Center(child: Text(_searched ? 'No matching patients.' : 'Type at least 2 characters to search.'))
                : ListView.separated(
                    itemCount: _results.length,
                    separatorBuilder: (_, __) => const Divider(height: 1),
                    itemBuilder: (context, i) {
                      final p = _results[i];
                      final age = p.ageOn(today);
                      return ListTile(
                        title: Text(p.name),
                        subtitle: Text('${p.mrn} · ${p.sex}${age == null ? '' : ' · $age y'}${p.status == 'active' ? '' : ' · ${p.status}'}'),
                        trailing: const Icon(Icons.chevron_right),
                        onTap: () => widget.pickMode
                            ? Navigator.of(context).pop(p)
                            : Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => PatientDetailScreen(patient: p, repository: widget.repository))),
                      );
                    },
                  ),
          ),
        ],
      ),
    );
  }
}

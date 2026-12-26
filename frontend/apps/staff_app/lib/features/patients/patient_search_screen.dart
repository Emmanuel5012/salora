import 'dart:async';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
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
    return WorkScreen(
      title: widget.pickMode ? 'Choose a patient' : 'Patients',
      icon: Icons.person_add_alt_1,
      label: 'Register',
      // Registering is for people who may register; the server enforces it too. Not offered while choosing a patient for something else.
      onPressed: !widget.pickMode && _mayRegister(context) ? () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => RegisterPatientScreen(repository: widget.repository))) : null,
      body: ScreenList(
        wide: true,
        underButton: true,
        children: [
          TextField(
            controller: _controller,
            autofocus: true,
            textInputAction: TextInputAction.search,
            onChanged: _onChanged,
            onSubmitted: (v) => v.trim().length >= 2 ? _search(v) : null,
            decoration: const InputDecoration(prefixIcon: Icon(Icons.search), labelText: 'Name, MRN or phone number'),
          ),
          SizedBox(height: 16, child: _loading ? const Align(alignment: Alignment.bottomCenter, child: LinearProgressIndicator()) : null),
          if (_error != null) Padding(padding: const EdgeInsets.symmetric(vertical: 12), child: ErrorBanner(_error!)),
          if (_results.isEmpty && _error == null)
            _searched
                ? const Empty(icon: Icons.person_search_outlined, title: 'No matching patients.', text: 'Check the spelling, or search by MRN or phone number.')
                : const Empty(icon: Icons.search, title: 'Type at least 2 characters to search.'),
          Rows(titleHead: 'Patient', stateHead: _results.any((p) => p.status.isNotEmpty && p.status != 'active') ? 'State' : '', children: [
          for (final p in _results)
            RowCard(
              leading: Initials(p.name, person: true),
              title: p.name,
              text: [p.mrn, if (p.sex.isNotEmpty) p.sex, if (p.ageOn(today) != null) '${p.ageOn(today)} y'].join(' · '),
              pills: [if (p.status.isNotEmpty && p.status != 'active') Pill(p.status, SaloraColors.red)],
              onTap: () => widget.pickMode
                  ? Navigator.of(context).pop(p)
                  : Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => PatientDetailScreen(patient: p, repository: widget.repository))),
            ),
          ]),
        ],
      ),
    );
  }
}

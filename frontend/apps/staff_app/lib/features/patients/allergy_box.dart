import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import 'patient_repository.dart';

/// What a patient is allergic to, wherever something may be given or prescribed next. It always says where it stands: checking, none recorded, the list,
/// or that it could not be read. An empty place could be mistaken for "none". Nothing is shown, or asked, for a role that may not read the history.
class AllergyBox extends StatefulWidget {
  const AllergyBox(this.patientId, {super.key, this.repository, this.givingMedicine = false});

  final String patientId;

  /// On a page where a medicine is about to be approved or given: says what the server's check cannot see (ADR-025), so that "no warning" is not
  /// taken for "safe".
  final bool givingMedicine;
  final PatientRepository? repository;

  @override
  State<AllergyBox> createState() => _AllergyBoxState();
}

/// Kept while the page is open: scrolling away and back must not turn a known allergy into "Checking…" again.
class _AllergyBoxState extends State<AllergyBox> with AutomaticKeepAliveClientMixin {
  @override
  bool get wantKeepAlive => true;

  List<Allergy>? _list;
  Object? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final session = context.read<Session>();
    if (!session.can('patient-history.view')) return;
    try {
      final list = await (widget.repository ?? PatientRepository(session.api)).allergies(widget.patientId);
      if (mounted) setState(() => _list = list);
    } catch (e) {
      if (mounted) setState(() => _error = e);
    }
  }

  @override
  Widget build(BuildContext context) {
    super.build(context);
    if (!context.watch<Session>().can('patient-history.view')) return const SizedBox();
    if (_error != null) return Notice('Allergies could not be loaded: ${friendlyError(_error!)}', icon: Icons.warning_amber_rounded, tone: SaloraColors.amber);
    final list = _list;
    if (list == null || list.isEmpty) return Panel(children: [const PanelTitle('Allergies'), Text(list == null ? 'Checking…' : 'None recorded')]);
    return Panel(color: SaloraColors.redSoft, children: [
      const PanelTitle('Allergies'),
      for (final a in list) IconLine(Icons.warning_amber_rounded, '${a.allergen} (${a.severity.replaceAll('_', ' ')})', tone: SaloraColors.red),
      if (widget.givingMedicine)
        const Padding(
          padding: EdgeInsets.only(top: 8),
          child: Text('The automatic check compares names and ingredients only. It does not know related medicines, so compare this list with the prescription yourself.'),
        ),
    ]);
  }
}

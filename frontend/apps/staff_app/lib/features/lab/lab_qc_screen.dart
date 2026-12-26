import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../appointments/appointment_repository.dart';
import '../vitals/vitals_screen.dart' show stamp;
import 'lab_repository.dart';

/// The checks of the laboratory's own methods, newest first. Patient results wait until the last check of what they measure has passed.
class LabQcScreen extends StatefulWidget {
  const LabQcScreen({super.key, this.repository});

  final LabRepository? repository;

  @override
  State<LabQcScreen> createState() => _LabQcScreenState();
}

class _LabQcScreenState extends State<LabQcScreen> {
  List<LabQcRun>? _runs;
  String? _error;
  ({String parameter, bool passed})? _last;

  LabRepository get _repo => widget.repository ?? LabRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    setState(() => _error = null);
    try {
      final list = await _repo.qcRuns();
      if (mounted) setState(() => _runs = list);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _record() async {
    final done = await recordQcRun(context, _repo);
    if (done == null || !mounted) return;
    setState(() => _last = done);
    await _load();
  }

  @override
  Widget build(BuildContext context) => WorkScreen(
        title: 'Quality control',
        icon: Icons.add,
        label: 'Record a control',
        onPressed: _record,
        body: ScreenList(wide: true, underButton: true, onRefresh: _load, children: [
          if (_last != null) qcNotice(_last!),
          if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
          if (_runs == null && _error == null) const Placeholders(),
          if (_runs != null && _runs!.isEmpty) const Empty(icon: Icons.rule, title: 'No controls have been recorded yet.', text: 'Patient results can be entered once the control for what they measure has passed.'),
          Rows(titleHead: 'Measured', stateHead: 'Outcome', children: [
            for (final r in _runs ?? const <LabQcRun>[])
              RowCard(
                edge: r.passed ? null : SaloraColors.red,
                title: r.parameter,
                text: [
                  r.type == 'numeric' ? '${[r.measured, r.unit].where((w) => w.isNotEmpty).join(' ')}, limits ${r.low} to ${r.high}' : (r.passed ? 'Gave the expected answer' : 'Did not give the expected answer'),
                  [if (r.level.isNotEmpty && r.type == 'numeric') '${r.level[0].toUpperCase()}${r.level.substring(1)} control', if (r.lot.isNotEmpty) 'lot ${r.lot}', if (r.at != null) stamp(r.at!), if (r.by.isNotEmpty) r.by].join(' · '),
                ].join('\n'),
                pills: [r.passed ? const Pill('Passed', SaloraColors.green, icon: Icons.check) : const Pill('Failed', SaloraColors.red, icon: Icons.close)],
              ),
          ]),
        ]),
      );
}

/// What a control means for the patients whose results wait for it.
Notice qcNotice(({String parameter, bool passed}) r) => r.passed
    ? Notice('The control for ${r.parameter} passed. Results can be entered.')
    : Notice('The control for ${r.parameter} was outside its limits. Patient results for it stay blocked until a control passes.', icon: Icons.warning_amber_rounded, tone: SaloraColors.red);

/// Records a control, for [parameter] at [facilityId] when they are known. Null when nothing was recorded.
Future<({String parameter, bool passed})?> recordQcRun(BuildContext context, LabRepository repository, {LabParameter? parameter, String? facilityId}) =>
    showDialog(context: context, barrierDismissible: false, builder: (_) => _QcDialog(repository: repository, parameter: parameter, facilityId: facilityId));

class _QcDialog extends StatefulWidget {
  const _QcDialog({required this.repository, this.parameter, this.facilityId});

  final LabRepository repository;
  final LabParameter? parameter;
  final String? facilityId;

  @override
  State<_QcDialog> createState() => _QcDialogState();
}

class _QcDialogState extends State<_QcDialog> with Busy {
  final _form = GlobalKey<FormState>();
  final _lot = TextEditingController(), _measured = TextEditingController(), _low = TextEditingController(), _high = TextEditingController();
  late LabParameter? _parameter = widget.parameter;
  late String? _facility = widget.facilityId;
  List<(String, LabParameter)>? _all;
  List<FacilityInfo> _facilities = const [];
  String _level = 'normal';
  bool? _expected;

  @override
  void initState() {
    super.initState();
    if (widget.parameter == null) WidgetsBinding.instance.addPostFrameCallback((_) => _lists());
  }

  @override
  void dispose() {
    for (final c in [_lot, _measured, _low, _high]) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _lists() => run(() async {
        final tests = await widget.repository.catalogue();
        final places = await AppointmentRepository(widget.repository.api).facilities();
        _all = [for (final t in tests) for (final p in t.parameters) (t.test == p.name ? p.name : '${t.test}: ${p.name}', p)];
        _facilities = places;
        _facility = places.length == 1 ? places.first.id : null;
      });

  double? _n(TextEditingController c) => double.tryParse(c.text.trim());

  Future<void> _save() async {
    if (!_form.currentState!.validate()) return;
    final p = _parameter!;
    final words = p.type != 'numeric';
    if (words && _expected == null) return setState(() => problem = 'Say whether the control gave the expected answer.');
    bool? passed;
    // A test read in words has no measured number: 1 out of an expected 1 stands for "as expected".
    await run(() async => passed = await widget.repository.recordQc(
          facilityId: _facility!,
          parameterId: p.id,
          level: _level,
          lot: _lot.text.trim(),
          measured: words ? (_expected! ? 1 : 0) : _n(_measured)!,
          low: words ? 1 : _n(_low)!,
          high: words ? 1 : _n(_high)!,
        ));
    if (passed != null && mounted) Navigator.pop(context, (parameter: p.name, passed: passed!));
  }

  Widget _number(TextEditingController c, String label, {String? Function(double)? also}) => Padding(
        padding: const EdgeInsets.only(bottom: 12),
        child: TextFormField(
          controller: c,
          keyboardType: const TextInputType.numberWithOptions(decimal: true, signed: true),
          textInputAction: TextInputAction.next,
          decoration: InputDecoration(labelText: (_parameter?.unit ?? '').isEmpty ? label : '$label (${_parameter!.unit})'),
          validator: (_) {
            final n = _n(c);
            return n == null ? 'Enter a number' : also?.call(n);
          },
        ),
      );

  @override
  Widget build(BuildContext context) {
    final p = _parameter;
    final ready = widget.parameter != null || _all != null;
    return AlertDialog(
      scrollable: true,
      title: Text(widget.parameter == null ? 'Record a control' : 'Control for ${p!.name}'),
      content: SizedBox(
        width: 460,
        child: Form(
          key: _form,
          child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            problemBanner(),
            if (!ready && busy) const Padding(padding: EdgeInsets.all(24), child: Center(child: CircularProgressIndicator())),
            if (ready) ...[
              if (_facilities.length > 1)
                Padding(
                  padding: const EdgeInsets.only(bottom: 12),
                  child: DropdownButtonFormField<String>(
                    value: _facility,
                    isExpanded: true,
                    decoration: const InputDecoration(labelText: 'Facility'),
                    items: [for (final f in _facilities) DropdownMenuItem(value: f.id, child: Text(f.name, overflow: TextOverflow.ellipsis))],
                    onChanged: (v) => setState(() => _facility = v),
                    validator: (v) => v == null ? 'Choose the facility' : null,
                  ),
                ),
              if (widget.parameter == null)
                Padding(
                  padding: const EdgeInsets.only(bottom: 12),
                  child: DropdownButtonFormField<LabParameter>(
                    value: p,
                    isExpanded: true,
                    decoration: const InputDecoration(labelText: 'What was measured'),
                    items: [for (final (words, q) in _all!) DropdownMenuItem(value: q, child: Text(words, overflow: TextOverflow.ellipsis))],
                    onChanged: (v) => setState(() => _parameter = v),
                    validator: (v) => v == null ? 'Choose what was measured' : null,
                  ),
                ),
              if (p != null && p.type != 'numeric') ...[
                const Text('Did the control give the expected answer?'),
                const SizedBox(height: 8),
                Choices(options: const [(true, 'Yes, as expected'), (false, 'No')], value: _expected, onChanged: (v) => setState(() => _expected = v)),
              ] else ...[
                Choices(options: const [('low', 'Low control'), ('normal', 'Normal control'), ('high', 'High control')], value: _level, onChanged: (v) => setState(() => _level = v)),
                _number(_measured, 'Measured'),
                _number(_low, 'Lowest allowed'),
                _number(_high, 'Highest allowed', also: (n) => n < (_n(_low) ?? n) ? 'Below the lowest allowed' : null),
              ],
              TextFormField(controller: _lot, maxLength: 60, decoration: const InputDecoration(labelText: 'Lot number of the control (optional)')),
            ],
          ]),
        ),
      ),
      actions: [
        TextButton(onPressed: () => Navigator.pop(context), child: const Text('Back')),
        if (!ready && !busy) FilledButton(onPressed: _lists, child: const Text('Try again')),
        if (ready) FilledButton(onPressed: busy ? null : _save, child: Text(busy ? 'Saving…' : 'Record')),
      ],
    );
  }
}

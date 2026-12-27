import 'package:flutter/material.dart';

import '../../core/parts.dart';
import '../../core/ui.dart';
import '../billing/money.dart';
import 'ward_repository.dart';

/// Setting up wards and beds, for the people who run the building. Each of these closes with the ward to show, or null when nothing was changed.

Future<String?> addWard(BuildContext context, WardRepository repository) => showDialog<String>(context: context, builder: (_) => _WardDialog(repository: repository));
Future<String?> editWard(BuildContext context, WardRepository repository, Ward ward) => showDialog<String>(context: context, builder: (_) => _WardDialog(repository: repository, ward: ward));
Future<String?> addBeds(BuildContext context, WardRepository repository, Ward ward) => showDialog<String>(context: context, builder: (_) => _BedsDialog(repository: repository, ward: ward));
Future<String?> openOrClose(BuildContext context, WardRepository repository, Ward ward) => showDialog<String>(context: context, builder: (_) => _CloseDialog(repository: repository, ward: ward));

/// "A1", "A2" … for [many] beds, going on after the highest number that is already there.
List<String> bedLabels(String letters, int many, Iterable<Bed> there) {
  final taken = [for (final b in there) if (b.label.toLowerCase().startsWith(letters.toLowerCase())) int.tryParse(b.label.substring(letters.length)) ?? 0];
  final last = taken.fold(0, (a, b) => a > b ? a : b);
  return [for (var i = 1; i <= many; i++) '$letters${last + i}'];
}

class _Frame extends StatelessWidget {
  const _Frame({required this.title, required this.yes, required this.busy, required this.onYes, required this.children});

  final String title, yes;
  final bool busy;
  final VoidCallback? onYes;
  final List<Widget> children;

  @override
  Widget build(BuildContext context) => AlertDialog(
        scrollable: true,
        title: Text(title),
        content: SizedBox(width: 420, child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: children)),
        actions: [TextButton(onPressed: busy ? null : () => Navigator.pop(context), child: const Text('Back')), FilledButton(onPressed: busy ? null : onYes, child: Text(busy ? 'Saving…' : yes))],
      );
}

class _WardDialog extends StatefulWidget {
  const _WardDialog({required this.repository, this.ward});

  final WardRepository repository;

  /// The ward to change, or null for a new one.
  final Ward? ward;

  @override
  State<_WardDialog> createState() => _WardDialogState();
}

class _WardDialogState extends State<_WardDialog> with Busy {
  late final _name = TextEditingController(text: widget.ward?.name);
  late final _price = TextEditingController(text: (widget.ward?.rateMinor ?? 0) == 0 ? '' : formatNaira(widget.ward!.rateMinor).replaceAll('₦', ''));
  String _type = 'general';
  Map<String, String> _places = const {};
  String? _place;
  bool _ready = false;

  @override
  void initState() {
    super.initState();
    widget.ward != null
        ? _ready = true
        : facilityNames(widget.repository.api).then((names) {
            if (mounted) {
              setState(() {
                _places = names;
                _place = names.length == 1 ? names.keys.first : null;
                _ready = true;
              });
            }
          }, onError: (Object e) {
            if (mounted) setState(() => problem = friendlyError(e));
          });
  }

  @override
  void dispose() {
    _name.dispose();
    _price.dispose();
    super.dispose();
  }

  bool get _priceOk => _price.text.trim().isEmpty || parseNaira(_price.text) != null;

  Future<void> _save() => run(() async {
        final name = _name.text.trim(), rate = parseNaira(_price.text), w = widget.ward;
        final id = w == null ? await widget.repository.addWard(facilityId: _place!, name: name, type: _type, rateMinor: rate) : w.id;
        if (w != null) await widget.repository.changeWard(w.id, {'name': name, 'daily_rate_minor': rate});
        if (mounted) Navigator.pop(context, id);
      });

  @override
  Widget build(BuildContext context) => _Frame(
        title: widget.ward == null ? 'Add a ward' : 'Name and price',
        yes: widget.ward == null ? 'Add the ward' : 'Save',
        busy: busy,
        onYes: !_ready || _name.text.trim().isEmpty || !_priceOk || (widget.ward == null && _place == null) ? null : _save,
        children: [
          problemBanner(),
          TextField(controller: _name, autofocus: true, maxLength: 100, onChanged: (_) => setState(() {}), decoration: const InputDecoration(labelText: 'Name of the ward')),
          if (widget.ward == null) ...[
            if (_places.length > 1) ...[
              DropdownButtonFormField<String>(value: _place, isExpanded: true, decoration: const InputDecoration(labelText: 'Facility'), items: [for (final f in _places.entries) DropdownMenuItem(value: f.key, child: Text(f.value, overflow: TextOverflow.ellipsis))], onChanged: (v) => setState(() => _place = v)),
              const SizedBox(height: 14),
            ],
            DropdownButtonFormField<String>(value: _type, isExpanded: true, decoration: const InputDecoration(labelText: 'Kind of ward'), items: [for (final t in wardTypes) DropdownMenuItem(value: t.$1, child: Text(t.$2))], onChanged: (v) => setState(() => _type = v ?? _type)),
            const SizedBox(height: 14),
          ],
          TextField(
            controller: _price,
            keyboardType: const TextInputType.numberWithOptions(decimal: true),
            onChanged: (_) => setState(() {}),
            decoration: InputDecoration(labelText: 'Price per day in naira (optional)', helperText: 'Without a price, days in this ward are not charged. A change counts from the next day charged.', helperMaxLines: 3, errorText: _priceOk ? null : 'Write an amount, like 15000'),
          ),
        ],
      );
}

class _BedsDialog extends StatefulWidget {
  const _BedsDialog({required this.repository, required this.ward});

  final WardRepository repository;
  final Ward ward;

  @override
  State<_BedsDialog> createState() => _BedsDialogState();
}

class _BedsDialogState extends State<_BedsDialog> with Busy {
  late final _letters = TextEditingController(text: widget.ward.beds.isEmpty ? 'B' : RegExp(r'^\D*').stringMatch(widget.ward.beds.last.label));
  final _many = TextEditingController(text: '4');

  @override
  void dispose() {
    _letters.dispose();
    _many.dispose();
    super.dispose();
  }

  List<String> get _labels {
    final n = int.tryParse(_many.text.trim()) ?? 0;
    return n < 1 || n > 100 || _letters.text.trim().length > 20 ? const [] : bedLabels(_letters.text.trimLeft(), n, widget.ward.beds);
  }

  @override
  Widget build(BuildContext context) {
    final labels = _labels;
    return _Frame(
      title: 'Add beds to ${widget.ward.name}',
      yes: labels.length == 1 ? 'Add 1 bed' : 'Add ${labels.length} beds',
      busy: busy,
      onYes: labels.isEmpty
          ? null
          : () => run(() async {
                await widget.repository.addBeds(widget.ward.id, labels);
                if (context.mounted) Navigator.pop(context, widget.ward.id);
              }),
      children: [
        problemBanner(),
        TextField(controller: _many, autofocus: true, keyboardType: TextInputType.number, onChanged: (_) => setState(() {}), decoration: const InputDecoration(labelText: 'How many beds')),
        const SizedBox(height: 14),
        TextField(controller: _letters, onChanged: (_) => setState(() {}), decoration: const InputDecoration(labelText: 'Letters before the number', helperText: 'For example B, for beds B1, B2 and so on')),
        const SizedBox(height: 12),
        Text(labels.isEmpty ? 'Write a number from 1 to 100.' : labels.length == 1 ? 'This adds ${labels.first}.' : 'This adds ${labels.first} to ${labels.last}. Beds cannot be deleted later, only taken out of use.'),
      ],
    );
  }
}

class _CloseDialog extends StatefulWidget {
  const _CloseDialog({required this.repository, required this.ward});

  final WardRepository repository;
  final Ward ward;

  @override
  State<_CloseDialog> createState() => _CloseDialogState();
}

class _CloseDialogState extends State<_CloseDialog> with Busy {
  @override
  Widget build(BuildContext context) {
    final w = widget.ward;
    return _Frame(
      title: w.isActive ? 'Close ${w.name}?' : 'Open ${w.name} again?',
      yes: w.isActive ? 'Close the ward' : 'Open the ward',
      busy: busy,
      onYes: () => run(() async {
        await widget.repository.changeWard(w.id, {'is_active': !w.isActive});
        if (context.mounted) Navigator.pop(context, w.id);
      }),
      children: [problemBanner(), Text(w.isActive ? 'Nobody can be admitted to it until it is opened again. Patients in it have to be moved or discharged first.' : 'Patients can be admitted to its free beds again.')],
    );
  }
}

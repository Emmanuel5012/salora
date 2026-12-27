import 'dart:async';

import 'package:flutter/material.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import 'theatre_repository.dart';

/// Takes something from a shelf for an operation. The stock goes down with it, and the batch is kept, so that a bad batch leads to its patients.
class SupplyDialog extends StatefulWidget {
  const SupplyDialog({super.key, required this.operation, required this.repository});

  final Operation operation;
  final TheatreRepository repository;

  @override
  State<SupplyDialog> createState() => _SupplyDialogState();
}

class _SupplyDialogState extends State<SupplyDialog> with Busy {
  final _find = TextEditingController(), _much = TextEditingController(text: '1');
  List<ShelfItem>? _shelf;
  ShelfItem? _what;
  String? _error;
  Timer? _typing;
  int _asked = 0;

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _typing?.cancel();
    _find.dispose();
    _much.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    final mine = ++_asked;
    try {
      final found = await widget.repository.shelf(widget.operation.facilityId, words: _find.text.trim());
      if (mounted && mine == _asked) {
        setState(() {
          _shelf = found;
          _error = null;
        });
      }
    } catch (e) {
      if (mounted && mine == _asked) setState(() => _error = friendlyError(e));
    }
  }

  double? get _quantity => double.tryParse(_much.text.trim().replaceAll(',', '.'));

  String? get _missing {
    final w = _what, n = _quantity;
    return w == null ? 'Choose what first' : n == null || n <= 0 ? 'Say how many' : n > w.quantity ? 'Only ${amountText(w.quantity)} there' : null;
  }

  Future<void> _save() => run(() async {
        final w = _what!, n = _quantity!;
        await widget.repository.use(widget.operation.id, w, n);
        if (mounted) Navigator.pop(context, '${amountText(n)} ${w.unit} ${w.name}: taken from ${w.location}.');
      });

  @override
  Widget build(BuildContext context) {
    final shelf = _shelf, w = _what;
    return FormDialog(title: 'Take from the shelves', yes: _missing ?? 'Take it', busy: busy, onYes: _missing != null ? null : _save, children: [
      problemBanner(),
      if (w == null) ...[
        TextField(
          controller: _find,
          decoration: const InputDecoration(labelText: 'Find', prefixIcon: Icon(Icons.search), helperText: 'Medicines come from the pharmacy and are not listed.'),
          onChanged: (_) {
            _typing?.cancel();
            _typing = Timer(const Duration(milliseconds: 350), _load);
          },
        ),
        const SizedBox(height: 8),
        if (_error != null) ErrorBanner(_error!),
        if (shelf == null && _error == null) const LoadingLines(bare: true),
        if (shelf != null && shelf.isEmpty) const Padding(padding: EdgeInsets.symmetric(vertical: 8), child: Text('Nothing like that is on a shelf here.')),
        for (final i in shelf ?? const <ShelfItem>[])
          ListTile(contentPadding: EdgeInsets.zero, title: Text(i.name), subtitle: Text('${i.location} · ${amountText(i.quantity)} ${i.unit} there'), onTap: () => setState(() => _what = i)),
      ] else ...[
        Text(w.name, style: Theme.of(context).textTheme.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
        Text('${w.location} · ${amountText(w.quantity)} ${w.unit} there'),
        TextButton(onPressed: busy ? null : () => setState(() => _what = null), child: const Text('Something else')),
        const SizedBox(height: 4),
        TextField(controller: _much, autofocus: true, keyboardType: const TextInputType.numberWithOptions(decimal: true), onChanged: (_) => setState(() {}), decoration: InputDecoration(labelText: 'How many', suffixText: w.unit)),
      ],
    ]);
  }
}

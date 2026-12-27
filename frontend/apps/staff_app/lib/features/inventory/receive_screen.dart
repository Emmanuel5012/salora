import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import 'inventory_repository.dart';
import 'stock_forms.dart';

/// One batch of one item, as it comes out of the box.
class _Batch {
  final quantity = TextEditingController(), number = TextEditingController(), expiry = TextEditingController();

  double? get many => parseAmount(quantity.text);
  bool get empty => quantity.text.trim().isEmpty && number.text.trim().isEmpty && expiry.text.trim().isEmpty;
  String get said => [quantity.text, number.text, expiry.text].map((t) => t.trim()).join('|');

  void dispose() {
    quantity.dispose();
    number.dispose();
    expiry.dispose();
  }
}

/// Goods that came on an order: what was counted, its batches and expiry dates, and where they were put. What did not come stays open on the order.
class ReceiveScreen extends StatefulWidget {
  const ReceiveScreen({super.key, required this.order, this.repository, this.now = DateTime.now});

  final BuyOrder order;
  final InventoryRepository? repository;
  final DateTime Function() now;

  @override
  State<ReceiveScreen> createState() => _ReceiveScreenState();
}

class _ReceiveScreenState extends State<ReceiveScreen> with Busy {
  late final Map<BuyLine, List<_Batch>> _lines = {for (final i in widget.order.items) if (i.open > 0) i: [_Batch()]};
  final _notes = TextEditingController();
  List<StockPlace>? _places;
  String? _place, _error;
  bool _sent = false;

  InventoryRepository get _repo => widget.repository ?? InventoryRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final all = await _repo.places();
      if (!mounted) return;
      setState(() {
        _error = null;
        _places = [for (final p in all) if (p.open && p.facilityId == widget.order.facilityId) p];
        if (_places!.length == 1) _place = _places!.first.id;
      });
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  @override
  void dispose() {
    for (final b in _lines.values.expand((b) => b)) {
      b.dispose();
    }
    _notes.dispose();
    super.dispose();
  }

  double _came(BuyLine i) => _lines[i]!.fold(0, (n, b) => n + (b.many ?? 0));

  /// What is still missing or wrong for this item, or null. Leaving an item empty is fine: it did not come.
  String? _problem(BuyLine i) {
    for (final b in _lines[i]!.where((b) => !b.empty)) {
      if (b.many == null) return 'Write how many came.';
      if (i.tracksExpiry && b.number.text.trim().isEmpty) return 'Write the batch number.';
      final date = expiryProblem(b.expiry.text, widget.now(), must: i.tracksExpiry);
      if (date != null) return date;
    }
    final came = _came(i);
    if (came > i.open + 0.0005) return 'Only ${counted(i.open, i.unit)} are still to come on this order.';
    final numbers = [for (final b in _lines[i]!) if (!b.empty) b.number.text.trim().toLowerCase()];
    return numbers.toSet().length < numbers.length ? 'The same batch is written twice.' : null;
  }

  Future<void> _save() => run(() async {
        await _repo.receive(widget.order.id, placeId: _place!, notes: _notes.text, lines: [
          for (final e in _lines.entries)
            for (final b in e.value)
              if (!b.empty) (lineId: e.key.id, quantity: b.many!, batch: b.number.text, expiry: parseExpiry(b.expiry.text)),
        ]);
        if (!mounted) return;
        final all = _lines.keys.every((i) => _came(i) >= i.open - 0.0005), place = _places!.firstWhere((p) => p.id == _place).name;
        setState(() => _sent = true);
        WidgetsBinding.instance.addPostFrameCallback((_) => Navigator.pop(context, 'The goods are in stock at $place. ${all ? 'The order is complete.' : 'The rest is still to come.'}'));
      });

  @override
  Widget build(BuildContext context) {
    final places = _places, style = Theme.of(context).textTheme;
    final some = _lines.values.any((l) => l.any((b) => !b.empty)), fine = _lines.keys.every((i) => _problem(i) == null);
    return WorkScreen(
      title: 'Receive goods',
      body: KeepTyping(
        fields: [_notes],
        also: () => !_sent && some,
        child: ScreenList(children: [
          Panel(children: [
            Text(widget.order.supplier, style: style.titleLarge?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
            Text(widget.order.number, style: style.bodyMedium?.copyWith(color: SaloraColors.muted)),
            const SizedBox(height: 6),
            const Text('Count what came and write that, not what was ordered. Leave out what did not come.'),
          ]),
          if (_error != null) ...[ErrorBanner(_error!), Align(alignment: Alignment.centerLeft, child: TextButton(onPressed: _load, child: const Text('Try again')))],
          if (places == null && _error == null) const Placeholders(),
          if (places != null && places.isEmpty) const Notice('There is no place for stock yet. Add one on the Inventory page first.', icon: Icons.place_outlined, tone: SaloraColors.amber),
          if (places != null && places.isNotEmpty) ...[
            DropdownButtonFormField<String>(value: _place, isExpanded: true, decoration: const InputDecoration(labelText: 'Where you put it'), items: [for (final p in places) DropdownMenuItem(value: p.id, child: Text(p.name, overflow: TextOverflow.ellipsis))], onChanged: (v) => setState(() => _place = v)),
            const SizedBox(height: 14),
            for (final i in _lines.keys) _item(i),
            TextField(controller: _notes, maxLength: 1000, minLines: 1, maxLines: 4, decoration: const InputDecoration(labelText: 'Note (optional)', helperText: 'For example a broken box, or the delivery note number', helperMaxLines: 2)),
            const SizedBox(height: 8),
            problemBanner(),
            FilledButton(onPressed: busy || !some || !fine || _place == null ? null : _save, child: busy ? buttonSpinner : const Text('Put into stock')),
            if (some && fine && _place == null) const Padding(padding: EdgeInsets.only(top: 8), child: Text('Choose where you put it.', style: TextStyle(color: SaloraColors.muted))),
          ],
        ]),
      ),
    );
  }

  Widget _item(BuyLine i) {
    final style = Theme.of(context).textTheme, batches = _lines[i]!, wrong = _problem(i);
    void changed() => setState(() {});
    return Panel(key: ValueKey(i.id), children: [
      Text(i.name, style: style.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
      Text('${counted(i.open, i.unit)} still to come', style: style.bodyMedium?.copyWith(color: SaloraColors.muted)),
      for (final (n, b) in batches.indexed) ...[
        const SizedBox(height: 14),
        if (batches.length > 1)
          Row(children: [
            Expanded(child: Text('Batch ${n + 1}', style: style.titleSmall)),
            if (n > 0)
              IconButton(
                tooltip: 'Leave out batch ${n + 1} of ${i.name}',
                icon: const Icon(Icons.close),
                onPressed: () {
                  setState(() => batches.remove(b));
                  WidgetsBinding.instance.addPostFrameCallback((_) => b.dispose());
                },
              ),
          ]),
        Pair(
          TextField(controller: b.quantity, keyboardType: const TextInputType.numberWithOptions(decimal: true), onChanged: (_) => changed(), decoration: InputDecoration(labelText: 'How many', suffixText: units(i.unit))),
          TextField(controller: b.number, maxLength: 60, onChanged: (_) => changed(), decoration: InputDecoration(labelText: i.tracksExpiry ? 'Batch number' : 'Batch number (if it has one)', counterText: '')),
          below: 14,
        ),
        if (i.tracksExpiry) ...[const SizedBox(height: 14), ExpiryField(controller: b.expiry, must: true, now: widget.now(), onChanged: changed)],
      ],
      if (wrong != null) Padding(padding: const EdgeInsets.only(top: 10), child: Text(wrong, style: const TextStyle(color: SaloraColors.red, fontWeight: FontWeight.w600))),
      if (_came(i) > 0 && _came(i) < i.open) Align(alignment: Alignment.centerLeft, child: TextButton.icon(icon: const Icon(Icons.add), label: const Text('Another batch of it'), onPressed: () => setState(() => batches.add(_Batch())))),
    ]);
  }
}

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../nursing/ward_part.dart' show WardPart, openPage;
import '../vitals/vitals_screen.dart' show stamp;
import '../wards/ward_repository.dart' show facilityNames;
import 'buying.dart' show AskScreen;
import 'inventory_repository.dart';
import 'inventory_screen.dart' show expiryPill, itemPills, strong;
import 'stock_forms.dart';

/// One item at one facility: how much, in which batches, where, and what happened to it.
class ItemScreen extends StatefulWidget {
  const ItemScreen({super.key, required this.itemId, required this.facilityId, this.repository, this.now = DateTime.now});

  final String itemId, facilityId;
  final InventoryRepository? repository;
  final DateTime Function() now;

  @override
  State<ItemScreen> createState() => _ItemScreenState();
}

class _ItemScreenState extends State<ItemScreen> with Busy {
  int _turn = 0;
  String? _said;
  bool _all = false;

  InventoryRepository get _repo => widget.repository ?? InventoryRepository(context.read<Session>().api);

  Future<void> _go(Future<String?> Function() open) async {
    final said = await open();
    if (said == null || !mounted) return;
    setState(() {
      _said = said;
      _turn++;
    });
  }

  Future<String?> _dialog(Widget form) => showDialog<String>(context: context, builder: (_) => form);

  /// The open places, those of this facility first. Another facility's place is written with its name.
  Future<List<({String id, String name})>> _places({required bool elsewhere}) async {
    final all = [for (final p in await _repo.places()) if (p.open) p];
    final others = elsewhere ? [for (final p in all) if (p.facilityId != widget.facilityId) p] : const <StockPlace>[];
    final names = others.isEmpty ? const <String, String>{} : await facilityNames(_repo.api);
    return [for (final p in all) if (p.facilityId == widget.facilityId) (id: p.id, name: p.name), for (final p in others) (id: p.id, name: '${names[p.facilityId] ?? 'Another facility'}: ${p.name}')];
  }

  /// The places are asked for first, so that a form never opens half empty.
  Future<void> _withPlaces(Widget Function(List<({String id, String name})>) form, {bool elsewhere = false}) async {
    List<({String id, String name})>? places;
    await run(() async => places = await _places(elsewhere: elsewhere));
    if (places == null || !mounted) return;
    if (places!.isEmpty) return setState(() => problem = 'There is no place for stock yet. Add one on the Inventory page first.');
    await _go(() => _dialog(form(places!)));
  }

  Future<void> _use(StockedItem i) async {
    if (i.active && !await ask(context, title: 'Stop using ${i.name}?', text: 'It is no longer listed and nobody is reminded to order it. What is still in stock stays in the book.', yes: 'Stop using it')) return;
    await run(() async {
      await _repo.changeItem(i.id, active: !i.active);
      if (mounted) {
        setState(() {
          _said = i.active ? '${i.name} is no longer used.' : '${i.name} is in use again.';
          _turn++;
        });
      }
    });
  }

  @override
  Widget build(BuildContext context) => WorkScreen(
        title: 'Stock item',
        actions: [IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: () => setState(() => _turn++)), const SizedBox(width: 12)],
        body: ScreenList(wide: true, onRefresh: () async => setState(() => _turn++), children: [
          if (_said != null) Notice(_said!),
          problemBanner(),
          WardPart<StockedItem>(load: () => _repo.item(widget.itemId, widget.facilityId), turn: _turn, builder: (context, i, _) => [Sides(sideFirst: false, main: _main(context, i), side: _side(context, i))]),
        ]),
      );

  List<Widget> _main(BuildContext context, StockedItem i) {
    final style = Theme.of(context).textTheme, corrects = context.watch<Session>().can('inventory.adjust');
    final history = _all ? i.movements : i.movements.take(8).toList();
    return [
      Panel(children: [
        Text(i.name, style: style.titleLarge?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
        Text('${i.code} · ${kindText(i.type)}', style: style.bodyMedium?.copyWith(color: SaloraColors.muted)),
        const SizedBox(height: 12),
        Text(counted(i.onHand, i.unit), style: style.headlineMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
        Text(i.expired > 0 ? 'can be used. ${counted(i.expired, i.unit)} more expired and must not be.' : 'can be used', style: style.bodyMedium?.copyWith(color: SaloraColors.muted)),
        const SizedBox(height: 12),
        Wrap(spacing: 6, runSpacing: 6, children: itemPills(i)),
        const SizedBox(height: 10),
        Text(i.level > 0 ? 'Order again when ${counted(i.level, i.unit)} or less is left.' : 'No order level is set, so nobody is reminded to order it.', style: style.bodyMedium),
      ]),
      const Heading('Where it is'),
      if (i.shelves.isEmpty) const Empty(icon: Icons.inventory_2_outlined, title: 'None is in stock.'),
      Rows(titleHead: 'Place and batch', stateHead: 'Use by', trailingHead: 'Quantity', children: [
        for (final s in i.shelves)
          RowCard(
            key: ValueKey('${s.placeId}${s.batchId}'),
            title: s.place,
            text: [if (s.batch.isNotEmpty) 'Batch ${s.batch}', if (!s.open) 'This place is closed'].join('\n'),
            pills: [expiryPill(s, widget.now())],
            trailing: strong(counted(s.quantity, i.unit)),
            actions: corrects && s.open ? [OutlinedButton(onPressed: busy ? null : () => _go(() => _dialog(CountDialog(repository: _repo, item: i, shelf: s))), child: Text('Correct', semanticsLabel: 'Correct the count at ${s.place}${s.batch.isEmpty ? '' : ', batch ${s.batch}'}'))] : const [],
          ),
      ]),
      if (i.movements.isNotEmpty) ...[
        const Heading('What happened'),
        Rows(titleHead: 'What', stateHead: '', trailingHead: 'Change', children: [
          for (final (n, m) in history.indexed)
            RowCard(
              key: ValueKey('m$n'),
              title: m.what,
              text: [
                [m.place, if (m.batch.isNotEmpty) 'batch ${m.batch}'].join(' · '),
                [if (m.at != null) stamp(m.at!), if (m.by.isNotEmpty) m.by].join(', '),
                if (m.note.isNotEmpty) m.note,
              ].join('\n'),
              trailing: strong('${m.delta > 0 ? '+' : ''}${counted(m.delta, i.unit)}'),
            ),
        ]),
        if (i.movements.length > 8) Align(alignment: Alignment.centerLeft, child: TextButton(onPressed: () => setState(() => _all = !_all), child: Text(_all ? 'Show less' : 'Show the last ${i.movements.length}'))),
      ],
    ];
  }

  List<Widget> _side(BuildContext context, StockedItem i) {
    final session = context.watch<Session>(), manages = session.can('inventory.manage');
    final usable = i.shelves.any((s) => s.open && !s.expired);
    final now = widget.now();
    return nextSteps(context, [
      if (manages && i.active) FilledButton.icon(icon: const Icon(Icons.add_shopping_cart), label: const Text('Ask for more'), onPressed: busy ? null : () => _go(() => openPage(context, AskScreen(facilityId: widget.facilityId, items: [i], repository: widget.repository)))),
      if (manages && usable) ...[const SizedBox(height: 8), OutlinedButton.icon(icon: const Icon(Icons.swap_horiz), label: const Text('Move to another place'), onPressed: busy ? null : () => _withPlaces((p) => MoveDialog(repository: _repo, item: i, places: p), elsewhere: true))],
      if (session.can('inventory.adjust') && i.active) ...[const SizedBox(height: 8), OutlinedButton.icon(icon: const Icon(Icons.playlist_add), label: const Text('Add stock that is here'), onPressed: busy ? null : () => _withPlaces((p) => EnterDialog(repository: _repo, item: i, places: p, now: now)))],
      if (manages) ...[
        const SizedBox(height: 8),
        TextButton.icon(icon: const Icon(Icons.edit_outlined), label: Text(i.type == 'medication' ? 'Change the order level' : 'Change name or order level'), onPressed: busy ? null : () => _go(() => _dialog(ItemDialog(repository: _repo, item: i)))),
        // A medicine is taken off the list of medicines, not from here.
        if (i.type != 'medication') TextButton.icon(icon: Icon(i.active ? Icons.block : Icons.undo), label: Text(i.active ? 'Stop using it' : 'Use it again'), onPressed: busy ? null : () => _use(i)),
      ],
    ]);
  }
}

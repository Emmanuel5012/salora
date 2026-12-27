import 'dart:async';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../nursing/ward_part.dart' show WardPart, openPage;
import '../wards/ward_repository.dart' show facilityNames;
import 'buying.dart';
import 'inventory_repository.dart';
import 'item_screen.dart';
import 'stock_forms.dart';

/// The parts of the stock page, for the people who work with each.
List<(String, String)> stockParts(Session s) => [('stock', 'Stock'), ('attention', 'Needs attention'), if (seesOrders(s)) ...[('buying', 'Ordering'), ('suppliers', 'Suppliers')]];

/// How an item stands, in words. The most urgent comes first.
List<Pill> itemPills(StockedItem i) => [
      if (!i.active) const Pill('No longer used', SaloraColors.muted, icon: Icons.block),
      if (i.active && i.onHand == 0 && i.level > 0)
        const Pill('Out of stock', SaloraColors.red, icon: Icons.error_outline)
      else if (i.active && i.onHand == 0)
        const Pill('None in stock', SaloraColors.muted)
      else if (i.low)
        const Pill('Running low', SaloraColors.amber, icon: Icons.trending_down)
      else if (i.active && i.level > 0)
        const Pill('Enough', SaloraColors.green, icon: Icons.check),
      if (i.expired > 0) Pill('${counted(i.expired, i.unit)} expired', SaloraColors.red, icon: Icons.event_busy_outlined),
      if (i.soon && i.nextExpiry != null) Pill('Expires ${dateText(i.nextExpiry!)}', SaloraColors.amber, icon: Icons.event_outlined),
      if (i.onOrder > 0) Pill('${counted(i.onOrder, i.unit)} on order', SaloraColors.info, icon: Icons.local_shipping_outlined),
    ];

/// How long a batch can still be used.
Pill expiryPill(Shelf s, DateTime now) {
  if (s.expiry == null) return const Pill('No expiry date', SaloraColors.muted);
  final days = daysUntil(s.expiry!, now);
  if (s.expired || days < 0) return Pill('Expired ${dateText(s.expiry!)}', SaloraColors.red, icon: Icons.event_busy_outlined);
  final left = switch (days) { 0 => 'last day', 1 => '1 day left', _ => '$days days left' };
  return days <= 90 ? Pill('${dateText(s.expiry!)}, $left', SaloraColors.amber, icon: Icons.event_outlined) : Pill('Good until ${dateText(s.expiry!)}', SaloraColors.green, icon: Icons.check);
}

Widget strong(String text) => Text(text, textAlign: TextAlign.end, style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w700));

/// What the hospital has, what needs attention, and what is being bought.
class InventoryScreen extends StatefulWidget {
  const InventoryScreen({super.key, this.part = 'stock', this.repository, this.now = DateTime.now});

  final String part;
  final InventoryRepository? repository;
  final DateTime Function() now;

  @override
  State<InventoryScreen> createState() => _InventoryScreenState();
}

class _InventoryScreenState extends State<InventoryScreen> {
  late String _part = widget.part;
  Map<String, String>? _facilities;
  List<StockPlace> _places = const [];
  String? _facility, _error, _said;
  int _turn = 0;

  InventoryRepository get _repo => widget.repository ?? InventoryRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    try {
      final (names, places) = await (facilityNames(_repo.api), _repo.places()).wait;
      if (!mounted) return;
      setState(() {
        _error = null;
        _facilities = names;
        _places = places;
        if (!names.containsKey(_facility)) _facility = names.keys.firstOrNull;
      });
    } on ParallelWaitError catch (e) {
      final (a, b) = e.errors as (AsyncError?, AsyncError?);
      if (mounted) setState(() => _error = friendlyError((a ?? b)!.error));
    }
  }

  Future<void> _refresh() async {
    setState(() {
      _turn++;
      _said = null;
    });
    await _load();
  }

  /// Opens a page or a form and shows what it says was done. Something may have changed there even when it says nothing.
  Future<void> _go(Future<String?> Function() open) async {
    final said = await open();
    if (!mounted) return;
    setState(() {
      _said = said;
      _turn++;
    });
    await _load();
  }

  Future<String?> _dialog(Widget form) => showDialog<String>(context: context, builder: (_) => form);
  void _openItem(String id) => _go(() => openPage(context, ItemScreen(itemId: id, facilityId: _facility!, repository: widget.repository, now: widget.now)));

  void _ask([List<StockedItem> items = const []]) => _go(() => openPage(context, AskScreen(facilityId: _facility!, items: items, repository: widget.repository)));

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    final manages = session.can('inventory.manage'), buys = session.can('procurement.manage');
    final f = _facility, names = _facilities, parts = stockParts(session);
    final (IconData, String, VoidCallback)? main = f == null
        ? null
        : switch (_part) {
            'stock' when manages => (Icons.add, 'New item', () => _go(() => _dialog(ItemDialog(repository: _repo)))),
            'buying' when manages => (Icons.add_shopping_cart, 'Ask for supplies', _ask),
            'suppliers' when buys => (Icons.add, 'New supplier', () => _go(() => _dialog(SupplierDialog(repository: _repo)))),
            _ => null,
          };
    return WorkScreen(
      title: 'Inventory',
      icon: main?.$1,
      label: main?.$2,
      onPressed: main?.$3,
      actions: [
        IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: _refresh),
        if (manages && f != null) IconButton(tooltip: 'Add a place for stock', icon: const Icon(Icons.add_home_work_outlined), onPressed: () => _go(() => _dialog(PlaceDialog(repository: _repo, facilityId: f, facility: names![f]!)))),
        const SizedBox(width: 12),
      ],
      body: ScreenList(wide: true, underButton: main != null, onRefresh: _refresh, children: [
        if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: ErrorBanner(_error!)),
        if (_said != null) Notice(_said!),
        if (names == null && _error == null) const Placeholders(),
        if (names != null && names.isEmpty) const Empty(icon: Icons.inventory_2_outlined, title: 'You are not assigned to a facility.', text: 'An administrator assigns you, and then its stock is shown here.'),
        if (f != null && names != null) ...[
          if (names.length > 1)
            Align(
              alignment: Alignment.centerLeft,
              child: ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 520),
                child: DropdownButtonFormField<String>(
                  value: f,
                  isExpanded: true,
                  decoration: const InputDecoration(labelText: 'Facility', prefixIcon: Icon(Icons.apartment_outlined)),
                  items: [for (final n in names.entries) DropdownMenuItem(value: n.key, child: Text(n.value, overflow: TextOverflow.ellipsis))],
                  onChanged: (v) => setState(() {
                    _facility = v;
                    _said = null;
                  }),
                ),
              ),
            ),
          Padding(
            padding: const EdgeInsets.only(bottom: 14),
            child: DefaultTabController(
              key: ValueKey(parts.length),
              length: parts.length,
              initialIndex: parts.indexWhere((p) => p.$1 == _part).clamp(0, parts.length - 1),
              child: TabBar(
                isScrollable: true,
                tabAlignment: TabAlignment.start,
                tabs: [for (final p in parts) Tab(text: p.$2)],
                onTap: (i) => setState(() {
                  _part = parts[i].$1;
                  _said = null;
                }),
              ),
            ),
          ),
          switch (_part) {
            'attention' => _Attention(key: ValueKey('a$f'), facilityId: f, repository: _repo, turn: _turn, now: widget.now, places: _places, onItem: _openItem, onAsk: manages ? _ask : null, onDone: (said) => _go(() async => said)),
            'buying' => BuyingPart(key: ValueKey('b$f'), facilityId: f, repository: _repo, turn: _turn, now: widget.now, go: _go),
            'suppliers' => _Suppliers(key: const ValueKey('s'), repository: _repo, turn: _turn, onEdit: buys ? (s) => _go(() => _dialog(SupplierDialog(repository: _repo, supplier: s))) : null, onDone: (said) => _go(() async => said)),
            _ => _Stock(key: ValueKey('i$f'), facilityId: f, repository: _repo, turn: _turn, places: [for (final p in _places) if (p.facilityId == f) p], onItem: _openItem, manages: manages),
          },
        ],
      ]),
    );
  }
}

/// Every item, how much there is, and how it stands.
class _Stock extends StatefulWidget {
  const _Stock({super.key, required this.facilityId, required this.repository, required this.turn, required this.places, required this.onItem, required this.manages});

  final String facilityId;
  final InventoryRepository repository;
  final int turn;
  final List<StockPlace> places;
  final ValueChanged<String> onItem;
  final bool manages;

  @override
  State<_Stock> createState() => _StockState();
}

class _StockState extends State<_Stock> {
  final _q = TextEditingController();
  Timer? _typing;
  String _show = 'all', _asked = '';
  String? _place;

  @override
  void dispose() {
    _typing?.cancel();
    _q.dispose();
    super.dispose();
  }

  void _search(String _) {
    _typing?.cancel();
    _typing = Timer(const Duration(milliseconds: 350), () => setState(() => _asked = _q.text.trim()));
  }

  @override
  Widget build(BuildContext context) {
    final search = TextField(
      controller: _q,
      onChanged: _search,
      textInputAction: TextInputAction.search,
      decoration: const InputDecoration(labelText: 'Find an item', helperText: 'By name or code', prefixIcon: Icon(Icons.search)),
    );
    final place = DropdownButtonFormField<String?>(
      value: widget.places.any((p) => p.id == _place) ? _place : null,
      isExpanded: true,
      decoration: const InputDecoration(labelText: 'Where', prefixIcon: Icon(Icons.place_outlined)),
      items: [const DropdownMenuItem(child: Text('Everywhere')), for (final p in widget.places) DropdownMenuItem(value: p.id, child: Text(p.name, overflow: TextOverflow.ellipsis))],
      onChanged: (v) => setState(() => _place = v),
    );
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      widget.places.length > 1 ? Pair(search, place, below: 14, from: 560) : search,
      const SizedBox(height: 14),
      WardPart<StockList>(
        load: () => widget.repository.stock(widget.facilityId, q: _asked, show: _show),
        turn: Object.hash(widget.turn, _asked, _show),
        builder: (context, list, _) => _items(list),
      ),
    ]);
  }

  List<Widget> _items(StockList list) {
    final at = widget.places.where((p) => p.id == _place).firstOrNull;
    double here(StockedItem i) => at == null ? i.onHand : i.places.where((p) => p.id == at.id).fold(0, (n, p) => n + p.onHand);
    final shown = at == null ? list.items : [for (final i in list.items) if (i.places.any((p) => p.id == at.id)) i];
    return [
      Choices(
        options: [('all', 'All items (${list.all})'), ('low', 'Running low (${list.low})'), if (list.unused > 0 || _show == 'unused') ('unused', 'No longer used (${list.unused})')],
        value: _show,
        onChanged: (v) => setState(() => _show = v),
      ),
      if (shown.isEmpty)
        Empty(
          icon: Icons.inventory_2_outlined,
          title: _asked.isNotEmpty ? 'Nothing found for "$_asked".' : at != null ? 'Nothing is kept at ${at.name}.' : switch (_show) { 'low' => 'Nothing is running low.', 'unused' => 'Every item is in use.', _ => 'No items yet.' },
          text: list.all > 0 || _asked.isNotEmpty ? null : widget.manages ? 'Add the first one with "New item". Medicines come from the list of medicines.' : 'The person who looks after the stock adds them.',
        ),
      Rows(titleHead: 'Item', stateHead: 'State', trailingHead: at == null ? 'In stock' : 'Here', children: [
        for (final i in shown)
          RowCard(
            key: ValueKey(i.id),
            title: i.name,
            text: [
              '${i.code} · ${kindText(i.type)}',
              if (at == null && i.places.length > 1) [for (final p in i.places) '${p.name} ${amount(p.onHand)}'].join(', ') else if (at == null && i.places.length == 1) i.places.first.name,
            ].join('\n'),
            pills: itemPills(i),
            trailing: strong(counted(here(i), i.unit)),
            onTap: () => widget.onItem(i.id),
          ),
      ]),
      if (list.more) const Notice.info('There are more items. Search to find the others.'),
    ];
  }
}

/// What someone has to do something about: order it, or take it off the shelf.
class _Attention extends StatefulWidget {
  const _Attention({super.key, required this.facilityId, required this.repository, required this.turn, required this.now, required this.places, required this.onItem, required this.onAsk, required this.onDone});

  final String facilityId;
  final InventoryRepository repository;
  final int turn;
  final DateTime Function() now;
  final List<StockPlace> places;
  final ValueChanged<String> onItem;
  final void Function(List<StockedItem>)? onAsk;
  final ValueChanged<String> onDone;

  @override
  State<_Attention> createState() => _AttentionState();
}

class _AttentionState extends State<_Attention> with Busy {
  Future<void> _takeOut(String placeId, String place, List<Shelf> what) async {
    final names = someOf({for (final s in what) s.item});
    final sure = await ask(context, title: 'Take expired stock out of $place?', text: '$names: ${what.length == 1 ? '1 batch' : '${what.length} batches'} that expired. Take them off the shelf first. This cannot be undone.', yes: 'Take it out of stock');
    if (!sure || !mounted) return;
    await run(() async {
      await widget.repository.writeOff(placeId);
      widget.onDone('The expired stock at $place was taken out.');
    });
  }

  @override
  Widget build(BuildContext context) => Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        problemBanner(),
        WardPart<(List<StockedItem>, List<Shelf>)>(
          load: () async => ((await widget.repository.stock(widget.facilityId, show: 'low')).items, [for (final s in await widget.repository.expiring()) if (s.facilityId == widget.facilityId) s]),
          turn: widget.turn,
          builder: (context, v, _) => _list(context.read<Session>(), v.$1, v.$2),
        ),
      ]);

  RowCard _row(Shelf s) => RowCard(
        key: ValueKey('${s.batchId}${s.placeId}'),
        title: s.item,
        text: [s.place, if (s.batch.isNotEmpty) 'batch ${s.batch}'].join(' · '),
        pills: [expiryPill(s, widget.now())],
        trailing: strong(counted(s.quantity, s.unit)),
        onTap: () => widget.onItem(s.itemId),
      );

  List<Widget> _list(Session session, List<StockedItem> low, List<Shelf> batches) {
    final expired = <String, List<Shelf>>{}, soon = [for (final s in batches) if (!s.expired) s];
    for (final s in batches.where((s) => s.expired)) {
      (expired[s.placeId] ??= []).add(s);
    }
    final toAsk = [for (final i in low) if (i.onOrder == 0) i];
    return [
      if (low.isEmpty && batches.isEmpty) const Empty(icon: Icons.task_alt, title: 'Nothing needs attention.', text: 'Nothing is running low, and nothing expires within 90 days.'),
      for (final e in expired.entries) ...[
        Heading('Expired at ${e.value.first.place}'),
        Rows(titleHead: 'Item', stateHead: 'Expired', trailingHead: 'On the shelf', children: [for (final s in e.value) _row(s)]),
        if (session.can('inventory.adjust') && widget.places.any((p) => p.id == e.key && p.open))
          Align(
            alignment: Alignment.centerLeft,
            child: FilledButton.icon(onPressed: busy ? null : () => _takeOut(e.key, e.value.first.place, e.value), icon: const Icon(Icons.delete_sweep_outlined), label: Text('Take out of stock', semanticsLabel: 'Take what expired at ${e.value.first.place} out of stock')),
          ),
        const SizedBox(height: 12),
      ],
      if (low.isNotEmpty) ...[
        const Heading('Running low'),
        Rows(titleHead: 'Item', stateHead: 'State', trailingHead: 'Left', children: [
          for (final i in low)
            RowCard(key: ValueKey('l${i.id}'), title: i.name, text: 'Order again at ${counted(i.level, i.unit)}', pills: itemPills(i), trailing: strong(counted(i.onHand, i.unit)), onTap: () => widget.onItem(i.id)),
        ]),
        if (widget.onAsk != null && toAsk.isNotEmpty)
          Align(
            alignment: Alignment.centerLeft,
            child: FilledButton.icon(
              onPressed: () => widget.onAsk!(toAsk),
              icon: const Icon(Icons.add_shopping_cart),
              label: Text(toAsk.length == low.length ? (low.length == 1 ? 'Ask for it' : 'Ask for these ${low.length}') : 'Ask for the ${toAsk.length} not on order'),
            ),
          ),
        const SizedBox(height: 12),
      ],
      if (soon.isNotEmpty) ...[
        const Heading('Expires within 90 days'),
        Rows(titleHead: 'Item', stateHead: 'Use by', trailingHead: 'Left', children: [for (final s in soon) _row(s)]),
      ],
    ];
  }
}

class _Suppliers extends StatefulWidget {
  const _Suppliers({super.key, required this.repository, required this.turn, required this.onEdit, required this.onDone});

  final InventoryRepository repository;
  final int turn;

  /// Null for someone who only reads.
  final ValueChanged<Supplier>? onEdit;
  final ValueChanged<String> onDone;

  @override
  State<_Suppliers> createState() => _SuppliersState();
}

class _SuppliersState extends State<_Suppliers> with Busy {
  Future<void> _use(Supplier s) async {
    if (s.active && !await ask(context, title: 'Stop ordering from ${s.name}?', text: 'New orders cannot be made to them until they are used again. Orders that were made stay as they are.', yes: 'Stop ordering')) return;
    await run(() async {
      await widget.repository.useSupplier(s.id, !s.active);
      widget.onDone(s.active ? 'No new orders go to ${s.name}.' : '${s.name} can be ordered from again.');
    });
  }

  @override
  Widget build(BuildContext context) => Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        problemBanner(),
        WardPart<List<Supplier>>(
          load: widget.repository.suppliers,
          turn: widget.turn,
          builder: (context, list, _) => [
            if (list.isEmpty) Empty(icon: Icons.local_shipping_outlined, title: 'No suppliers yet.', text: widget.onEdit == null ? null : 'Add the companies the hospital buys from. An order goes to one of them.'),
            Rows(titleHead: 'Supplier', stateHead: 'State', children: [
              for (final s in list)
                RowCard(
                  key: ValueKey(s.id),
                  title: s.name,
                  quiet: !s.active,
                  text: [s.contact, s.phone, s.email, s.address].where((t) => t.isNotEmpty).join('\n'),
                  pills: [s.active ? const Pill('Ordered from', SaloraColors.green, icon: Icons.check) : const Pill('Not ordered from', SaloraColors.muted, icon: Icons.block)],
                  actions: widget.onEdit == null
                      ? const []
                      : [
                          TextButton(onPressed: busy ? null : () => _use(s), child: Text(s.active ? 'Stop' : 'Use again', semanticsLabel: s.active ? 'Stop ordering from ${s.name}' : 'Order from ${s.name} again')),
                          OutlinedButton(onPressed: busy ? null : () => widget.onEdit!(s), child: Text('Change', semanticsLabel: 'Change the details of ${s.name}')),
                        ],
                ),
            ]),
          ],
        ),
      ]);
}

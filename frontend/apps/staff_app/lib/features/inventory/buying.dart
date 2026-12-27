import 'dart:async';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../billing/money.dart';
import '../nursing/ward_part.dart' show Said, WardPart, openPage;
import '../vitals/vitals_screen.dart' show stamp;
import 'inventory_repository.dart';
import 'inventory_screen.dart' show itemPills, strong;
import 'receive_screen.dart';

Pill requestPill(BuyRequest r) => switch (r.status) {
      'submitted' => const Pill('Waiting for a decision', SaloraColors.amber, icon: Icons.hourglass_empty),
      'approved' => const Pill('Approved, to be ordered', SaloraColors.info, icon: Icons.thumb_up_outlined),
      'rejected' => const Pill('Turned down', SaloraColors.red, icon: Icons.block),
      'ordered' => const Pill('Ordered', SaloraColors.green, icon: Icons.check),
      _ => const Pill('Cancelled', SaloraColors.muted, icon: Icons.close),
    };

Pill orderPill(BuyOrder o) => switch (o.status) {
      'draft' => const Pill('Waiting for approval', SaloraColors.amber, icon: Icons.hourglass_empty),
      'approved' => const Pill('On its way', SaloraColors.info, icon: Icons.local_shipping_outlined),
      'partially_received' => const Pill('Partly delivered', SaloraColors.info, icon: Icons.local_shipping_outlined),
      'received' => const Pill('Delivered', SaloraColors.green, icon: Icons.check),
      _ => const Pill('Cancelled', SaloraColors.muted, icon: Icons.close),
    };

/// Is it later than the supplier said?
bool isLate(BuyOrder o, DateTime now) => o.coming && o.expected != null && daysUntil(o.expected!, now) < 0;

/// What was asked for and what was ordered: first what still needs somebody, the rest on request.
class BuyingPart extends StatefulWidget {
  const BuyingPart({super.key, required this.facilityId, required this.repository, required this.turn, required this.now, required this.go});

  final String facilityId;
  final InventoryRepository repository;
  final int turn;
  final DateTime Function() now;
  final Future<void> Function(Future<String?> Function() open) go;

  @override
  State<BuyingPart> createState() => _BuyingPartState();
}

class _BuyingPartState extends State<BuyingPart> {
  String _show = 'open';

  @override
  Widget build(BuildContext context) => WardPart<(List<BuyRequest>, List<BuyOrder>)>(
        load: () async => ([for (final r in await widget.repository.requests()) if (r.facilityId == widget.facilityId) r], [for (final o in await widget.repository.orders()) if (o.facilityId == widget.facilityId) o]),
        turn: widget.turn,
        builder: (context, v, _) {
          bool openRequest(BuyRequest r) => r.status == 'submitted' || r.status == 'approved';
          bool openOrder(BuyOrder o) => o.waits || o.coming;
          final open = _show == 'open';
          final requests = [for (final r in v.$1) if (openRequest(r) == open) r], orders = [for (final o in v.$2) if (openOrder(o) == open) o];
          final many = v.$1.where(openRequest).length + v.$2.where(openOrder).length;
          return [
            Choices(options: [('open', 'Open ($many)'), ('done', 'Finished (${v.$1.length + v.$2.length - many})')], value: _show, onChanged: (s) => setState(() => _show = s)),
            if (requests.isEmpty && orders.isEmpty) Empty(icon: Icons.shopping_cart_outlined, title: open ? 'Nothing is being bought.' : 'Nothing is finished yet.', text: open ? 'Someone asks for supplies, another person approves, and the order goes to a supplier.' : null),
            if (requests.isNotEmpty) ...[
              const Heading('Requests'),
              Rows(titleHead: 'Asked for', stateHead: 'State', trailingHead: 'Items', children: [
                for (final r in requests)
                  RowCard(
                    key: ValueKey(r.id),
                    title: someOf([for (final i in r.items) i.name]),
                    text: [if (r.by.isNotEmpty) r.mine ? 'Asked by you' : 'Asked by ${r.by}', if (r.at != null) stamp(r.at!)].join(', '),
                    pills: [requestPill(r)],
                    trailing: strong('${r.items.length}'),
                    onTap: () => widget.go(() => openPage(context, RequestScreen(requestId: r.id, repository: widget.repository))),
                  ),
              ]),
            ],
            if (orders.isNotEmpty) ...[
              const Heading('Orders'),
              Rows(titleHead: 'Order', stateHead: 'State', trailingHead: 'Total', children: [
                for (final o in orders)
                  RowCard(
                    key: ValueKey(o.id),
                    title: '${o.number} · ${o.supplier}',
                    text: [someOf([for (final i in o.items) i.name]), if (o.coming && o.expected != null) 'Expected ${dateText(o.expected!)}'].join('\n'),
                    pills: [orderPill(o), if (isLate(o, widget.now())) const Pill('Late', SaloraColors.red, icon: Icons.schedule)],
                    trailing: strong(formatNaira(o.totalMinor)),
                    onTap: () => widget.go(() => openPage(context, PurchaseScreen(orderId: o.id, repository: widget.repository, now: widget.now))),
                  ),
              ]),
            ],
            if (context.read<Session>().can('procurement.manage') && open)
              Align(
                alignment: Alignment.centerLeft,
                child: TextButton.icon(icon: const Icon(Icons.receipt_long_outlined), label: const Text('Order without a request'), onPressed: () => widget.go(() => openPage(context, OrderForm(facilityId: widget.facilityId, repository: widget.repository, now: widget.now)))),
              ),
          ];
        },
      );
}

/// One item while it is being asked for or ordered.
class _Line {
  _Line({required this.id, required this.name, required this.unit, this.known, double? many}) {
    if (many != null) quantity.text = amount(many);
  }

  _Line.of(StockedItem i) : this(id: i.id, name: i.name, unit: i.unit, known: i);

  final String id, name, unit;

  /// How the item stands, when that is known here.
  final StockedItem? known;
  final quantity = TextEditingController(), cost = TextEditingController();

  double? get many => parseAmount(quantity.text);
  int? get costMinor => parseNaira(cost.text);

  void dispose() {
    quantity.dispose();
    cost.dispose();
  }
}

/// The card of one item on a form, with what is still there, so that nobody has to go and look.
class _LineCard extends StatelessWidget {
  const _LineCard(this.line, {super.key, required this.onChanged, required this.onRemove, this.priced = false});

  final _Line line;
  final VoidCallback onChanged;
  final VoidCallback? onRemove;
  final bool priced;

  @override
  Widget build(BuildContext context) {
    final i = line.known, style = Theme.of(context).textTheme;
    String? wrong(TextEditingController c, Object? value, String words) => c.text.trim().isEmpty || value != null ? null : words;
    final quantity = TextField(
      controller: line.quantity,
      keyboardType: const TextInputType.numberWithOptions(decimal: true),
      onChanged: (_) => onChanged(),
      decoration: InputDecoration(labelText: line.unit.isEmpty ? 'How many' : 'How many (${line.unit})', errorText: wrong(line.quantity, line.many, 'Write a number, for example 20.')),
    );
    return Panel(children: [
      Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(line.name, style: style.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
            if (i != null) Text(['${counted(i.onHand, i.unit)} left', if (i.level > 0) 'order again at ${amount(i.level)}'].join(', '), style: style.bodyMedium?.copyWith(color: SaloraColors.muted)),
            if (i != null && itemPills(i).isNotEmpty) Padding(padding: const EdgeInsets.only(top: 6), child: Wrap(spacing: 6, runSpacing: 6, children: itemPills(i))),
          ]),
        ),
        if (onRemove != null) IconButton(tooltip: 'Leave out ${line.name}', icon: const Icon(Icons.close), onPressed: onRemove),
      ]),
      const SizedBox(height: 12),
      priced
          ? Pair(
              quantity,
              TextField(
                controller: line.cost,
                keyboardType: const TextInputType.numberWithOptions(decimal: true),
                onChanged: (_) => onChanged(),
                decoration: InputDecoration(labelText: line.unit.isEmpty ? 'Price of one in naira' : 'Price in naira for 1 ${line.unit}', errorText: wrong(line.cost, line.costMinor, 'Write an amount, for example 2500.')),
              ),
              below: 14,
            )
          : quantity,
    ]);
  }
}

/// Shared by the two forms: the lines and the way to add one.
mixin _Lines<W extends StatefulWidget> on State<W> {
  final List<_Line> lines = [];
  late final String _before;

  InventoryRepository get repo;
  String get facilityId;

  /// What was chosen and typed, to see whether something would be lost.
  String get said => [for (final l in lines) '${l.id}|${l.quantity.text.trim()}|${l.cost.text.trim()}'].join('/');
  void remember() => _before = said;
  bool get changed => said != _before;
  bool get counts => lines.isNotEmpty && lines.every((l) => l.many != null);

  Future<void> add() async {
    final i = await Navigator.of(context).push(MaterialPageRoute<StockedItem>(builder: (_) => PickItemScreen(repository: repo, facilityId: facilityId, without: {for (final l in lines) l.id})));
    if (i != null && mounted) setState(() => lines.add(_Line.of(i)));
  }

  List<Widget> lineCards({bool priced = false}) => [
        for (final l in lines)
          _LineCard(l, key: ValueKey(l.id), priced: priced, onChanged: () => setState(() {}), onRemove: () {
            setState(() => lines.remove(l));
            // The fields are still on screen until the next frame.
            WidgetsBinding.instance.addPostFrameCallback((_) => l.dispose());
          }),
        Align(alignment: Alignment.centerLeft, child: OutlinedButton.icon(icon: const Icon(Icons.add), label: Text(lines.isEmpty ? 'Choose an item' : 'Add another item'), onPressed: add)),
        const SizedBox(height: 14),
      ];

  void disposeLines() {
    for (final l in lines) {
      l.dispose();
    }
  }
}

/// Finds one item of the stock list and gives it back.
class PickItemScreen extends StatefulWidget {
  const PickItemScreen({super.key, required this.repository, required this.facilityId, this.without = const {}});

  final InventoryRepository repository;
  final String facilityId;
  final Set<String> without;

  @override
  State<PickItemScreen> createState() => _PickItemScreenState();
}

class _PickItemScreenState extends State<PickItemScreen> {
  final _q = TextEditingController();
  Timer? _typing;
  String _asked = '';

  @override
  void dispose() {
    _typing?.cancel();
    _q.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => WorkScreen(
        title: 'Choose an item',
        body: ScreenList(children: [
          TextField(
            controller: _q,
            autofocus: true,
            onChanged: (_) {
              _typing?.cancel();
              _typing = Timer(const Duration(milliseconds: 350), () => setState(() => _asked = _q.text.trim()));
            },
            decoration: const InputDecoration(labelText: 'Find an item', helperText: 'By name or code', prefixIcon: Icon(Icons.search)),
          ),
          const SizedBox(height: 14),
          WardPart<StockList>(
            load: () => widget.repository.stock(widget.facilityId, q: _asked),
            turn: _asked.hashCode,
            builder: (context, list, _) {
              final shown = [for (final i in list.items) if (i.active && !widget.without.contains(i.id)) i];
              return [
                if (shown.isEmpty) Empty(icon: Icons.search_off, title: _asked.isEmpty ? 'There is nothing else to choose.' : 'Nothing found for "$_asked".', text: 'New items are added on the Inventory page.'),
                Rows(titleHead: 'Item', stateHead: 'State', trailingHead: 'In stock', children: [
                  for (final i in shown) RowCard(key: ValueKey(i.id), title: i.name, text: i.code, pills: itemPills(i), trailing: strong(counted(i.onHand, i.unit)), onTap: () => Navigator.pop(context, i)),
                ]),
                if (list.more) const Notice.info('There are more items. Search to find the others.'),
              ];
            },
          ),
        ]),
      );
}

/// Asks for supplies. Somebody else decides, and then they are ordered.
class AskScreen extends StatefulWidget {
  const AskScreen({super.key, required this.facilityId, this.items = const [], this.repository});

  final String facilityId;
  final List<StockedItem> items;
  final InventoryRepository? repository;

  @override
  State<AskScreen> createState() => _AskScreenState();
}

class _AskScreenState extends State<AskScreen> with Busy, _Lines {
  final _notes = TextEditingController();
  bool _sent = false;

  @override
  InventoryRepository get repo => widget.repository ?? InventoryRepository(context.read<Session>().api);
  @override
  String get facilityId => widget.facilityId;

  @override
  void initState() {
    super.initState();
    lines.addAll(widget.items.map(_Line.of));
    remember();
  }

  @override
  void dispose() {
    disposeLines();
    _notes.dispose();
    super.dispose();
  }

  Future<void> _send() => run(() async {
        await repo.askFor(facilityId, {for (final l in lines) l.id: l.many!}, _notes.text);
        if (!mounted) return;
        setState(() => _sent = true);
        WidgetsBinding.instance.addPostFrameCallback((_) => Navigator.pop(context, 'Your request was sent. Somebody else decides on it.'));
      });

  @override
  Widget build(BuildContext context) => WorkScreen(
        title: 'Ask for supplies',
        body: KeepTyping(
          fields: [_notes],
          also: () => !_sent && changed,
          child: ScreenList(children: [
            const Notice.info('Somebody else decides on the request. Then it is ordered from a supplier.'),
            ...lineCards(),
            TextField(controller: _notes, maxLength: 1000, minLines: 1, maxLines: 4, decoration: const InputDecoration(labelText: 'Why it is needed (optional)')),
            const SizedBox(height: 12),
            problemBanner(),
            FilledButton(onPressed: busy || !counts ? null : _send, child: busy ? buttonSpinner : const Text('Send the request')),
            if (lines.isNotEmpty && !counts) const Padding(padding: EdgeInsets.only(top: 8), child: Text('Write how many of each.', style: TextStyle(color: SaloraColors.muted))),
          ]),
        ),
      );
}

/// A page about one request or order: it loads, says what was done, and goes back with that so the list says it too.
mixin _Page<W extends StatefulWidget> on State<W>, Busy<W> {
  int turn = 0;
  String? done;

  Future<void> act(Future<void> Function() what, String words) => run(() async {
        await what();
        if (mounted) {
          setState(() {
            done = words;
            turn++;
          });
        }
      });

  Future<void> open(Widget page) async {
    final said = await openPage(context, page);
    if (mounted) {
      setState(() {
        done = said ?? done;
        turn++;
      });
    }
  }

  Widget page<T>(String title, Future<T> Function() load, List<Widget> Function(BuildContext, T) builder) => WorkScreen(
        title: title,
        actions: [IconButton(tooltip: 'Refresh', icon: const Icon(Icons.refresh), onPressed: () => setState(() => turn++)), const SizedBox(width: 12)],
        body: ScreenList(wide: true, onRefresh: () async => setState(() => turn++), children: [
          if (done != null) Notice(done!),
          problemBanner(),
          WardPart<T>(load: load, turn: turn, builder: (context, v, _) => builder(context, v)),
        ]),
      );
}

class RequestScreen extends StatefulWidget {
  const RequestScreen({super.key, required this.requestId, this.repository});

  final String requestId;
  final InventoryRepository? repository;

  @override
  State<RequestScreen> createState() => _RequestScreenState();
}

class _RequestScreenState extends State<RequestScreen> with Busy, _Page {
  InventoryRepository get _repo => widget.repository ?? InventoryRepository(context.read<Session>().api);

  Future<void> _approve(BuyRequest r) async {
    if (!await ask(context, title: 'Approve this request?', text: 'It can then be ordered from a supplier.', yes: 'Approve')) return;
    await act(() => _repo.decide(r.id, yes: true), 'You approved this request. It can be ordered now.');
  }

  Future<void> _reject(BuyRequest r) async {
    final why = await showDialog<String>(context: context, builder: (_) => ReasonDialog(title: 'Turn this request down?', text: '${r.by.isEmpty ? 'The person who asked' : r.by} will see your reason.', yes: 'Turn it down', max: 500));
    if (why != null) await act(() => _repo.decide(r.id, yes: false, note: why), 'You turned this request down.');
  }

  @override
  Widget build(BuildContext context) => page<BuyRequest>('Request', () => _repo.request(widget.requestId), (context, r) {
        final style = Theme.of(context).textTheme;
        final decides = context.read<Session>().can('procurement.approve');
        return [
          Sides(main: [
            Panel(children: [
              Text(someOf([for (final i in r.items) i.name]), style: style.titleLarge?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
              Text(['Asked by ${r.mine ? 'you' : r.by}', if (r.at != null) stamp(r.at!)].join(', '), style: style.bodyMedium?.copyWith(color: SaloraColors.muted)),
              const SizedBox(height: 10),
              Wrap(spacing: 6, runSpacing: 6, children: [requestPill(r)]),
              Said('Why it is needed', r.notes),
              if (r.decidedAt != null) Said('Decision', [['${r.status == 'rejected' ? 'Turned down' : 'Approved'} by ${r.decidedBy}', stamp(r.decidedAt!)].join(', '), if (r.answer.isNotEmpty) r.answer].join('\n')),
            ]),
            const Heading('What is asked for'),
            Rows(titleHead: 'Item', stateHead: 'In stock now', trailingHead: 'Asked for', children: [
              for (final i in r.items)
                RowCard(
                  key: ValueKey(i.id),
                  title: i.name,
                  text: i.code,
                  pills: [
                    if (i.onHand != null)
                      i.level > 0 && i.onHand! <= i.level
                          ? Pill('${counted(i.onHand!, i.unit)} left, order again at ${amount(i.level)}', i.onHand == 0 ? SaloraColors.red : SaloraColors.amber, icon: Icons.trending_down)
                          : Pill('${counted(i.onHand!, i.unit)} left', SaloraColors.muted),
                  ],
                  trailing: strong(counted(i.quantity, i.unit)),
                ),
            ]),
          ], side: [
            if (r.status == 'submitted' && !r.mayDecide)
              Notice.info(r.mine ? (decides ? 'You asked for this, so somebody else has to decide.' : 'Somebody else decides on this.') : 'It waits for someone who approves purchases.'),
            ...nextSteps(context, [
              if (r.mayDecide) ...[
                FilledButton.icon(icon: const Icon(Icons.check), label: const Text('Approve'), onPressed: busy ? null : () => _approve(r)),
                const SizedBox(height: 8),
                OutlinedButton.icon(icon: const Icon(Icons.block), label: const Text('Turn it down'), onPressed: busy ? null : () => _reject(r)),
              ],
              if (r.mayOrder) FilledButton.icon(icon: const Icon(Icons.receipt_long_outlined), label: const Text('Make the order'), onPressed: busy ? null : () => open(OrderForm(facilityId: r.facilityId, request: r, repository: widget.repository))),
              if (r.orderId != null) OutlinedButton.icon(icon: const Icon(Icons.receipt_long_outlined), label: Text('Open order ${r.orderNumber}'), onPressed: () => open(PurchaseScreen(orderId: r.orderId!, repository: widget.repository))),
            ]),
          ]),
        ];
      });
}

/// An order to a supplier, from an approved request or on its own. Somebody else approves it before it goes out.
class OrderForm extends StatefulWidget {
  const OrderForm({super.key, required this.facilityId, this.request, this.repository, this.now = DateTime.now});

  final String facilityId;
  final BuyRequest? request;
  final InventoryRepository? repository;
  final DateTime Function() now;

  @override
  State<OrderForm> createState() => _OrderFormState();
}

class _OrderFormState extends State<OrderForm> with Busy, _Lines {
  final _notes = TextEditingController();
  List<Supplier>? _suppliers;
  String? _supplier, _error;
  DateTime? _expected;
  bool _sent = false;

  @override
  InventoryRepository get repo => widget.repository ?? InventoryRepository(context.read<Session>().api);
  @override
  String get facilityId => widget.facilityId;

  @override
  void initState() {
    super.initState();
    lines.addAll([for (final i in widget.request?.items ?? const <BuyLine>[]) _Line(id: i.itemId, name: i.name, unit: i.unit, many: i.quantity)]);
    remember();
    _load();
  }

  Future<void> _load() async {
    try {
      final all = await repo.suppliers();
      if (!mounted) return;
      setState(() {
        _error = null;
        _suppliers = [for (final s in all) if (s.active) s];
        if (_suppliers!.length == 1) _supplier = _suppliers!.first.id;
      });
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  @override
  void dispose() {
    disposeLines();
    _notes.dispose();
    super.dispose();
  }

  bool get _priced => lines.every((l) => l.costMinor != null);
  int get _total => lines.fold(0, (n, l) => n + ((l.many ?? 0) * (l.costMinor ?? 0)).round());

  Future<void> _day() async {
    final now = widget.now(), first = DateTime(now.year, now.month, now.day + 1);
    final d = await showDatePicker(context: context, initialDate: _expected ?? first, firstDate: first, lastDate: DateTime(now.year + 2));
    if (d != null && mounted) setState(() => _expected = d);
  }

  Future<void> _save() => run(() async {
        await repo.newOrder(
          facilityId: facilityId,
          supplierId: _supplier!,
          requestId: widget.request?.id,
          expected: _expected?.toIso8601String().substring(0, 10),
          notes: _notes.text,
          items: [for (final l in lines) (itemId: l.id, quantity: l.many!, costMinor: l.costMinor!)],
        );
        if (!mounted) return;
        setState(() => _sent = true);
        WidgetsBinding.instance.addPostFrameCallback((_) => Navigator.pop(context, 'The order was made. Somebody else approves it, then it can go to the supplier.'));
      });

  @override
  Widget build(BuildContext context) {
    final suppliers = _suppliers;
    final missing = _supplier == null ? 'Choose the supplier.' : lines.isEmpty ? 'Choose what to order.' : !counts ? 'Write how many of each.' : !_priced ? 'Write the price of each.' : null;
    return WorkScreen(
      title: 'New order',
      body: KeepTyping(
        fields: [_notes],
        also: () => !_sent && (changed || _expected != null),
        child: ScreenList(children: [
          if (_error != null) ...[ErrorBanner(_error!), Align(alignment: Alignment.centerLeft, child: TextButton(onPressed: _load, child: const Text('Try again')))],
          if (suppliers == null && _error == null) const Placeholders(),
          if (suppliers != null && suppliers.isEmpty) const Notice('Add a supplier first, on the Suppliers tab of the Inventory page.', icon: Icons.local_shipping_outlined, tone: SaloraColors.amber),
          if (suppliers != null && suppliers.isNotEmpty) ...[
            DropdownButtonFormField<String>(value: _supplier, isExpanded: true, decoration: const InputDecoration(labelText: 'Supplier'), items: [for (final s in suppliers) DropdownMenuItem(value: s.id, child: Text(s.name, overflow: TextOverflow.ellipsis))], onChanged: (v) => setState(() => _supplier = v)),
            const SizedBox(height: 14),
            ...lineCards(priced: true),
            Align(
              alignment: Alignment.centerLeft,
              child: OutlinedButton.icon(icon: const Icon(Icons.event_outlined), label: Text(_expected == null ? 'When it should come (optional)' : 'Expected ${dateText(_expected!.toIso8601String())}'), onPressed: _day),
            ),
            const SizedBox(height: 14),
            TextField(controller: _notes, maxLength: 1000, minLines: 1, maxLines: 4, decoration: const InputDecoration(labelText: 'Note (optional)')),
            Panel(children: [Amount('Total', formatNaira(_total), strong: true)]),
            const SizedBox(height: 4),
            problemBanner(),
            FilledButton(onPressed: busy || missing != null ? null : _save, child: busy ? buttonSpinner : const Text('Make the order')),
            if (missing != null) Padding(padding: const EdgeInsets.only(top: 8), child: Text(missing, style: const TextStyle(color: SaloraColors.muted))),
          ],
        ]),
      ),
    );
  }
}

class PurchaseScreen extends StatefulWidget {
  const PurchaseScreen({super.key, required this.orderId, this.repository, this.now = DateTime.now});

  final String orderId;
  final InventoryRepository? repository;
  final DateTime Function() now;

  @override
  State<PurchaseScreen> createState() => _PurchaseScreenState();
}

class _PurchaseScreenState extends State<PurchaseScreen> with Busy, _Page {
  InventoryRepository get _repo => widget.repository ?? InventoryRepository(context.read<Session>().api);

  Future<void> _approve(BuyOrder o) async {
    if (!await ask(context, title: 'Approve ${o.number}?', text: '${formatNaira(o.totalMinor)} to ${o.supplier}. After this it can go to the supplier and its goods can be received.', yes: 'Approve')) return;
    await act(() => _repo.approve(o.id), 'You approved ${o.number}. Its goods can be received when they come.');
  }

  Future<void> _cancel(BuyOrder o) async {
    if (!await ask(context, title: 'Cancel ${o.number}?', text: 'Nothing can be received on it any more. Tell ${o.supplier} if they have it already. A request it came from can be ordered again.', yes: 'Cancel the order', no: 'Keep it')) return;
    await act(() => _repo.cancel(o.id), '${o.number} was cancelled.');
  }

  @override
  Widget build(BuildContext context) => page<BuyOrder>('Order', () => _repo.order(widget.orderId), (context, o) {
        final style = Theme.of(context).textTheme, now = widget.now();
        final decides = context.read<Session>().can('procurement.approve');
        return [
          Sides(main: [
            Panel(children: [
              Text(o.supplier, style: style.titleLarge?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
              Text([o.number, 'made by ${o.mine ? 'you' : o.by}', if (o.at != null) stamp(o.at!)].join(', '), style: style.bodyMedium?.copyWith(color: SaloraColors.muted)),
              const SizedBox(height: 10),
              Wrap(spacing: 6, runSpacing: 6, children: [orderPill(o), if (isLate(o, now)) const Pill('Late', SaloraColors.red, icon: Icons.schedule)]),
              if (o.expected != null) Said('Expected', dateText(o.expected!)),
              if (o.approvedAt != null) Said('Approved', '${o.approvedBy}, ${stamp(o.approvedAt!)}'),
              Said('Note', o.notes),
            ]),
            const Heading('What was ordered'),
            Rows(titleHead: 'Item', stateHead: 'Delivered', trailingHead: 'Cost', children: [
              for (final i in o.items)
                RowCard(
                  key: ValueKey(i.id),
                  title: i.name,
                  text: '${counted(i.quantity, i.unit)} at ${formatNaira(i.costMinor)}',
                  pills: [
                    if (i.received > 0 && i.open == 0) const Pill('All delivered', SaloraColors.green, icon: Icons.check),
                    if (i.received > 0 && i.open > 0) Pill('${amount(i.received)} came, ${amount(i.open)} to come', SaloraColors.info, icon: Icons.local_shipping_outlined),
                    if (i.received == 0 && o.coming) Pill('${counted(i.open, i.unit)} to come', SaloraColors.muted),
                  ],
                  trailing: strong(formatNaira((i.quantity * i.costMinor).round())),
                ),
            ]),
            Panel(children: [Amount('Total', formatNaira(o.totalMinor), strong: true)]),
            if (o.deliveries.isNotEmpty) const Heading('Deliveries'),
            for (final d in o.deliveries)
              Panel(children: [
                PanelTitle([d.number, if (d.at != null) stamp(d.at!)].join(', ')),
                Text('Received by ${d.by} at ${d.place}', style: style.bodyMedium?.copyWith(color: SaloraColors.muted)),
                const SizedBox(height: 6),
                for (final i in d.items) Amount([i.name, if (i.batch.isNotEmpty) 'batch ${i.batch}', if (i.expiry != null) 'good until ${dateText(i.expiry!)}'].join(', '), counted(i.quantity, i.unit)),
                Said('Note', d.notes),
              ]),
          ], side: [
            if (o.waits && !o.mayApprove) Notice.info(o.mine ? (decides ? 'You made this order, so somebody else has to approve it.' : 'Somebody else approves this order.') : 'It waits for someone who approves purchases.'),
            ...nextSteps(context, [
              if (o.mayApprove) FilledButton.icon(icon: const Icon(Icons.check), label: const Text('Approve the order'), onPressed: busy ? null : () => _approve(o)),
              if (o.mayReceive) FilledButton.icon(icon: const Icon(Icons.inventory_outlined), label: const Text('Receive goods'), onPressed: busy ? null : () => open(ReceiveScreen(order: o, repository: widget.repository, now: widget.now))),
              if (o.mayCancel) ...[const SizedBox(height: 8), TextButton.icon(icon: const Icon(Icons.close), label: const Text('Cancel the order'), onPressed: busy ? null : () => _cancel(o))],
            ]),
          ]),
        ];
      });
}

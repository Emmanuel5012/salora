import 'package:flutter/material.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import 'inventory_repository.dart';

/// Small forms about stock. Each closes with a sentence that says what was done, or with null when nothing was changed.

const itemKinds = [('consumable', 'Used up (gloves, syringes)'), ('equipment', 'Equipment'), ('other', 'Something else')];
const placeKinds = [('store', 'Store'), ('pharmacy', 'Pharmacy'), ('ward', 'Ward'), ('theatre', 'Theatre'), ('other', 'Something else')];

String kindText(String type) => switch (type) { 'medication' => 'Medicine', 'consumable' => 'Consumable', 'equipment' => 'Equipment', _ => 'Other' };

/// What is wrong with an expiry date that was typed, or null. [must]: this item always has one.
String? expiryProblem(String text, DateTime now, {required bool must}) {
  if (text.trim().isEmpty) return must ? 'This item needs an expiry date.' : null;
  final d = parseExpiry(text);
  if (d == null) return 'Write it like 08/2027 or 31/08/2027.';
  final days = daysUntil(d, now);
  return days < 0 ? 'That is ${dateText(d)}: already expired.' : days == 0 ? 'It expires today, so it is not taken into stock.' : null;
}

/// A field for the expiry date as it is printed on the pack, with the date it was understood as.
class ExpiryField extends StatelessWidget {
  const ExpiryField({super.key, required this.controller, required this.onChanged, required this.must, required this.now, this.label = 'Expiry date'});

  final TextEditingController controller;
  final VoidCallback onChanged;
  final bool must;
  final DateTime now;
  final String label;

  @override
  Widget build(BuildContext context) {
    final typed = controller.text.trim(), date = parseExpiry(typed);
    // While someone is still typing, "08/20" is not a mistake yet.
    final wrong = typed.length < 7 && date == null ? null : typed.isEmpty ? null : expiryProblem(typed, now, must: must);
    return TextField(
      controller: controller,
      onChanged: (_) => onChanged(),
      keyboardType: TextInputType.datetime,
      decoration: InputDecoration(labelText: must ? label : '$label (if it has one)', helperText: date == null ? 'As on the pack, like 08/2027' : 'Good until ${dateText(date)}', errorText: wrong, errorMaxLines: 2),
    );
  }
}

Widget _numberField(TextEditingController c, String label, VoidCallback changed, {String? helper, String? error, bool first = false}) => TextField(
      controller: c,
      autofocus: first,
      keyboardType: const TextInputType.numberWithOptions(decimal: true),
      onChanged: (_) => changed(),
      decoration: InputDecoration(labelText: label, helperText: helper, helperMaxLines: 3, errorText: error, errorMaxLines: 3),
    );

/// A new item (not a medicine: those come with the list of medicines), or another name and order level for one that is there.
class ItemDialog extends StatefulWidget {
  const ItemDialog({super.key, required this.repository, this.item});

  final InventoryRepository repository;
  final StockedItem? item;

  @override
  State<ItemDialog> createState() => _ItemDialogState();
}

class _ItemDialogState extends State<ItemDialog> with Busy {
  late final _name = TextEditingController(text: widget.item?.name), _level = TextEditingController(text: (widget.item?.level ?? 0) == 0 ? '' : amount(widget.item!.level));
  final _code = TextEditingController(), _unit = TextEditingController();
  String _type = 'consumable';
  bool _expires = true;

  @override
  void dispose() {
    for (final c in [_name, _level, _code, _unit]) {
      c.dispose();
    }
    super.dispose();
  }

  bool get _medicine => widget.item?.type == 'medication';
  bool get _codeOk => RegExp(r'^[A-Za-z0-9_-]{1,40}$').hasMatch(_code.text.trim());
  bool get _levelOk => _level.text.trim().isEmpty || parseAmount(_level.text, zero: true) != null;
  bool get _ready => _name.text.trim().isNotEmpty && _levelOk && (widget.item != null || (_codeOk && _unit.text.trim().isNotEmpty));

  Future<void> _save() => run(() async {
        final name = _name.text.trim(), level = parseAmount(_level.text, zero: true) ?? 0.0, item = widget.item;
        item == null
            ? await widget.repository.addItem(code: _code.text, name: name, type: _type, unit: _unit.text, level: level, tracksExpiry: _expires)
            : await widget.repository.changeItem(item.id, name: _medicine ? null : name, level: level);
        if (mounted) Navigator.pop(context, item == null ? '$name was added. Nothing of it is in stock yet.' : 'Saved.');
      });

  @override
  Widget build(BuildContext context) {
    final item = widget.item;
    void changed() => setState(() {});
    return FormDialog(
      title: item == null ? 'New item' : _medicine ? 'When to order again' : 'Name and order level',
      yes: item == null ? 'Add the item' : 'Save',
      busy: busy,
      onYes: _ready ? _save : null,
      children: [
        problemBanner(),
        if (!_medicine) ...[
          TextField(controller: _name, autofocus: true, maxLength: 255, onChanged: (_) => changed(), decoration: const InputDecoration(labelText: 'Name', counterText: '')),
          const SizedBox(height: 14),
        ],
        if (item == null) ...[
          TextField(
            controller: _code,
            onChanged: (_) => changed(),
            decoration: InputDecoration(labelText: 'Code', helperText: 'Your own short code, for example GLV-M', errorText: _code.text.trim().isEmpty || _codeOk ? null : 'Letters, numbers and dashes only.'),
          ),
          const SizedBox(height: 14),
          TextField(controller: _unit, maxLength: 30, onChanged: (_) => changed(), decoration: const InputDecoration(labelText: 'Counted in', helperText: 'For example box, piece or bottle', counterText: '')),
          const SizedBox(height: 14),
          DropdownButtonFormField<String>(value: _type, isExpanded: true, decoration: const InputDecoration(labelText: 'Kind'), items: [for (final k in itemKinds) DropdownMenuItem(value: k.$1, child: Text(k.$2))], onChanged: (v) => _type = v ?? _type),
          const SizedBox(height: 14),
        ],
        _numberField(_level, 'Order again at (optional)', changed, helper: 'When this much or less is left, it shows under "Running low".', error: _levelOk ? null : 'Write a number, for example 20.'),
        if (item == null) SwitchListTile(contentPadding: EdgeInsets.zero, value: _expires, onChanged: (v) => setState(() => _expires = v), title: const Text('It has an expiry date'), subtitle: const Text('Then a date is asked for with every delivery.')),
        if (item == null) const Text('Medicines are added to the list of medicines instead.', style: TextStyle(color: SaloraColors.muted)),
      ],
    );
  }
}

/// A room or cupboard where stock is kept.
class PlaceDialog extends StatefulWidget {
  const PlaceDialog({super.key, required this.repository, required this.facilityId, required this.facility});

  final InventoryRepository repository;
  final String facilityId, facility;

  @override
  State<PlaceDialog> createState() => _PlaceDialogState();
}

class _PlaceDialogState extends State<PlaceDialog> with Busy {
  final _name = TextEditingController();
  String _type = 'store';

  @override
  void dispose() {
    _name.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => FormDialog(
        title: 'Add a place for stock',
        yes: 'Add the place',
        busy: busy,
        onYes: _name.text.trim().isEmpty
            ? null
            : () => run(() async {
                  await widget.repository.addPlace(widget.facilityId, _name.text, _type);
                  if (context.mounted) Navigator.pop(context, '${_name.text.trim()} was added. Stock can be moved there and delivered there.');
                }),
        children: [
          problemBanner(),
          Text('A store, a pharmacy shelf or a ward cupboard at ${widget.facility}.'),
          const SizedBox(height: 14),
          TextField(controller: _name, autofocus: true, maxLength: 100, onChanged: (_) => setState(() {}), decoration: const InputDecoration(labelText: 'Name of the place', counterText: '')),
          const SizedBox(height: 14),
          DropdownButtonFormField<String>(value: _type, isExpanded: true, decoration: const InputDecoration(labelText: 'Kind'), items: [for (final k in placeKinds) DropdownMenuItem(value: k.$1, child: Text(k.$2))], onChanged: (v) => _type = v ?? _type),
        ],
      );
}

/// Carries some of an item from one place to another. The server takes what expires first.
class MoveDialog extends StatefulWidget {
  const MoveDialog({super.key, required this.repository, required this.item, required this.places});

  final InventoryRepository repository;
  final StockedItem item;

  /// Where it can go, by name.
  final List<({String id, String name})> places;

  @override
  State<MoveDialog> createState() => _MoveDialogState();
}

class _MoveDialogState extends State<MoveDialog> with Busy {
  final _many = TextEditingController(), _note = TextEditingController();
  late final _from = <String, ({String name, double most})>{};
  String? _start, _end;

  @override
  void initState() {
    super.initState();
    for (final s in widget.item.shelves.where((s) => s.open && !s.expired)) {
      _from[s.placeId] = (name: s.place, most: (_from[s.placeId]?.most ?? 0) + s.quantity);
    }
    if (_from.length == 1) _start = _from.keys.first;
    final to = widget.places.where((p) => p.id != _start);
    if (_start != null && to.length == 1) _end = to.first.id;
  }

  @override
  void dispose() {
    _many.dispose();
    _note.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final unit = widget.item.unit, most = _from[_start]?.most, n = parseAmount(_many.text);
    final tooMany = n != null && most != null && n > most;
    final to = widget.places.where((p) => p.id != _start).toList();
    return FormDialog(
      title: 'Move ${widget.item.name}',
      yes: 'Move it',
      busy: busy,
      onYes: _start == null || _end == null || n == null || tooMany
          ? null
          : () => run(() async {
                await widget.repository.move(widget.item.id, from: _start!, to: _end!, quantity: n, note: _note.text);
                if (context.mounted) Navigator.pop(context, '${counted(n, unit)} moved from ${_from[_start]!.name} to ${to.firstWhere((p) => p.id == _end).name}.');
              }),
      children: [
        problemBanner(),
        DropdownButtonFormField<String>(
          value: _start,
          isExpanded: true,
          decoration: const InputDecoration(labelText: 'From'),
          items: [for (final f in _from.entries) DropdownMenuItem(value: f.key, child: Text('${f.value.name} (${counted(f.value.most, unit)})', overflow: TextOverflow.ellipsis))],
          onChanged: (v) => setState(() {
            _start = v;
            if (_end == v) _end = null;
          }),
        ),
        const SizedBox(height: 14),
        DropdownButtonFormField<String>(
          key: ValueKey('to$_start'),
          value: _end,
          isExpanded: true,
          decoration: const InputDecoration(labelText: 'To'),
          items: [for (final p in to) DropdownMenuItem(value: p.id, child: Text(p.name, overflow: TextOverflow.ellipsis))],
          onChanged: (v) => setState(() => _end = v),
        ),
        const SizedBox(height: 14),
        _numberField(_many, unit.isEmpty ? 'How many' : 'How many ($unit)', () => setState(() {}), error: tooMany ? 'Only ${counted(most, unit)} can be moved from there.' : null, helper: 'What expires first is taken first.'),
        const SizedBox(height: 14),
        TextField(controller: _note, maxLength: 500, decoration: const InputDecoration(labelText: 'Note (optional)', counterText: '')),
      ],
    );
  }
}

/// Puts the book right after a count, a breakage or a loss. What is asked for is what is really there; the difference is worked out.
class CountDialog extends StatefulWidget {
  const CountDialog({super.key, required this.repository, required this.item, required this.shelf});

  final InventoryRepository repository;
  final StockedItem item;
  final Shelf shelf;

  @override
  State<CountDialog> createState() => _CountDialogState();
}

class _CountDialogState extends State<CountDialog> with Busy {
  final _now = TextEditingController(), _note = TextEditingController();
  String? _why;

  @override
  void dispose() {
    _now.dispose();
    _note.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final s = widget.shelf, unit = widget.item.unit, n = parseAmount(_now.text, zero: true);
    final delta = n == null ? 0.0 : double.parse((n - s.quantity).toStringAsFixed(3));
    // Something that turned up cannot be broken or stolen, and something missing was not found.
    final reasons = [('count_correction', 'Counted wrong'), if (delta < 0) ...[('damage', 'Damaged'), ('loss', 'Lost'), ('theft', 'Stolen')], if (delta > 0) ('found', 'Found'), ('other', 'Something else')];
    final why = reasons.any((r) => r.$1 == _why) ? _why : null;
    return FormDialog(
      title: 'Correct the count',
      yes: 'Save the count',
      busy: busy,
      onYes: delta == 0 || why == null || _note.text.trim().length < 5
          ? null
          : () => run(() async {
                await widget.repository.correct(widget.item.id, placeId: s.placeId, batchId: s.batchId, delta: delta, reason: why, note: _note.text);
                if (context.mounted) Navigator.pop(context, 'The count was corrected: ${counted(n!, unit)} at ${s.place}.');
              }),
      children: [
        problemBanner(),
        Text(['${widget.item.name}${s.batch.isEmpty ? '' : ', batch ${s.batch}'}', 'At ${s.place}. The book says ${counted(s.quantity, unit)}.'].join('\n')),
        const SizedBox(height: 14),
        _numberField(_now, 'How many are there now', () => setState(() {}), first: true, error: _now.text.trim().isNotEmpty && n == null ? 'Write a number. 0 if none is left.' : n != null && delta == 0 ? 'That is what the book says already.' : null),
        if (delta != 0) ...[
          const SizedBox(height: 10),
          Text(delta < 0 ? 'This takes ${counted(-delta, unit)} out of the book.' : 'This adds ${counted(delta, unit)} to the book.', style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w600)),
          const SizedBox(height: 10),
          Choices(options: reasons, value: why, onChanged: (v) => setState(() => _why = v)),
        ],
        const SizedBox(height: 6),
        TextField(controller: _note, maxLength: 500, minLines: 1, maxLines: 3, onChanged: (_) => setState(() {}), decoration: const InputDecoration(labelText: 'What happened', helperText: 'Kept in the history with your name')),
      ],
    );
  }
}

/// Stock that is on the shelf but not in the book: how a hospital starts, and how something that turns up is entered.
class EnterDialog extends StatefulWidget {
  const EnterDialog({super.key, required this.repository, required this.item, required this.places, required this.now});

  final InventoryRepository repository;
  final StockedItem item;
  final List<({String id, String name})> places;
  final DateTime now;

  @override
  State<EnterDialog> createState() => _EnterDialogState();
}

class _EnterDialogState extends State<EnterDialog> with Busy {
  final _many = TextEditingController(), _batch = TextEditingController(), _expiry = TextEditingController();
  late String? _place = widget.places.length == 1 ? widget.places.first.id : null;
  String _why = 'opening';

  @override
  void dispose() {
    _many.dispose();
    _batch.dispose();
    _expiry.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final item = widget.item, n = parseAmount(_many.text), must = item.tracksExpiry;
    final ready = n != null && _place != null && (!must || _batch.text.trim().isNotEmpty) && expiryProblem(_expiry.text, widget.now, must: must) == null;
    return FormDialog(
      title: 'Add stock that is already here',
      yes: 'Add to stock',
      busy: busy,
      onYes: !ready
          ? null
          : () => run(() async {
                await widget.repository.enter(item.id, placeId: _place!, batch: _batch.text, expiry: parseExpiry(_expiry.text), quantity: n, reason: _why, note: _why == 'opening' ? 'In stock when the book was started' : 'Found on the shelf');
                if (context.mounted) Navigator.pop(context, '${counted(n, item.unit)} added at ${widget.places.firstWhere((p) => p.id == _place).name}.');
              }),
      children: [
        problemBanner(),
        Text('${item.name}. For stock on the shelf that is not in the book. What a supplier brings is received on its order.'),
        const SizedBox(height: 12),
        Choices(options: const [('opening', 'First count'), ('found', 'Found')], value: _why, onChanged: (v) => setState(() => _why = v)),
        const SizedBox(height: 6),
        if (widget.places.length > 1) ...[
          DropdownButtonFormField<String>(value: _place, isExpanded: true, decoration: const InputDecoration(labelText: 'Where it is'), items: [for (final p in widget.places) DropdownMenuItem(value: p.id, child: Text(p.name, overflow: TextOverflow.ellipsis))], onChanged: (v) => setState(() => _place = v)),
          const SizedBox(height: 14),
        ],
        _numberField(_many, item.unit.isEmpty ? 'How many' : 'How many (${item.unit})', () => setState(() {}), error: _many.text.trim().isNotEmpty && n == null ? 'Write a number, for example 40.' : null),
        const SizedBox(height: 14),
        TextField(controller: _batch, maxLength: 60, onChanged: (_) => setState(() {}), decoration: InputDecoration(labelText: must ? 'Batch number' : 'Batch number (if it has one)', helperText: 'As on the pack', counterText: '')),
        const SizedBox(height: 14),
        ExpiryField(controller: _expiry, must: must, now: widget.now, onChanged: () => setState(() {})),
      ],
    );
  }
}

/// Who supplies the hospital.
class SupplierDialog extends StatefulWidget {
  const SupplierDialog({super.key, required this.repository, this.supplier});

  final InventoryRepository repository;
  final Supplier? supplier;

  @override
  State<SupplierDialog> createState() => _SupplierDialogState();
}

class _SupplierDialogState extends State<SupplierDialog> with Busy {
  late final _name = TextEditingController(text: widget.supplier?.name), _contact = TextEditingController(text: widget.supplier?.contact), _phone = TextEditingController(text: widget.supplier?.phone);
  late final _email = TextEditingController(text: widget.supplier?.email), _address = TextEditingController(text: widget.supplier?.address);

  @override
  void dispose() {
    for (final c in [_name, _contact, _phone, _email, _address]) {
      c.dispose();
    }
    super.dispose();
  }

  bool get _emailOk => _email.text.trim().isEmpty || RegExp(r'^\S+@\S+\.\S+$').hasMatch(_email.text.trim());

  @override
  Widget build(BuildContext context) {
    final s = widget.supplier;
    String? said(TextEditingController c) => c.text.trim().isEmpty ? null : c.text.trim();
    Widget field(TextEditingController c, String label, {int max = 255, TextInputType? keys, String? error}) => Padding(
          padding: const EdgeInsets.only(bottom: 14),
          child: TextField(controller: c, maxLength: max, keyboardType: keys, onChanged: (_) => setState(() {}), decoration: InputDecoration(labelText: label, counterText: '', errorText: error)),
        );
    return FormDialog(
      title: s == null ? 'New supplier' : s.name,
      yes: s == null ? 'Add the supplier' : 'Save',
      busy: busy,
      onYes: _name.text.trim().isEmpty || !_emailOk
          ? null
          : () => run(() async {
                await widget.repository.saveSupplier({if (s == null) 'name': _name.text.trim(), 'contact_name': said(_contact), 'phone': said(_phone), 'email': said(_email), 'address': said(_address)}, id: s?.id);
                if (context.mounted) Navigator.pop(context, s == null ? '${_name.text.trim()} was added.' : 'Saved.');
              }),
      children: [
        problemBanner(),
        if (s == null) field(_name, 'Name'),
        field(_contact, 'Person to speak to (optional)'),
        field(_phone, 'Phone (optional)', max: 30, keys: TextInputType.phone),
        field(_email, 'Email (optional)', keys: TextInputType.emailAddress, error: _emailOk ? null : 'Check the email address.'),
        field(_address, 'Address (optional)'),
      ],
    );
  }
}

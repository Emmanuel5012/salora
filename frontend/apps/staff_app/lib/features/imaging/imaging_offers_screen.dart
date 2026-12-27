import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import 'package:salora_core/money.dart';

import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../nursing/ward_part.dart' show WardPart;
import 'imaging_repository.dart';

/// The examinations this hospital offers, how to prepare for each, and what it costs. Everyone who works with them can read it; some can change it.
class ImagingOffersScreen extends StatefulWidget {
  const ImagingOffersScreen({super.key, this.repository});

  final ImagingRepository? repository;

  @override
  State<ImagingOffersScreen> createState() => _ImagingOffersScreenState();
}

class _ImagingOffersScreenState extends State<ImagingOffersScreen> {
  int _turn = 0;
  String? _said;

  ImagingRepository get _repo => widget.repository ?? ImagingRepository(context.read<Session>().api);

  Future<void> _edit([ImagingOffer? offer]) async {
    final said = await showDialog<String>(context: context, builder: (_) => _OfferForm(repository: _repo, offer: offer));
    if (said == null || !mounted) return;
    setState(() {
      _said = said;
      _turn++;
    });
  }

  @override
  Widget build(BuildContext context) {
    final manages = context.watch<Session>().can('imaging-services.manage');
    return WorkScreen(
      title: 'Examinations and prices',
      icon: Icons.add,
      label: 'Add an examination',
      onPressed: manages ? _edit : null,
      body: ScreenList(wide: true, underButton: manages, onRefresh: () async => setState(() => _turn++), children: [
        if (_said != null) Notice(_said!),
        WardPart<List<ImagingOffer>>(
          turn: _turn,
          load: () => _repo.offers(),
          builder: (context, offers, _) => [
            if (offers.isEmpty) Empty(icon: Icons.list_alt, title: 'No examinations are set up yet.', text: manages ? 'Doctors can ask for an examination once it is on this list.' : 'Somebody who runs the hospital adds them.'),
            Rows(titleHead: 'Examination', stateHead: 'State', trailingHead: 'Price', children: [
              for (final o in offers)
                RowCard(
                  quiet: !o.active,
                  title: o.name,
                  text: [[imagingKind(o.kind), if (o.part.isNotEmpty) o.part, o.code].join(' · '), if (o.preparation.isNotEmpty) o.preparation].join('\n'),
                  pills: [o.active ? const Pill('Offered', SaloraColors.green, icon: Icons.check) : const Pill('Not offered', SaloraColors.muted, icon: Icons.block)],
                  trailing: Text(o.priceMinor == null ? 'No price' : formatNaira(o.priceMinor!), textAlign: TextAlign.end, style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
                  onTap: manages ? () => _edit(o) : null,
                ),
            ]),
          ],
        ),
      ]),
    );
  }
}

class _OfferForm extends StatefulWidget {
  const _OfferForm({required this.repository, this.offer});

  final ImagingRepository repository;
  final ImagingOffer? offer;

  @override
  State<_OfferForm> createState() => _OfferFormState();
}

class _OfferFormState extends State<_OfferForm> with Busy {
  late final _name = TextEditingController(text: widget.offer?.name), _preparation = TextEditingController(text: widget.offer?.preparation);
  late final _price = TextEditingController(text: widget.offer?.priceMinor == null ? '' : _plain(widget.offer!.priceMinor!));
  final _code = TextEditingController(), _part = TextEditingController();
  String _kind = 'xray';
  late bool _active = widget.offer?.active ?? true;

  static String _plain(int minor) => minor % 100 == 0 ? '${minor ~/ 100}' : (minor / 100).toStringAsFixed(2);

  @override
  void dispose() {
    for (final c in [_name, _preparation, _price, _code, _part]) {
      c.dispose();
    }
    super.dispose();
  }

  bool get _priceOk => _price.text.trim().isEmpty || parseNaira(_price.text) != null;

  Future<void> _save() => run(() async {
        final o = widget.offer, name = _name.text.trim();
        await widget.repository.saveOffer(id: o?.id, code: _code.text, kind: _kind, part: _part.text, name: name, preparation: _preparation.text, priceMinor: parseNaira(_price.text));
        if (o != null && o.active != _active) await widget.repository.offer(o.id, active: _active);
        if (mounted) Navigator.pop(context, o == null ? '$name can be asked for now.' : _active ? '$name is saved.' : '$name is saved and is not offered any more.');
      });

  @override
  Widget build(BuildContext context) {
    final o = widget.offer;
    void changed(String _) => setState(() {});
    return FormDialog(
      title: o == null ? 'Add an examination' : 'Change an examination',
      yes: o == null ? 'Add it' : 'Save',
      busy: busy,
      onYes: _name.text.trim().isEmpty || !_priceOk || (o == null && _code.text.trim().isEmpty) ? null : _save,
      children: [
        problemBanner(),
        TextField(controller: _name, autofocus: true, maxLength: 255, onChanged: changed, decoration: const InputDecoration(labelText: 'Name', counterText: '')),
        const SizedBox(height: 14),
        if (o == null) ...[
          TextField(
            controller: _code,
            maxLength: 30,
            onChanged: changed,
            inputFormatters: [FilteringTextInputFormatter.allow(RegExp(r'[A-Za-z0-9_-]'))],
            decoration: const InputDecoration(labelText: 'Short code', counterText: '', helperText: 'Letters, numbers and dashes, such as CXR. It cannot be changed later.', helperMaxLines: 2),
          ),
          const SizedBox(height: 14),
          DropdownButtonFormField<String>(value: _kind, isExpanded: true, decoration: const InputDecoration(labelText: 'Kind'), items: [for (final (k, words) in imagingKinds) DropdownMenuItem(value: k, child: Text(words))], onChanged: (v) => setState(() => _kind = v ?? _kind)),
          const SizedBox(height: 14),
          TextField(controller: _part, maxLength: 60, decoration: const InputDecoration(labelText: 'Part of the body (optional)', counterText: '')),
          const SizedBox(height: 14),
        ],
        TextField(controller: _preparation, minLines: 2, maxLines: 5, maxLength: 2000, decoration: const InputDecoration(labelText: 'How the patient prepares (optional)', counterText: '')),
        const SizedBox(height: 14),
        TextField(
          controller: _price,
          keyboardType: const TextInputType.numberWithOptions(decimal: true),
          onChanged: changed,
          decoration: InputDecoration(labelText: 'Price in naira (optional)', helperText: o == null ? null : 'A new price counts from the next request.', helperMaxLines: 2, errorText: _priceOk ? null : 'Write an amount, such as 12000'),
        ),
        if (o != null) SwitchListTile(contentPadding: EdgeInsets.zero, title: const Text('Doctors can ask for it'), value: _active, onChanged: busy ? null : (v) => setState(() => _active = v)),
      ],
    );
  }
}

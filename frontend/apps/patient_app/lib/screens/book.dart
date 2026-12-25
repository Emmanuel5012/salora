import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:salora_core/api_client.dart';
import 'package:salora_core/money.dart';

import '../models.dart';
import '../parts.dart';
import '../patient_api.dart';
import '../words.dart';
import 'booking.dart';

/// Pick a day, a free time and what the visit is for. The hospital confirms afterwards.
class BookScreen extends StatefulWidget {
  const BookScreen({super.key, required this.facility});

  final Facility facility;

  @override
  State<BookScreen> createState() => _BookScreenState();
}

class _BookScreenState extends State<BookScreen> with Busy {
  final _note = TextEditingController();
  Map<DateTime, List<Slot>>? _days;
  DateTime? _day;
  Slot? _slot;
  Service? _service;
  bool _consent = false;

  PatientApi get _api => context.read<PatientApi>();

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => run(_load));
  }

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    final days = byDay(await _api.slots(widget.facility.slug));
    if (!mounted) return;
    setState(() {
      _days = days;
      if (!days.containsKey(_day)) _day = days.keys.firstOrNull;
      _slot = null;
    });
  }

  Future<void> _book() => run(() async {
        final missing = _slot == null ? 'Pick a time.' : _service == null ? 'Choose what the visit is for.' : !_consent ? 'Please agree that your details are sent to the hospital.' : null;
        if (missing != null) return setState(() => problem = missing);
        final nav = Navigator.of(context);
        try {
          final v = await _api.book(widget.facility.slug, slotId: _slot!.id, serviceId: _service!.id, note: _note.text);
          await nav.pushReplacement(MaterialPageRoute<void>(builder: (_) => BookingScreen(reference: v.reference!)));
        } on ApiException catch (e) {
          if (e.code == 'slot_unavailable') await _load();       // someone else took it: show what is still free, then say so
          rethrow;
        }
      });

  @override
  Widget build(BuildContext context) {
    final days = _days;
    return Scaffold(
      appBar: AppBar(title: const Text('Book a time')),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Text(widget.facility.name, style: Theme.of(context).textTheme.titleLarge),
          if (busy) const Padding(padding: EdgeInsets.only(top: 8), child: LinearProgressIndicator()),
          if (days == null && problem != null) ...[const SizedBox(height: 12), problemBanner(), TextButton(onPressed: () => run(_load), child: const Text('Try again'))],
          if (days != null && days.isEmpty) const Padding(padding: EdgeInsets.only(top: 16), child: Text('No free times at the moment. Please try again later, or call the hospital.')),
          if (days != null && days.isNotEmpty) ...[
            const Heading('1. Pick a day'),
            SizedBox(
              height: 52,
              child: ListView(scrollDirection: Axis.horizontal, children: [
                for (final d in days.keys)
                  Padding(
                    padding: const EdgeInsets.only(right: 8),
                    child: ChoiceChip(
                      label: Text(shortDay(d)),
                      selected: d == _day,
                      onSelected: (_) => setState(() {
                        _day = d;
                        _slot = null;
                      }),
                    ),
                  ),
              ]),
            ),
            Heading('2. Pick a time on ${longDay(_day!)}'),
            Wrap(spacing: 8, runSpacing: 8, children: [
              for (final s in days[_day]!)
                ChoiceChip(label: Text(s.doctor == null ? clock(s.startsAt) : '${clock(s.startsAt)} · ${s.doctor}'), selected: s.id == _slot?.id, onSelected: (_) => setState(() => _slot = s)),
            ]),
            const Heading('3. About the visit'),
            DropdownButtonFormField<Service>(
              value: _service,
              isExpanded: true,
              decoration: const InputDecoration(labelText: 'What is the visit for?', filled: true, fillColor: Colors.white, border: OutlineInputBorder()),
              items: [
                for (final s in widget.facility.services)
                  DropdownMenuItem(value: s, child: Text('${s.name} (${s.onlinePrice == null ? 'pay at the hospital' : '${formatNaira(s.onlinePrice!)}, pay online'})', overflow: TextOverflow.ellipsis)),
              ],
              onChanged: (s) => setState(() => _service = s),
            ),
            const SizedBox(height: 12),
            TextField(
              controller: _note,
              maxLength: 300,
              maxLines: 2,
              decoration: const InputDecoration(labelText: 'Note for the hospital (optional)', helperText: 'Do not write medical details here.', filled: true, fillColor: Colors.white, border: OutlineInputBorder()),
            ),
            CheckboxListTile(
              contentPadding: EdgeInsets.zero,
              controlAffinity: ListTileControlAffinity.leading,
              value: _consent,
              onChanged: (v) => setState(() => _consent = v ?? false),
              title: Text('I agree that my name, phone number, date of birth and sex are sent to ${widget.facility.name} for this booking.'),
            ),
            const SizedBox(height: 8),
            problemBanner(),
            FilledButton(onPressed: busy ? null : _book, child: Text(busy ? 'Please wait…' : 'Book this time')),
            const SizedBox(height: 8),
            Text(_service?.onlinePrice != null ? 'You pay on the next screen. The hospital then confirms.' : 'The hospital confirms your booking. It is not final until they do.'),
          ],
        ],
      ),
    );
  }
}

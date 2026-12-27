import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:salora_core/money.dart';
import 'package:salora_core/theme.dart';

import '../models.dart';
import '../parts.dart';
import '../patient_api.dart';
import '../words.dart';
import 'connect.dart';

class RecordsScreen extends StatelessWidget {
  const RecordsScreen({super.key, this.first = 0});

  /// Which of the three lists opens.
  final int first;

  @override
  Widget build(BuildContext context) {
    final api = context.read<PatientApi>();
    return DefaultTabController(
      length: 3,
      initialIndex: first,
      animationDuration: Duration.zero,            // a person's records never slide past
      child: Scaffold(
        appBar: AppBar(title: const Text('My records'), bottom: const TabBar(tabs: [Tab(text: 'Prescriptions'), Tab(text: 'Bills'), Tab(text: 'Lab results')])),
        body: TabBarView(children: [
          _RecordList<Prescription>(what: 'prescriptions', load: api.prescriptions, card: _prescription, intro: 'Follow what your doctor or pharmacist told you. If something here looks different, ask them before you take it.'),
          _RecordList<Bill>(what: 'bills', load: api.bills, card: _bill),
          _RecordList<LabResult>(
            what: 'released lab results',
            load: api.labResults,
            card: _lab,
            intro: 'A result appears after a clinician has released it to you. A result outside the usual range does not always mean something is wrong: talk to your clinician.',
          ),
        ]),
      ),
    );
  }

  static Widget _top(IconData icon, Color tone, String title, List<String?> under) => TitleRow(leading: ToneIcon(icon, tone), title: title, subtitle: under.whereType<String>().join(' · '));

  static List<Widget> _prescription(BuildContext context, Prescription p) {
    final (label, tone) = prescriptionStatus(p.status);
    final text = Theme.of(context).textTheme;
    return [
      _top(Icons.medication_outlined, SaloraColors.accent, fullDate(p.date), [p.hospital, p.by]),
      const SizedBox(height: 10),
      Pill(label, tone),
      for (final i in p.items) ...[
        const Divider(height: 28),
        Text(i.medicine, style: text.titleMedium?.copyWith(color: SaloraColors.ink, fontWeight: FontWeight.w700)),
        if (i.how.isNotEmpty) Padding(padding: const EdgeInsets.only(top: 2), child: Text(i.how, style: text.bodyLarge)),
        if (i.instructions != null) Text(i.instructions!),
        if (i.stopped != null) Padding(padding: const EdgeInsets.only(top: 6), child: Pill('Stopped on ${fullDate(i.stopped!)}: do not take it any more', SaloraColors.red, icon: Icons.block)),
      ],
      const Divider(height: 28),
      if (p.validUntil != null) Amount('Use before', fullDate(p.validUntil!)),
      Amount('Number', p.number),
    ];
  }

  static List<Widget> _bill(BuildContext context, Bill b) => [
        _top(Icons.receipt_long_outlined, SaloraColors.info, b.hospital ?? 'Hospital', [fullDate(b.date), b.number]),
        const SizedBox(height: 10),
        Pill(b.balance > 0 ? '${formatNaira(b.balance)} to pay' : 'Nothing to pay', b.balance > 0 ? SaloraColors.amber : SaloraColors.green),
        const Divider(height: 24),
        for (final i in b.items) Amount(i.description, formatNaira(i.total)),
        const Divider(height: 24),
        Amount('Total', formatNaira(b.total), strong: true),
        if (b.credited > 0) Amount('Taken off', '-${formatNaira(b.credited)}'),
        if (b.insurer > 0) Amount('Your insurer pays', '-${formatNaira(b.insurer)}'),
        if (b.paid > 0) Amount('Paid', '-${formatNaira(b.paid)}'),
        if (b.balance > 0) const Padding(padding: EdgeInsets.only(top: 8), child: Text('Pay this at the hospital.')),
      ];

  static List<Widget> _lab(BuildContext context, LabResult l) => [
        _top(Icons.science_outlined, SaloraColors.brand, l.test, [l.hospital, 'released ${fullDate(l.releasedAt)}']),
        if (l.message != null)
          Container(
            width: double.infinity,
            margin: const EdgeInsets.only(top: 10),
            padding: const EdgeInsets.all(12),
            decoration: BoxDecoration(color: SaloraColors.brandSoft, borderRadius: BorderRadius.circular(8)),
            child: Text('From your clinician: ${l.message}'),
          ),
        for (final r in l.rows) ...[
          const Divider(height: 24),
          Amount(r.name, r.value, strong: true),
          if (r.usual != null) Text('Usual range ${r.usual}', style: Theme.of(context).textTheme.bodySmall),
          if (r.outside) const Padding(padding: EdgeInsets.only(top: 4), child: Pill('Outside the usual range', SaloraColors.amber)),
        ],
        for (final c in l.culture) Padding(padding: const EdgeInsets.only(top: 8), child: Text(sentence(c))),
      ];
}

class _RecordList<T> extends StatelessWidget {
  const _RecordList({required this.what, required this.load, required this.card, this.intro});

  final String what;
  final String? intro;
  final Future<Records<T>> Function() load;
  final List<Widget> Function(BuildContext, T) card;

  @override
  Widget build(BuildContext context) => Reading(
          child: LoadView<Records<T>>(
        load: load,
        waiting: waiting,
        builder: (context, r, reload) => [
          if (intro != null) Padding(padding: const EdgeInsets.only(bottom: 12), child: Text(intro!)),
          if (r.items.isEmpty && r.hospitals.isEmpty)
            Panel(children: [
              Text('No hospital is connected yet', style: Theme.of(context).textTheme.titleMedium),
              const SizedBox(height: 4),
              const Text('To protect your records, a hospital shows them here only after its staff have checked who you are.'),
              const SizedBox(height: 12),
              FilledButton(
                onPressed: () async {
                  await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const ConnectScreen()));
                  await reload();
                },
                child: const Text('How to connect'),
              ),
            ])
          else if (r.items.isEmpty)
            Empty(icon: Icons.folder_open_outlined, title: 'Nothing here yet', text: 'No $what from ${r.hospitals.join(', ')} yet.'),
          for (final x in r.items) Panel(children: card(context, x)),
          if (r.items.length >= r.limit) Text('Showing the newest ${r.limit}. Ask the hospital for anything older.'),
        ],
      ));
}

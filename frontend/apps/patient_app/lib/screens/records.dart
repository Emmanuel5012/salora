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
  const RecordsScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final api = context.read<PatientApi>();
    return DefaultTabController(
      length: 3,
      child: Scaffold(
        appBar: AppBar(title: const Text('My records'), bottom: const TabBar(tabs: [Tab(text: 'Prescriptions'), Tab(text: 'Bills'), Tab(text: 'Lab results')])),
        body: TabBarView(children: [
          _RecordList<Prescription>(what: 'prescriptions', load: api.prescriptions, card: _prescription),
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

  static List<Widget> _prescription(BuildContext context, Prescription p) => [
        Text(fullDate(p.date), style: Theme.of(context).textTheme.titleMedium),
        Text([p.hospital, p.by].whereType<String>().join(' · ')),
        const SizedBox(height: 6),
        Pill(sentence(p.status), SaloraColors.info),
        for (final i in p.items) ...[
          const Divider(height: 24),
          Text(i.medicine, style: Theme.of(context).textTheme.titleSmall),
          if (i.how.isNotEmpty) Text(i.how),
          if (i.instructions != null) Text(i.instructions!),
          if (i.stopped != null) Padding(padding: const EdgeInsets.only(top: 6), child: Pill('Stopped on ${fullDate(i.stopped!)}: do not take it any more', SaloraColors.red, icon: Icons.block)),
        ],
        if (p.validUntil != null) Fact('Use before', fullDate(p.validUntil!)),
        Fact('Number', p.number),
      ];

  static List<Widget> _bill(BuildContext context, Bill b) => [
        Text(fullDate(b.date), style: Theme.of(context).textTheme.titleMedium),
        Text([b.hospital, b.number].whereType<String>().join(' · ')),
        const SizedBox(height: 6),
        Pill(b.balance > 0 ? '${formatNaira(b.balance)} to pay' : 'Nothing to pay', b.balance > 0 ? SaloraColors.amber : SaloraColors.green),
        const Divider(height: 24),
        for (final i in b.items) _Line(i.description, formatNaira(i.total)),
        const Divider(height: 24),
        _Line('Total', formatNaira(b.total), strong: true),
        if (b.credited > 0) _Line('Taken off', '-${formatNaira(b.credited)}'),
        if (b.insurer > 0) _Line('Your insurer pays', '-${formatNaira(b.insurer)}'),
        if (b.paid > 0) _Line('Paid', '-${formatNaira(b.paid)}'),
        if (b.balance > 0) const Padding(padding: EdgeInsets.only(top: 8), child: Text('Pay this at the hospital.')),
      ];

  static List<Widget> _lab(BuildContext context, LabResult l) => [
        Text(l.test, style: Theme.of(context).textTheme.titleMedium),
        Text([l.hospital, 'released ${fullDate(l.releasedAt)}'].whereType<String>().join(' · ')),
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
          _Line(r.name, r.value, strong: r.outside),
          if (r.usual != null) Text('Usual range ${r.usual}', style: Theme.of(context).textTheme.bodySmall),
          if (r.outside) const Padding(padding: EdgeInsets.only(top: 4), child: Pill('Outside the usual range', SaloraColors.amber)),
        ],
        for (final c in l.culture) Padding(padding: const EdgeInsets.only(top: 8), child: Text(sentence(c))),
      ];
}

class _Line extends StatelessWidget {
  const _Line(this.left, this.right, {this.strong = false});

  final String left, right;
  final bool strong;

  @override
  Widget build(BuildContext context) {
    final style = strong ? const TextStyle(fontWeight: FontWeight.w700) : null;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 2),
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [Expanded(child: Text(left, style: style)), const SizedBox(width: 12), Flexible(child: Text(right, style: style, textAlign: TextAlign.end))]),
    );
  }
}

class _RecordList<T> extends StatelessWidget {
  const _RecordList({required this.what, required this.load, required this.card, this.intro});

  final String what;
  final String? intro;
  final Future<Records<T>> Function() load;
  final List<Widget> Function(BuildContext, T) card;

  @override
  Widget build(BuildContext context) => LoadView<Records<T>>(
        load: load,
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
            Text('No $what from ${r.hospitals.join(', ')} yet.'),
          for (final x in r.items) Panel(children: card(context, x)),
          if (r.items.length >= r.limit) Text('Showing the newest ${r.limit}. Ask the hospital for anything older.'),
        ],
      );
}

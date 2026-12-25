import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/parts.dart';
import '../../core/theme.dart';
import '../../core/session.dart';
import '../../core/ui.dart';
import 'records_repository.dart';

/// Shows a printed-style document (receipt, prescription slip, referral letter, claim form) from the server's own JSON, section by section, so what is
/// on the phone is exactly what the server would print. Amounts named *_minor are shown as naira. Ids are not shown.
class DocumentScreen extends StatefulWidget {
  const DocumentScreen({super.key, required this.title, required this.load});

  final String title;
  final Future<Rec> Function(RecordsRepository repo) load;

  @override
  State<DocumentScreen> createState() => _DocumentScreenState();
}

class _DocumentScreenState extends State<DocumentScreen> {
  Rec? _doc;
  String? _error;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _fetch());
  }

  Future<void> _fetch() async {
    setState(() => _error = null);
    try {
      final d = await widget.load(RecordsRepository(context.read<Session>().api));
      if (mounted) setState(() => _doc = d);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: Text(widget.title)),
        body: ScreenList(
          onRefresh: _fetch,
          children: [
            if (_error != null) ErrorBanner(_error!),
            if (_doc == null && _error == null) const Placeholders(),
            if (_doc != null) Panel(children: renderDocument(context, _doc!, 0)),
          ],
        ),
      );
}

bool _hidden(String k) => k == 'id' || k.endsWith('_id') || k.endsWith('_ids');

String _value(String key, Object? v) {
  if (v is bool) return v ? 'Yes' : 'No';
  if (key.endsWith('_minor') && v is num) return naira(v);
  return '$v';
}

/// Public so tests can render a document without a server.
List<Widget> renderDocument(BuildContext context, Map<String, dynamic> data, int depth) {
  final out = <Widget>[];
  final scalars = <MapEntry<String, dynamic>>[];
  final style = Theme.of(context).textTheme.apply(displayColor: SaloraColors.navy);
  for (final e in data.entries) {
    if (_hidden(e.key) || e.value == null || e.value == '') continue;
    final v = e.value;
    if (v is Map) {
      out..add(Padding(padding: const EdgeInsets.only(top: 12, bottom: 4), child: Text(humanise(e.key), style: depth == 0 ? style.titleMedium : style.titleSmall)))
        ..addAll(renderDocument(context, Map<String, dynamic>.from(v), depth + 1));
    } else if (v is List) {
      if (v.isEmpty) continue;
      out.add(Padding(padding: const EdgeInsets.only(top: 12, bottom: 4), child: Text(humanise(e.key), style: depth == 0 ? style.titleMedium : style.titleSmall)));
      for (final item in v) {
        if (item is Map) {
          out.add(Container(
            width: double.infinity,
            margin: const EdgeInsets.only(bottom: 8),
            padding: const EdgeInsets.all(12),
            decoration: BoxDecoration(color: SaloraColors.page, borderRadius: BorderRadius.circular(12)),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: renderDocument(context, Map<String, dynamic>.from(item), depth + 1)),
          ));
        } else {
          out.add(Text('• $item'));
        }
      }
    } else {
      scalars.add(e);
    }
  }
  return [
    for (final e in scalars)
      Padding(
        padding: const EdgeInsets.symmetric(vertical: 2),
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Expanded(flex: 2, child: Text(humanise(e.key), style: style.bodyMedium?.copyWith(color: SaloraColors.muted))),
          Expanded(flex: 3, child: Text(_value(e.key, e.value))),
        ]),
      ),
    ...out,
  ];
}

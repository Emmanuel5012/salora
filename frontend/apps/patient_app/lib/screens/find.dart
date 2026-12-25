import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:salora_core/ui.dart';

import '../models.dart';
import '../parts.dart';
import '../patient_api.dart';
import 'facility.dart';

/// Search for a hospital or clinic. No account is needed.
class FindScreen extends StatefulWidget {
  const FindScreen({super.key});

  @override
  State<FindScreen> createState() => _FindScreenState();
}

class _FindScreenState extends State<FindScreen> {
  final _text = TextEditingController();
  List<String> _states = const [];
  String? _state;
  List<Facility>? _found;
  int _total = 0, _page = 1, _turn = 0;
  String? _error;
  bool _busy = false;

  PatientApi get _api => context.read<PatientApi>();

  @override
  void initState() {
    super.initState();
    _search();
    _loadStates();
  }

  @override
  void dispose() {
    _text.dispose();
    super.dispose();
  }

  Future<void> _loadStates() async {
    try {
      final s = await _api.states();
      if (mounted) setState(() => _states = s);
    } catch (_) {
      // Only the filter is missing; the search itself says what is wrong.
    }
  }

  Future<void> _search({bool more = false}) async {
    final mine = ++_turn;
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final page = more ? _page + 1 : 1;
      final r = await _api.search(text: _text.text, state: _state, page: page);
      if (!mounted || mine != _turn) return;
      setState(() {
        _found = [if (more) ...?_found, ...r.items];
        _total = r.total;
        _page = page;
      });
    } catch (e) {
      if (mounted && mine == _turn) setState(() => _error = friendlyError(e));
    } finally {
      if (mounted && mine == _turn) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final found = _found;
    return Scaffold(
      appBar: AppBar(title: const Text('Find a hospital')),
      body: RefreshIndicator(
        onRefresh: _search,
        child: ListView(
          physics: const AlwaysScrollableScrollPhysics(),
          padding: const EdgeInsets.all(16),
          children: [
            const EmergencyNote(),
            TextField(
              controller: _text,
              textInputAction: TextInputAction.search,
              onSubmitted: (_) => _search(),
              decoration: InputDecoration(
                labelText: 'Hospital, town or service',
                filled: true,
                fillColor: Colors.white,
                border: const OutlineInputBorder(),
                suffixIcon: IconButton(icon: const Icon(Icons.search), tooltip: 'Search', onPressed: _search),
              ),
            ),
            const SizedBox(height: 12),
            if (_states.isNotEmpty)
              DropdownButtonFormField<String?>(
                value: _state,
                isExpanded: true,
                decoration: const InputDecoration(labelText: 'State', filled: true, fillColor: Colors.white, border: OutlineInputBorder()),
                items: [const DropdownMenuItem(value: null, child: Text('All of Nigeria')), for (final s in _states) DropdownMenuItem(value: s, child: Text(s))],
                onChanged: (s) {
                  _state = s;
                  _search();
                },
              ),
            const SizedBox(height: 12),
            if (_busy) const LinearProgressIndicator(),
            if (_error != null) ...[ErrorBanner(_error!), TextButton(onPressed: _search, child: const Text('Try again'))],
            if (found != null && _error == null) ...[
              Padding(padding: const EdgeInsets.symmetric(vertical: 8), child: Text(found.isEmpty && !_busy ? 'Nothing found. Try another word, or all of Nigeria.' : '$_total ${_total == 1 ? 'place' : 'places'}')),
              for (final f in found)
                Panel(
                  onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => FacilityScreen(slug: f.slug, name: f.name))),
                  children: [
                    Text(f.name, style: Theme.of(context).textTheme.titleMedium),
                    Text('${sentence(f.type)} · ${f.place}'),
                    if (f.summary != null) Padding(padding: const EdgeInsets.only(top: 6), child: Text(f.summary!)),
                    Padding(padding: const EdgeInsets.only(top: 8), child: FacilityPills(f)),
                  ],
                ),
              if (found.length < _total) OutlinedButton(onPressed: _busy ? null : () => _search(more: true), child: const Text('Show more')),
            ],
          ],
        ),
      ),
    );
  }
}

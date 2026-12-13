import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/session.dart';
import '../../core/ui.dart';
import '../vitals/vitals_screen.dart' show stamp;
import 'encounter_repository.dart';

/// A clinical note: read it, change a draft (each change is a new version; the server refuses if someone else changed it meanwhile), sign
/// it, or amend a signed note with a reason. A signed note is never edited in place.
class NoteScreen extends StatefulWidget {
  const NoteScreen({super.key, required this.noteId, this.repository});

  final String noteId;
  final EncounterRepository? repository;

  @override
  State<NoteScreen> createState() => _NoteScreenState();
}

class _NoteScreenState extends State<NoteScreen> {
  NoteDetail? _n;
  String? _error;
  String? _notice;
  bool _editing = false;
  bool _busy = false;
  final _text = TextEditingController();

  EncounterRepository get _repo => widget.repository ?? EncounterRepository(context.read<Session>().api);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  @override
  void dispose() {
    _text.dispose();
    super.dispose();
  }

  Future<void> _load({bool keepMessages = false}) async {
    setState(() {
      if (!keepMessages) {
        _error = null;
        _notice = null;
      }
    });
    try {
      final n = await _repo.note(widget.noteId);
      if (mounted) setState(() => _n = n);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  Future<void> _run(Future<void> Function() action, String done) async {
    setState(() {
      _busy = true;
      _error = null;
      _notice = null;
    });
    try {
      await action();
      _notice = done;
      _editing = false;
    } catch (e) {
      _error = friendlyError(e);
    }
    if (!mounted) return;
    setState(() => _busy = false);
    await _load(keepMessages: true);
  }

  Future<void> _sign() async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (_) => AlertDialog(
        title: const Text('Sign this note?'),
        content: const Text('Signing locks this version. If something needs to change afterwards, it is recorded as an amendment with a reason; the signed version is kept.'),
        actions: [TextButton(onPressed: () => Navigator.pop(context, false), child: const Text('Not yet')), FilledButton(onPressed: () => Navigator.pop(context, true), child: const Text('Sign'))],
      ),
    );
    if (ok == true) await _run(() => _repo.sign(widget.noteId), 'Signed.');
  }

  Future<void> _amend() async {
    final n = _n!;
    final made = await showDialog<(String, String)>(context: context, builder: (_) => _AmendDialog(initial: n.content));
    if (made == null) return;
    await _run(() => _repo.amend(widget.noteId, content: made.$1, reason: made.$2), 'Amended. The signed version is kept in the history.');
  }

  @override
  Widget build(BuildContext context) {
    final session = context.watch<Session>();
    final n = _n;
    final nursing = n?.type == 'nursing';
    final mayWrite = nursing ? session.can('nursing.manage') : session.can('clinical-notes.write');
    final maySign = nursing ? session.can('nursing.manage') : session.can('clinical-notes.sign');
    return Scaffold(
      appBar: AppBar(title: Text(n == null ? 'Note' : noteTypeLabel(n.type))),
      body: RefreshIndicator(
        onRefresh: _load,
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            if (_notice != null) Card(color: Theme.of(context).colorScheme.primaryContainer, child: Padding(padding: const EdgeInsets.all(12), child: Text(_notice!))),
            if (_error != null) Padding(padding: const EdgeInsets.only(bottom: 8), child: ErrorBanner(_error!)),
            if (n == null && _error == null) const Padding(padding: EdgeInsets.all(24), child: Center(child: CircularProgressIndicator())),
            if (n != null) ...[
              Text(n.signed ? 'Signed · version ${n.latestVersionNo}' : 'Draft · version ${n.latestVersionNo}', style: Theme.of(context).textTheme.labelLarge),
              const SizedBox(height: 8),
              if (_editing)
                TextField(controller: _text, minLines: 6, maxLines: 20, maxLength: 50000, decoration: const InputDecoration(border: OutlineInputBorder()))
              else
                SelectableText(n.content),
              const SizedBox(height: 12),
              if (_editing)
                Row(children: [
                  FilledButton(onPressed: _busy || _text.text.trim().isEmpty ? null : () => _run(() => _repo.addVersion(widget.noteId, content: _text.text.trim(), baseVersionNo: n.latestVersionNo), 'Saved as version ${n.latestVersionNo + 1}.'), child: const Text('Save changes')),
                  const SizedBox(width: 8),
                  TextButton(onPressed: _busy ? null : () => setState(() => _editing = false), child: const Text('Discard')),
                ])
              else
                Wrap(spacing: 8, children: [
                  if (!n.signed && mayWrite)
                    OutlinedButton.icon(
                      onPressed: _busy
                          ? null
                          : () => setState(() {
                                _text.text = n.content;
                                _editing = true;
                              }),
                      icon: const Icon(Icons.edit_outlined),
                      label: const Text('Edit draft'),
                    ),
                  if (!n.signed && maySign) FilledButton.icon(onPressed: _busy ? null : _sign, icon: const Icon(Icons.verified_outlined), label: const Text('Sign')),
                  if (n.signed && maySign) OutlinedButton.icon(onPressed: _busy ? null : _amend, icon: const Icon(Icons.history_edu_outlined), label: const Text('Amend')),
                ]),
              if (n.amendmentReasons.isNotEmpty) ...[
                const SizedBox(height: 16),
                Text('Amendments', style: Theme.of(context).textTheme.titleMedium),
                for (final r in n.amendmentReasons) Padding(padding: const EdgeInsets.symmetric(vertical: 2), child: Text('• $r')),
              ],
              if (n.versions.length > 1) ...[
                const SizedBox(height: 16),
                Text('History', style: Theme.of(context).textTheme.titleMedium),
                for (final v in n.versions.reversed)
                  ExpansionTile(
                    tilePadding: EdgeInsets.zero,
                    title: Text('Version ${v.versionNo}${v.signedAt == null ? '' : ' · signed ${stamp(v.signedAt!)}'}'),
                    subtitle: Text(v.createdAt == null ? v.kind : '${v.kind} · ${stamp(v.createdAt!)}'),
                    children: [Align(alignment: Alignment.centerLeft, child: Padding(padding: const EdgeInsets.only(bottom: 8), child: SelectableText(v.content)))],
                  ),
              ],
            ],
          ],
        ),
      ),
    );
  }
}

class _AmendDialog extends StatefulWidget {
  const _AmendDialog({required this.initial});

  final String initial;

  @override
  State<_AmendDialog> createState() => _AmendDialogState();
}

class _AmendDialogState extends State<_AmendDialog> {
  late final _content = TextEditingController(text: widget.initial);
  final _reason = TextEditingController();

  @override
  void dispose() {
    _content.dispose();
    _reason.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final ok = _content.text.trim().isNotEmpty && _reason.text.trim().length >= 10;
    return AlertDialog(
      title: const Text('Amend this signed note'),
      content: SingleChildScrollView(
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          TextField(controller: _content, minLines: 5, maxLines: 12, decoration: const InputDecoration(labelText: 'Corrected note', border: OutlineInputBorder()), onChanged: (_) => setState(() {})),
          const SizedBox(height: 12),
          TextField(controller: _reason, maxLength: 500, decoration: const InputDecoration(labelText: 'Why is it being amended?', helperText: 'At least 10 characters; kept in the record'), onChanged: (_) => setState(() {})),
        ]),
      ),
      actions: [TextButton(onPressed: () => Navigator.pop(context), child: const Text('Cancel')), FilledButton(onPressed: ok ? () => Navigator.pop(context, (_content.text.trim(), _reason.text.trim())) : null, child: const Text('Amend'))],
    );
  }
}

import 'package:flutter/material.dart';

import '../../core/api_client.dart';
import '../../core/parts.dart';
import '../../core/theme.dart';
import '../nursing/ward_part.dart' show Said, openPage;
import '../wards/ward_repository.dart' show ageText;
import 'imaging_pictures.dart';
import 'imaging_repository.dart';

/// Writes a report, goes on with a draft, or corrects one that was signed. The pictures stand beside the words.
class ImagingReportScreen extends StatefulWidget {
  const ImagingReportScreen({super.key, required this.request, required this.repository, this.now = DateTime.now});

  final Imaging request;
  final ImagingRepository repository;
  final DateTime Function() now;

  @override
  State<ImagingReportScreen> createState() => _ImagingReportScreenState();
}

class _ImagingReportScreenState extends State<ImagingReportScreen> with Busy {
  /// What the server has. A draft that was kept once is changed from then on, not begun again.
  late ImagingReportText? _kept = widget.request.report;
  late final _findings = TextEditingController(text: _kept?.findings), _impression = TextEditingController(text: _kept?.impression);
  final _why = TextEditingController();

  bool get _correcting => widget.request.may('amend');
  bool get _changed => _findings.text.trim() != (_kept?.findings ?? '') || _impression.text.trim() != (_kept?.impression ?? '');

  @override
  void dispose() {
    for (final c in [_findings, _impression, _why]) {
      c.dispose();
    }
    super.dispose();
  }

  String? get _missing {
    if (_findings.text.trim().isEmpty) return 'Write what was seen';
    if (_impression.text.trim().isEmpty) return 'Write what it means';
    if (!_correcting) return null;
    if (!_changed) return 'Change the report first';
    return _why.text.trim().length < 10 ? 'Write why it is corrected' : null;
  }

  Future<void> _keep() async {
    if (_kept == null) {
      _kept = await widget.repository.write(widget.request.studyId!, findings: _findings.text, impression: _impression.text);
    } else if (_changed) {
      _kept = await widget.repository.change(_kept!.id, from: _kept!.number, findings: _findings.text, impression: _impression.text);
    }
  }

  Future<void> _save({required bool sign}) async {
    if (sign && !await ask(context, title: _correcting ? 'Sign the corrected report?' : 'Sign the report?', text: _correcting ? 'It takes the place of the signed report. Whoever asked is told that it changed, and why.' : 'Whoever asked can read it from then on. After that it can only be corrected with a reason.', yes: 'Sign it', no: 'Not yet')) {
      return;
    }
    String? said;
    await run(() async {
      try {
        if (_correcting) {
          await widget.repository.correct(_kept!.id, findings: _findings.text, impression: _impression.text, reason: _why.text);
          said = 'The corrected report is signed.';
        } else {
          await _keep();
          if (sign) await widget.repository.sign(_kept!.id);
          said = sign ? 'The report is signed. Whoever asked can read it now.' : 'The draft is kept. Only the imaging department sees it.';
        }
      } on ApiException catch (e) {
        if (e.code != 'stale_version') rethrow;
        throw ApiException(status: e.status, code: e.code, message: 'This report was changed in another window. Copy what you wrote here, go back, and open the report again.');
      }
    });
    if (said != null && mounted) Navigator.of(context).pop(said);
  }

  @override
  Widget build(BuildContext context) {
    final r = widget.request, missing = _missing, pictures = r.files.where((f) => f.shows).toList();
    void changed(String _) => setState(() {});
    return Scaffold(
      appBar: AppBar(title: Text(_correcting ? 'Correct the report' : 'Write the report')),
      body: KeepTyping(
        fields: [_why],
        also: () => _changed,
        child: ScreenList(wide: true, children: [
          PatientHeader(name: r.patientName ?? 'Patient', lines: [[r.mrn, ageText(r.born, widget.now()) ?? '', r.sex].where((w) => w.isNotEmpty).join(' · '), r.service]),
          Sides(sideFirst: true, main: [
            Panel(children: [
              const PanelTitle('What was seen'),
              TextField(controller: _findings, minLines: 6, maxLines: 20, maxLength: 20000, onChanged: changed, decoration: const InputDecoration(labelText: 'Findings', alignLabelWithHint: true, counterText: '')),
              const SizedBox(height: 20),
              const PanelTitle('What it means'),
              TextField(controller: _impression, minLines: 2, maxLines: 8, maxLength: 5000, onChanged: changed, decoration: const InputDecoration(labelText: 'Impression', alignLabelWithHint: true, counterText: '', helperText: 'The doctor reads this first.')),
              if (_correcting) ...[
                const SizedBox(height: 20),
                const PanelTitle('Why it is corrected'),
                TextField(controller: _why, minLines: 1, maxLines: 4, maxLength: 500, onChanged: changed, decoration: const InputDecoration(labelText: 'Reason', counterText: '', helperText: 'At least 10 characters. It stands above the report.')),
              ],
            ]),
            problemBanner(),
            Wrap(spacing: 10, runSpacing: 10, children: [
              FilledButton.icon(icon: busy ? buttonSpinner : const Icon(Icons.verified_outlined), label: Text(missing ?? (_correcting ? 'Sign the corrected report' : 'Sign the report')), onPressed: busy || missing != null ? null : () => _save(sign: true)),
              if (!_correcting) OutlinedButton(onPressed: busy || missing != null || !_changed ? null : () => _save(sign: false), child: const Text('Keep as a draft')),
            ]),
          ], side: [
            Panel(children: [const PanelTitle('Why it was asked for'), Text(r.why, style: const TextStyle(color: SaloraColors.ink)), Said('Notes on the examination', r.technique)]),
            if (r.files.isEmpty) const Notice('No picture is attached to this examination.', icon: Icons.warning_amber_rounded, tone: SaloraColors.amber),
            for (final p in pictures.take(4))
              Card(
                margin: const EdgeInsets.only(bottom: 16),
                clipBehavior: Clip.antiAlias,
                color: Colors.black,
                child: SizedBox(height: 260, child: PictureBox(p, repository: widget.repository, onTap: () => openPage(context, PictureScreen(p, request: r, repository: widget.repository)))),
              ),
            if (pictures.length > 4 || pictures.length < r.files.length) PictureRows(r, repository: widget.repository),
          ]),
        ]),
      ),
    );
  }
}

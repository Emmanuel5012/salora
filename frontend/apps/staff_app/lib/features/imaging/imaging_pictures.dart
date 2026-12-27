import 'dart:typed_data';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/files.dart';
import '../../core/api_client.dart';
import '../../core/parts.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/ui.dart';
import '../nursing/ward_part.dart' show openPage;
import '../vitals/vitals_screen.dart' show stamp;
import 'imaging_repository.dart';

const _largest = 50 * 1048576;                    // what the server accepts

/// The pictures and documents of an examination. The server writes down who opened each one, so nothing is fetched before somebody asks for it.
class PictureRows extends StatefulWidget {
  const PictureRows(this.request, {super.key, required this.repository, this.onChanged});

  final Imaging request;
  final ImagingRepository repository;

  /// After a file was taken back. Without it nothing can be taken back from here.
  final void Function(String said)? onChanged;

  @override
  State<PictureRows> createState() => _PictureRowsState();
}

class _PictureRowsState extends State<PictureRows> with Busy {
  Future<void> _open(ImagingPicture p) async {
    if (p.shows) {
      await openPage(context, PictureScreen(p, request: widget.request, repository: widget.repository));
    } else {
      await run(() async => openFile(p.name, p.mime, await widget.repository.picture(p.id)));
    }
  }

  Future<void> _takeBack(ImagingPicture p) async {
    final why = await showDialog<String>(
      context: context,
      builder: (_) => ReasonDialog(title: 'Take back this file?', text: '"${p.name}" is deleted. Who did it, when and why stays on record.', yes: 'Take it back', min: 5, common: const ['It belongs to another patient', 'The wrong file']),
    );
    if (why == null || !mounted) return;
    String? said;
    await run(() async {
      await widget.repository.takeBack(p.id, why);
      said = '"${p.name}" was taken back.';
    });
    if (said != null) widget.onChanged?.call(said!);
  }

  @override
  Widget build(BuildContext context) => Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        problemBanner(),
        Rows(titleHead: 'File', children: [
          for (final p in widget.request.files)
            RowCard(
              leading: ToneIcon(p.shows ? Icons.image_outlined : Icons.description_outlined, SaloraColors.info),
              title: p.name,
              text: [p.sizeText, if (p.at != null) stamp(p.at!), if (p.by.isNotEmpty) 'attached by ${p.by}', if (!p.shows && !canUseFiles) 'opens on a computer'].join(' · '),
              trailing: widget.onChanged != null && widget.request.may('attach') ? IconButton(tooltip: 'Take back ${p.name}', icon: const Icon(Icons.delete_outline), onPressed: busy ? null : () => _takeBack(p)) : null,
              onTap: busy || !(p.shows || canUseFiles) ? null : () => _open(p),
            ),
        ]),
      ]);
}

/// Asks for a file and keeps it with the examination. Gives back what to tell the person, or null when they changed their mind.
Future<String?> attachPicture(ImagingRepository repository, String studyId) async {
  final file = await chooseFile(kinds: '.png,.jpg,.jpeg,.pdf,.dcm');
  if (file == null) return null;
  if (file.size > _largest) throw ApiException(status: 422, code: 'too_large', message: 'This file is larger than 50 MB. Export a smaller picture and attach that.');
  await repository.attach(studyId, file.name, await file.read());
  return '"${file.name}" is attached.';
}

/// One picture, fetched when it is on the page.
class PictureBox extends StatefulWidget {
  const PictureBox(this.picture, {super.key, required this.repository, this.fit = BoxFit.contain, this.onTap});

  final ImagingPicture picture;
  final ImagingRepository repository;
  final BoxFit fit;
  final VoidCallback? onTap;

  @override
  State<PictureBox> createState() => _PictureBoxState();
}

class _PictureBoxState extends State<PictureBox> with AutomaticKeepAliveClientMixin {
  Uint8List? _bytes;
  String? _error;

  @override
  bool get wantKeepAlive => true;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final b = await widget.repository.picture(widget.picture.id);
      if (mounted) setState(() => _bytes = b);
    } catch (e) {
      if (mounted) setState(() => _error = friendlyError(e));
    }
  }

  @override
  Widget build(BuildContext context) {
    super.build(context);
    if (_error != null) return Center(child: Padding(padding: const EdgeInsets.all(16), child: ErrorBanner(_error!)));
    if (_bytes == null) return const Center(child: CircularProgressIndicator(semanticsLabel: 'Loading the picture'));
    final words = 'Picture of the examination: ${widget.picture.name}';
    final image = Image.memory(
      _bytes!,
      fit: widget.fit,
      semanticLabel: words,
      errorBuilder: (_, __, ___) => const Center(child: Padding(padding: EdgeInsets.all(16), child: ErrorBanner('This picture cannot be shown. The file may be damaged.'))),
    );
    return widget.onTap == null ? image : Semantics(button: true, label: '$words. Open it larger', child: InkWell(onTap: widget.onTap, child: ExcludeSemantics(child: image)));
  }
}

/// A picture as large as the window, to look closely. Whose it is stays on the page.
class PictureScreen extends StatelessWidget {
  const PictureScreen(this.picture, {super.key, required this.request, this.repository});

  final ImagingPicture picture;
  final Imaging request;
  final ImagingRepository? repository;

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: Text(picture.name)),
        body: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Material(
            color: Colors.white,
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 12),
              child: Text(
                [request.patientName ?? 'Patient', if (request.mrn.isNotEmpty) request.mrn, if (request.born.isNotEmpty) 'born ${request.born}', request.service].join(' · '),
                style: const TextStyle(color: SaloraColors.ink, fontWeight: FontWeight.w700),
              ),
            ),
          ),
          Expanded(
            child: ColoredBox(
              color: Colors.black,
              child: InteractiveViewer(maxScale: 8, child: Center(child: PictureBox(picture, repository: repository ?? ImagingRepository(context.read<Session>().api)))),
            ),
          ),
        ]),
      );
}

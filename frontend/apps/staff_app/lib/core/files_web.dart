// The browser's own file dialog: a plug-in would do the same with more code to keep up to date.
// ignore_for_file: avoid_web_libraries_in_flutter, deprecated_member_use
import 'dart:async';
import 'dart:html' as html;
import 'dart:typed_data';

typedef ChosenFile = ({String name, int size, Future<Uint8List> Function() read});

const canUseFiles = true;

/// The file the person picks, or null when they change their mind. [kinds] is what the dialog offers: ".pdf,.png".
Future<ChosenFile?> chooseFile({required String kinds}) {
  final done = Completer<ChosenFile?>();
  final input = html.FileUploadInputElement()..accept = kinds;
  input.onChange.first.then((_) {
    final file = (input.files ?? const []).firstOrNull;
    if (!done.isCompleted) done.complete(file == null ? null : (name: file.name, size: file.size, read: () => _read(file)));
  });
  input.on['cancel'].first.then((_) {
    if (!done.isCompleted) done.complete(null);
  });
  input.click();
  return done.future;
}

Future<Uint8List> _read(html.File file) async {
  final reader = html.FileReader()..readAsArrayBuffer(file);
  await reader.onLoadEnd.first;
  final got = reader.result;
  if (got is Uint8List) return got;
  if (got is ByteBuffer) return got.asUint8List();
  throw const FormatException('The file could not be read.');
}

/// A PDF opens beside the app; anything else is saved for the program that can read it.
void openFile(String name, String mime, Uint8List bytes) {
  final pdf = mime == 'application/pdf';
  final url = html.Url.createObjectUrlFromBlob(html.Blob([bytes], pdf ? mime : 'application/octet-stream'));
  final link = html.AnchorElement(href: url);
  pdf ? link.target = '_blank' : link.download = name;
  link.click();
  Timer(const Duration(minutes: 1), () => html.Url.revokeObjectUrl(url));
}

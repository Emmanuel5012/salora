import 'dart:io';

import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';

import 'screens.dart';

/// The tests' own font draws every letter as a wide block, which would report text as too wide when it is not. Flutter ships the phone's font.
Future<void> _realLetters() async {
  final files = Directory('${Platform.environment['FLUTTER_ROOT']}/bin/cache/artifacts/material_fonts').listSync().whereType<File>();
  final loader = FontLoader('Roboto');
  for (final weight in ['regular', 'medium', 'bold']) {
    final file = files.firstWhere((f) => f.path.toLowerCase().endsWith('roboto-$weight.ttf'));
    loader.addFont(file.readAsBytes().then((b) => ByteData.view(b.buffer)));
  }
  await loader.load();
}

void main() {
  setUpAll(_realLetters);

  testWidgets('nothing is cut off on a small phone with text at double size', (t) => everyScreen(t, const Size(320, 6000), 2, (_) async {}));

  // What is left beside the menu on a common office screen, on the smallest computer the workspace is for, and with large text.
  for (final (width, text) in [(1176.0, 1.0), (944.0, 1.0), (1176.0, 1.6)]) {
    testWidgets('nothing is cut off on a computer, ${width.toInt()} wide, text x$text', (t) => everyScreen(t, Size(width, 4000), text, (_) async {}, desk: true));
  }

  testWidgets('nothing is cut off on a tablet, and content keeps a readable width', (t) => everyScreen(t, const Size(1024, 3000), 1, (_) async {}));
}

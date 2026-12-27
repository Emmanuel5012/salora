import 'dart:io';

import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';

import 'screens.dart';

/// The tests' own font draws every letter as a wide block, which would report text as too wide when it is not.
Future<void> _realLetters() async {
  final files = Directory('${Platform.environment['FLUTTER_ROOT']}/bin/cache/artifacts/material_fonts').listSync().whereType<File>();
  final loader = FontLoader('Roboto');
  for (final weight in ['regular', 'medium', 'bold']) {
    loader.addFont(files.firstWhere((f) => f.path.toLowerCase().endsWith('roboto-$weight.ttf')).readAsBytes().then((b) => ByteData.view(b.buffer)));
  }
  await loader.load();
}

void main() {
  setUpAll(_realLetters);

  for (final (width, text) in [(320.0, 2.0), (360.0, 1.3), (820.0, 1.0), (820.0, 2.0)]) {
    testWidgets('nothing is cut off, ${width.toInt()} wide, text x$text', (t) => everyScreen(t, Size(width, 6000), text, (_) async {}));
  }
}

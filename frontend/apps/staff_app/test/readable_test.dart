import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'screens.dart';

/// Uses the tests' own block letters on purpose: thin real letters blur into the background in a test picture and are measured as too pale.
void main() {
  testWidgets('on a phone: buttons are big enough and named, and words can be read on their background', (t) async {
    final handle = t.ensureSemantics();
    await everyScreen(t, const Size(390, 3000), 1, (name) async {
      await expectLater(t, meetsGuideline(androidTapTargetGuideline), reason: name);
      await expectLater(t, meetsGuideline(labeledTapTargetGuideline), reason: name);
      await expectLater(t, meetsGuideline(textContrastGuideline), reason: name);
    });
    handle.dispose();
  });

  // With a mouse a target may be smaller than under a finger, but it must be named and readable all the same.
  testWidgets('on a computer: buttons are named, and words can be read on their background', (t) async {
    final handle = t.ensureSemantics();
    await everyScreen(t, const Size(1176, 3000), 1, (name) async {
      await expectLater(t, meetsGuideline(labeledTapTargetGuideline), reason: name);
      await expectLater(t, meetsGuideline(textContrastGuideline), reason: name);
    }, desk: true);
    handle.dispose();
  });
}

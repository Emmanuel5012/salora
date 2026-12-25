import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_core/theme.dart';

double contrast(Color a, Color b) {
  final (x, y) = (a.computeLuminance(), b.computeLuminance());
  return ((x > y ? x : y) + 0.05) / ((x > y ? y : x) + 0.05);
}

void main() {
  const tones = {'tealDeep': SaloraColors.tealDeep, 'blue': SaloraColors.blue, 'violet': SaloraColors.violet, 'amber': SaloraColors.amber, 'green': SaloraColors.green, 'red': SaloraColors.red, 'muted': SaloraColors.muted, 'text': SaloraColors.text};

  test('every tone can be read on white, on the page and on its own tint', () {
    for (final MapEntry(key: name, value: tone) in tones.entries) {
      for (final back in [Colors.white, SaloraColors.page, Color.alphaBlend(tone.withOpacity(0.12), Colors.white)]) {
        expect(contrast(tone, back), greaterThanOrEqualTo(4.5), reason: '$name on $back');
      }
    }
  });

  test('white can be read on buttons, dark cards and the whole gradient', () {
    for (final back in [SaloraColors.teal, SaloraColors.navy, SaloraColors.red, ...SaloraColors.band.colors]) {
      expect(contrast(Colors.white, back), greaterThanOrEqualTo(4.5), reason: '$back');
    }
  });

  test('the words on tinted parts of the theme can be read, and field borders can be seen', () {
    final s = saloraTheme().colorScheme;
    for (final (ink, back) in [(s.onPrimaryContainer, s.primaryContainer), (s.onSecondaryContainer, s.secondaryContainer), (s.onErrorContainer, s.errorContainer), (s.onSurfaceVariant, s.surface), (s.primary, SaloraColors.page)]) {
      expect(contrast(ink, back), greaterThanOrEqualTo(4.5), reason: '$ink on $back');
    }
    expect(contrast(s.outline, Colors.white), greaterThanOrEqualTo(3));
  });
}

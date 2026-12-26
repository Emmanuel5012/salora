import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:salora_core/theme.dart';

double contrast(Color a, Color b) {
  final (x, y) = (a.computeLuminance(), b.computeLuminance());
  return ((x > y ? x : y) + 0.05) / ((x > y ? y : x) + 0.05);
}

void main() {
  const tones = {'brandStrong': SaloraColors.brandStrong, 'info': SaloraColors.info, 'accent': SaloraColors.accent, 'amber': SaloraColors.amber, 'green': SaloraColors.green, 'red': SaloraColors.red, 'muted': SaloraColors.muted, 'text': SaloraColors.text};

  test('every tone can be read on white, on the page and on its own tint', () {
    for (final MapEntry(key: name, value: tone) in tones.entries) {
      for (final back in [Colors.white, SaloraColors.page, SaloraColors.soft(tone)]) {
        expect(contrast(tone, back), greaterThanOrEqualTo(4.5), reason: '$name on $back');
      }
    }
  });

  test('white can be read on buttons, dark cards and the whole gradient', () {
    for (final back in [SaloraColors.brand, SaloraColors.indigo, SaloraColors.red, ...SaloraColors.band.colors]) {
      expect(contrast(Colors.white, back), greaterThanOrEqualTo(4.5), reason: '$back');
    }
    expect(contrast(SaloraColors.onDark, SaloraColors.indigo), greaterThanOrEqualTo(4.5));
  });

  test('the words on tinted parts of the theme can be read, and field borders can be seen', () {
    final s = saloraTheme().colorScheme;
    for (final (ink, back) in [(s.onPrimaryContainer, s.primaryContainer), (s.onSecondaryContainer, s.secondaryContainer), (s.onErrorContainer, s.errorContainer), (s.onSurfaceVariant, s.surface), (s.primary, SaloraColors.page)]) {
      expect(contrast(ink, back), greaterThanOrEqualTo(4.5), reason: '$ink on $back');
    }
    expect(contrast(s.outline, Colors.white), greaterThanOrEqualTo(3));
  });

  test('the apps and the websites use the same colours', () {
    final css = File('../../../marketplace-web/src/app/tokens.css').readAsStringSync();
    const pairs = {
      'brand': SaloraColors.brand,
      'brand-strong': SaloraColors.brandStrong,
      'brand-press': SaloraColors.brandPress,
      'brand-soft': SaloraColors.brandSoft,
      'brand-line': SaloraColors.brandLine,
      'accent-text': SaloraColors.accent,
      'accent-soft': SaloraColors.accentSoft,
      'indigo': SaloraColors.indigo,
      'on-dark': SaloraColors.onDark,
      'info-text': SaloraColors.info,
      'info-soft': SaloraColors.infoSoft,
      'warn-text': SaloraColors.amber,
      'warn-soft': SaloraColors.amberSoft,
      'good-text': SaloraColors.green,
      'good-soft': SaloraColors.greenSoft,
      'bad': SaloraColors.red,
      'bad-press': SaloraColors.redPress,
      'bad-soft': SaloraColors.redSoft,
      'bad-line': SaloraColors.redLine,
      'ink': SaloraColors.ink,
      'text': SaloraColors.text,
      'muted': SaloraColors.muted,
      'line': SaloraColors.line,
      'field-line': SaloraColors.fieldLine,
      'off': SaloraColors.off,
      'off-text': SaloraColors.offText,
      'bg': SaloraColors.page,
    };
    for (final MapEntry(key: name, value: colour) in pairs.entries) {
      final hex = RegExp('--$name: #([0-9a-f]{6});').firstMatch(css)?.group(1);
      expect(hex, colour.value.toRadixString(16).substring(2), reason: '--$name');
    }
  });
}

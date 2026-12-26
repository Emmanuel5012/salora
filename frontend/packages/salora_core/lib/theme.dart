import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';

/// The colours shared with the two websites (the same values as marketplace-web/src/app/tokens.css; a test compares them). What each one is for is in
/// documentation/DESIGN_SYSTEM.md. [brandStrong], [accent], [info], [amber], [green], [red], [muted] and [text] can be read as words on white, on the
/// page and on their own soft tint. [brand] is for buttons and icons: use [brandStrong] for brand-coloured words on a tint.
abstract final class SaloraColors {
  static const brand = Color(0xFF5B5BEA);
  static const brandStrong = Color(0xFF4A48CC);
  static const brandPress = Color(0xFF3E3A93);
  static const brandSoft = Color(0xFFEDEBFD);
  static const brandLine = Color(0xFFCBC8F6);
  static const accent = Color(0xFF6A45C9);
  static const accentSoft = Color(0xFFF1ECFC);

  /// Behind white words: the first card on a screen, messages at the bottom.
  static const indigo = Color(0xFF2D2C72);

  static const info = Color(0xFF1D6772);
  static const infoSoft = Color(0xFFE6F5F7);
  static const amber = Color(0xFF8A4A08);
  static const amberSoft = Color(0xFFFFF3E5);
  static const green = Color(0xFF1F6B41);
  static const greenSoft = Color(0xFFE8F6ED);

  /// Emergencies, refusals and anything that cannot be undone. Not decoration.
  static const red = Color(0xFFB3262E);
  static const redPress = Color(0xFF8C1B22);
  static const redSoft = Color(0xFFFDEEEE);
  static const redLine = Color(0xFFF3CDCF);

  static const ink = Color(0xFF171527);
  static const text = Color(0xFF393847);
  static const muted = Color(0xFF63616D);
  static const line = Color(0xFFEDEDF4);
  static const fieldLine = Color(0xFF8A87A3);
  static const off = Color(0xFFEDEDF4);
  static const offText = Color(0xFF6F6D80);
  static const page = Color(0xFFF7F5FE);

  /// Quieter words on [indigo].
  static const onDark = Color(0xFFD9D8F2);

  /// Behind white text at the top of the sign-in and home screens.
  static const band = LinearGradient(begin: Alignment.topLeft, end: Alignment.bottomRight, colors: [indigo, brand, Color(0xFF7A55D8)], stops: [0, 0.58, 1]);

  static final _soft = {brand: brandSoft, brandStrong: brandSoft, accent: accentSoft, info: infoSoft, amber: amberSoft, green: greenSoft, red: redSoft, muted: off};

  /// The pale background that goes with a tone.
  static Color soft(Color tone) => _soft[tone] ?? Color.alphaBlend(tone.withOpacity(0.1), Colors.white);
}

/// How round things are: fields and small tiles, cards, and the large panel at the top of a screen.
abstract final class SaloraRadius {
  static const field = 10.0;
  static const card = 16.0;
  static const panel = 24.0;
}

/// Light on every phone: the app does not follow the phone's dark mode.
ThemeData saloraTheme() {
  final scheme = ColorScheme.fromSeed(seedColor: SaloraColors.brand).copyWith(
    primary: SaloraColors.brand,
    primaryContainer: SaloraColors.brandSoft,
    onPrimaryContainer: SaloraColors.brandStrong,
    secondary: SaloraColors.accent,
    secondaryContainer: SaloraColors.brandSoft,
    onSecondaryContainer: SaloraColors.brandStrong,
    tertiary: SaloraColors.info,
    error: SaloraColors.red,
    errorContainer: SaloraColors.redSoft,
    onErrorContainer: SaloraColors.redPress,
    surface: Colors.white,
    surfaceTint: Colors.transparent,
    onSurface: SaloraColors.text,
    onSurfaceVariant: SaloraColors.muted,
    outline: SaloraColors.fieldLine,
    outlineVariant: SaloraColors.line,
  );
  OutlineInputBorder box(Color color, [double width = 1]) => OutlineInputBorder(borderRadius: BorderRadius.circular(SaloraRadius.field), borderSide: BorderSide(color: color, width: width));
  const line = BorderSide(color: SaloraColors.line);
  // Whoever works with a keyboard sees a clear ring around the button they are on.
  ButtonStyle ringed(ButtonStyle s, Color ring) => s.copyWith(side: WidgetStateProperty.resolveWith((states) => states.contains(WidgetState.focused) ? BorderSide(color: ring, width: 2.5) : s.side?.resolve(states)));
  return ThemeData(
    useMaterial3: true,
    focusColor: SaloraColors.brandLine,
    hoverColor: SaloraColors.brand.withOpacity(0.06),
    visualDensity: VisualDensity.standard,
    colorScheme: scheme,
    scaffoldBackgroundColor: SaloraColors.page,
    appBarTheme: AppBarTheme(
      backgroundColor: SaloraColors.page,
      foregroundColor: SaloraColors.ink,
      surfaceTintColor: Colors.transparent,
      elevation: 0,
      scrolledUnderElevation: 0,
      titleTextStyle: Typography.material2021(platform: defaultTargetPlatform).black.titleLarge?.copyWith(color: SaloraColors.ink, fontSize: 20, fontWeight: FontWeight.w700),
    ),
    tabBarTheme: const TabBarTheme(labelColor: SaloraColors.brandStrong, unselectedLabelColor: SaloraColors.muted, indicatorColor: SaloraColors.brand, dividerColor: SaloraColors.line),
    cardTheme: CardTheme(color: Colors.white, surfaceTintColor: Colors.transparent, elevation: 3, shadowColor: const Color(0x332D2C72), shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(SaloraRadius.card), side: line)),
    dividerTheme: const DividerThemeData(color: SaloraColors.line),
    navigationBarTheme: NavigationBarThemeData(
      backgroundColor: Colors.white,
      surfaceTintColor: Colors.transparent,
      indicatorColor: SaloraColors.brandSoft,
      iconTheme: WidgetStateProperty.resolveWith((s) => IconThemeData(color: s.contains(WidgetState.selected) ? SaloraColors.brandStrong : SaloraColors.muted)),
      labelTextStyle: WidgetStateProperty.resolveWith((s) => TextStyle(fontSize: 12, fontWeight: s.contains(WidgetState.selected) ? FontWeight.w700 : FontWeight.w500, color: s.contains(WidgetState.selected) ? SaloraColors.brandStrong : SaloraColors.muted)),
    ),
    chipTheme: const ChipThemeData(backgroundColor: Colors.white, selectedColor: SaloraColors.brandSoft, side: line, shape: StadiumBorder()),
    filledButtonTheme: FilledButtonThemeData(style: ringed(FilledButton.styleFrom(minimumSize: const Size(64, 48), disabledBackgroundColor: SaloraColors.off, disabledForegroundColor: SaloraColors.offText), SaloraColors.ink)),
    outlinedButtonTheme: OutlinedButtonThemeData(style: ringed(OutlinedButton.styleFrom(minimumSize: const Size(64, 48), backgroundColor: Colors.white, foregroundColor: SaloraColors.brandStrong, side: const BorderSide(color: SaloraColors.brandLine)), SaloraColors.brandPress)),
    textButtonTheme: TextButtonThemeData(style: ringed(const ButtonStyle(), SaloraColors.brand)),
    iconButtonTheme: IconButtonThemeData(style: ringed(const ButtonStyle(), SaloraColors.brand)),
    inputDecorationTheme: InputDecorationTheme(
      filled: true,
      fillColor: Colors.white,
      enabledBorder: box(scheme.outline),
      disabledBorder: box(SaloraColors.line),
      focusedBorder: box(SaloraColors.brand, 2),
      errorBorder: box(SaloraColors.red),
      focusedErrorBorder: box(SaloraColors.red, 2),
    ),
    floatingActionButtonTheme: const FloatingActionButtonThemeData(backgroundColor: SaloraColors.brand, foregroundColor: Colors.white),
    dialogTheme: DialogTheme(backgroundColor: Colors.white, surfaceTintColor: Colors.transparent, shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(SaloraRadius.panel))),
    popupMenuTheme: PopupMenuThemeData(color: Colors.white, surfaceTintColor: Colors.transparent, shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12))),
    snackBarTheme: const SnackBarThemeData(backgroundColor: SaloraColors.indigo),
  );
}

/// An icon on a soft square of its own colour, so the home screen's entries are easy to tell apart.
class ToneIcon extends StatelessWidget {
  const ToneIcon(this.icon, this.tone, {super.key});

  final IconData icon;
  final Color tone;

  @override
  Widget build(BuildContext context) => Container(
        width: 44,
        height: 44,
        decoration: BoxDecoration(color: SaloraColors.soft(tone), borderRadius: BorderRadius.circular(12)),
        child: Icon(icon, color: tone),
      );
}

/// White text on the brand colours.
class ColorBand extends StatelessWidget {
  const ColorBand({super.key, required this.title, required this.subtitle, this.centered = false});

  final String title;
  final String subtitle;
  final bool centered;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final align = centered ? TextAlign.center : TextAlign.start;
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(20),
      decoration: BoxDecoration(gradient: SaloraColors.band, borderRadius: BorderRadius.circular(SaloraRadius.panel)),
      child: Column(
        crossAxisAlignment: centered ? CrossAxisAlignment.center : CrossAxisAlignment.start,
        children: [
          Text(title, style: text.headlineSmall?.copyWith(color: Colors.white, fontWeight: FontWeight.w700), textAlign: align),
          const SizedBox(height: 4),
          Text(subtitle, style: text.bodyLarge?.copyWith(color: Colors.white), textAlign: align),
        ],
      ),
    );
  }
}

import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';

/// The colours shared with the two websites. Every tone can be read as text on white and on its own soft background (checked in theme_test.dart),
/// except [teal], which is for buttons and icons: use [tealDeep] for teal words on a tint.
abstract final class SaloraColors {
  static const teal = Color(0xFF087F75);
  static const tealDeep = Color(0xFF075E59);
  static const blue = Color(0xFF2455D6);
  static const violet = Color(0xFF6D28D9);
  static const amber = Color(0xFF8F4B00);
  static const green = Color(0xFF0D6A47);

  /// Emergencies, refusals and anything that cannot be undone. Not decoration.
  static const red = Color(0xFFB42318);

  static const navy = Color(0xFF142B45);
  static const text = Color(0xFF243447);
  static const muted = Color(0xFF5C6B80);
  static const line = Color(0xFFE2E8F0);
  static const page = Color(0xFFF5F9FA);
  static const tealSoft = Color(0xFFE1F3F0);
  static const blueSoft = Color(0xFFE8EEFF);
  static const redSoft = Color(0xFFFEF1F0);

  /// Behind white text at the top of the sign-in and home screens.
  static const band = LinearGradient(begin: Alignment.topLeft, end: Alignment.bottomRight, colors: [tealDeep, teal, blue], stops: [0, 0.5, 1]);
}

/// Light on every phone: the app does not follow the phone's dark mode.
ThemeData saloraTheme() {
  final scheme = ColorScheme.fromSeed(seedColor: SaloraColors.teal).copyWith(
    primary: SaloraColors.teal,
    primaryContainer: SaloraColors.tealSoft,
    onPrimaryContainer: SaloraColors.tealDeep,
    secondary: SaloraColors.blue,
    secondaryContainer: SaloraColors.tealSoft,
    onSecondaryContainer: SaloraColors.tealDeep,
    tertiary: SaloraColors.violet,
    error: SaloraColors.red,
    errorContainer: SaloraColors.redSoft,
    onErrorContainer: const Color(0xFF8C1B12),
    surface: Colors.white,
    surfaceTint: Colors.transparent,
    onSurface: SaloraColors.text,
    onSurfaceVariant: SaloraColors.muted,
    outline: const Color(0xFF7C8BA0),
    outlineVariant: SaloraColors.line,
  );
  OutlineInputBorder box(Color color, [double width = 1]) => OutlineInputBorder(borderRadius: BorderRadius.circular(12), borderSide: BorderSide(color: color, width: width));
  const line = BorderSide(color: SaloraColors.line);
  return ThemeData(
    useMaterial3: true,
    visualDensity: VisualDensity.standard,
    colorScheme: scheme,
    scaffoldBackgroundColor: SaloraColors.page,
    appBarTheme: AppBarTheme(
      backgroundColor: Colors.white,
      foregroundColor: SaloraColors.navy,
      surfaceTintColor: Colors.transparent,
      elevation: 0,
      scrolledUnderElevation: 0,
      shape: const Border(bottom: line),
      titleTextStyle: Typography.material2021(platform: defaultTargetPlatform).black.titleLarge?.copyWith(color: SaloraColors.navy, fontSize: 20, fontWeight: FontWeight.w700),
    ),
    tabBarTheme: const TabBarTheme(labelColor: SaloraColors.tealDeep, unselectedLabelColor: SaloraColors.muted, indicatorColor: SaloraColors.teal, dividerColor: SaloraColors.line),
    cardTheme: CardTheme(color: Colors.white, surfaceTintColor: Colors.transparent, elevation: 0, shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16), side: line)),
    dividerTheme: const DividerThemeData(color: SaloraColors.line),
    navigationBarTheme: const NavigationBarThemeData(backgroundColor: Colors.white, surfaceTintColor: Colors.transparent, indicatorColor: SaloraColors.tealSoft),
    chipTheme: const ChipThemeData(backgroundColor: Colors.white, selectedColor: SaloraColors.tealSoft, side: line, shape: StadiumBorder()),
    filledButtonTheme: FilledButtonThemeData(style: FilledButton.styleFrom(minimumSize: const Size(64, 48))),
    outlinedButtonTheme: OutlinedButtonThemeData(style: OutlinedButton.styleFrom(minimumSize: const Size(64, 48), backgroundColor: Colors.white, foregroundColor: SaloraColors.tealDeep, side: const BorderSide(color: Color(0xFFB9C6D3)))),
    inputDecorationTheme: InputDecorationTheme(
      filled: true,
      fillColor: Colors.white,
      enabledBorder: box(scheme.outline),
      disabledBorder: box(SaloraColors.line),
      focusedBorder: box(SaloraColors.teal, 2),
      errorBorder: box(SaloraColors.red),
      focusedErrorBorder: box(SaloraColors.red, 2),
    ),
    floatingActionButtonTheme: const FloatingActionButtonThemeData(backgroundColor: SaloraColors.teal, foregroundColor: Colors.white),
    dialogTheme: DialogTheme(backgroundColor: Colors.white, surfaceTintColor: Colors.transparent, shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(20))),
    popupMenuTheme: PopupMenuThemeData(color: Colors.white, surfaceTintColor: Colors.transparent, shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12))),
    snackBarTheme: const SnackBarThemeData(backgroundColor: SaloraColors.navy),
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
        decoration: BoxDecoration(color: Color.alphaBlend(tone.withOpacity(0.14), Colors.white), borderRadius: BorderRadius.circular(12)),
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
      decoration: BoxDecoration(gradient: SaloraColors.band, borderRadius: BorderRadius.circular(16)),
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

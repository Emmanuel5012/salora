import 'package:flutter/material.dart';

/// The colours shared with the two websites. Each tone reads clearly on its own soft background and under white text.
abstract final class SaloraColors {
  static const teal = Color(0xFF0B6B60);
  static const blue = Color(0xFF1D4ED8);
  static const violet = Color(0xFF6D28D9);
  static const coral = Color(0xFFB93815);
  static const amber = Color(0xFF8A5300);
  static const green = Color(0xFF1B6B3A);

  static const page = Color(0xFFF1F9F8);
  static const tealSoft = Color(0xFFD8F3EE);
  static const blueSoft = Color(0xFFE2EBFF);
  static const coralSoft = Color(0xFFFFE8DF);

  /// Behind white text at the top of the sign-in and home screens.
  static const band = LinearGradient(colors: [teal, Color(0xFF0B6480), blue]);
}

/// Light on every phone: the app does not follow the phone's dark mode.
ThemeData saloraTheme() {
  final scheme = ColorScheme.fromSeed(seedColor: SaloraColors.teal).copyWith(
    primary: SaloraColors.teal,
    primaryContainer: SaloraColors.tealSoft,
    onPrimaryContainer: const Color(0xFF052F2A),
    secondary: SaloraColors.blue,
    secondaryContainer: SaloraColors.blueSoft,
    onSecondaryContainer: const Color(0xFF0F2A75),
    tertiary: SaloraColors.coral,
    tertiaryContainer: SaloraColors.coralSoft,
    onTertiaryContainer: const Color(0xFF5C1A08),
  );
  return ThemeData(
    useMaterial3: true,
    visualDensity: VisualDensity.standard,
    colorScheme: scheme,
    scaffoldBackgroundColor: SaloraColors.page,
    appBarTheme: const AppBarTheme(backgroundColor: SaloraColors.teal, foregroundColor: Colors.white, surfaceTintColor: Colors.transparent),
    // The only tabs in the app sit in the coloured app bar.
    tabBarTheme: const TabBarTheme(labelColor: Colors.white, unselectedLabelColor: Color(0xFFD5EBE9), indicatorColor: Colors.white),
    cardTheme: const CardTheme(color: Colors.white, surfaceTintColor: Colors.transparent, elevation: 1),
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

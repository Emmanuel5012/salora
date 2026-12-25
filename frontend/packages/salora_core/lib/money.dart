// Money is kept in whole minor units (kobo) everywhere, never as a fraction, so there is no rounding.

/// 1234567 -> "₦12,345.67". The currency is the naira (the system is for Nigeria).
String formatNaira(int minor) {
  final negative = minor < 0;
  final v = minor.abs();
  final whole = (v ~/ 100).toString();
  final kobo = (v % 100).toString().padLeft(2, '0');
  final grouped = whole.replaceAllMapped(RegExp(r'\B(?=(\d{3})+(?!\d))'), (_) => ',');
  return '${negative ? '-' : ''}₦$grouped.$kobo';
}

/// What a person typed ("5000", "5,000.50", "₦ 5000") as whole kobo, or null when it is not a valid positive amount with at most two decimals.
int? parseNaira(String text) {
  var t = text.trim().replaceAll('₦', '').replaceAll(',', '').replaceAll(' ', '');
  if (t.isEmpty) return null;
  final m = RegExp(r'^(\d{1,12})(?:\.(\d{1,2}))?$').firstMatch(t);
  if (m == null) return null;
  final whole = int.parse(m.group(1)!);
  final kobo = int.parse((m.group(2) ?? '').padRight(2, '0'));
  final total = whole * 100 + kobo;
  return total > 0 ? total : null;
}

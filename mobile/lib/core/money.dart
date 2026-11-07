/// Rupee formatting with Indian digit grouping. Amounts are integer paise end to end (never floating point).
String inr(int paise) {
  final neg = paise < 0;
  final abs = paise.abs();
  final rupees = abs ~/ 100;
  final p = abs % 100;
  var s = rupees.toString();
  if (s.length > 3) {
    final last3 = s.substring(s.length - 3);
    var rest = s.substring(0, s.length - 3);
    final parts = <String>[];
    while (rest.length > 2) {
      parts.insert(0, rest.substring(rest.length - 2));
      rest = rest.substring(0, rest.length - 2);
    }
    if (rest.isNotEmpty) parts.insert(0, rest);
    s = '${parts.join(',')},$last3';
  }
  return '${neg ? '-' : ''}₹$s${p == 0 ? '' : '.${p.toString().padLeft(2, '0')}'}';
}

/// Parse a rupee amount typed or spoken as digits ("1,000", "500") to paise. Returns null if not a positive number.
int? rupeesToPaise(String input) {
  final digits = input.replaceAll(RegExp(r'[^0-9]'), '');
  if (digits.isEmpty) return null;
  final v = int.tryParse(digits);
  if (v == null || v <= 0) return null;
  return v * 100;
}

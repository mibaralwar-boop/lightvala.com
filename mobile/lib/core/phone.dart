/// Indian mobile number normalisation — the SAME rules as the server (AuthService::normalizePhone):
/// drop every non-digit, then strip a leading 91 from 12 digits or a leading 0 from 11 digits; the result must be
/// a 10-digit number starting with 6-9. Returns null when it is not a valid Indian mobile number.
///
/// Accepts what people actually paste or type: "+91 98765 43210", "+91-98765-43210", "919876543210",
/// "09876543210", "(98765) 43210". The PIN / password is never normalised or trimmed.
String? normalizeIndianMobile(String input) {
  var d = input.replaceAll(RegExp(r'\D'), '');
  if (d.length == 12 && d.startsWith('91')) d = d.substring(2);
  if (d.length == 11 && d.startsWith('0')) d = d.substring(1);
  return RegExp(r'^[6-9]\d{9}$').hasMatch(d) ? d : null;
}

/// A PIN typed on a Hindi keyboard arrives as Devanagari digits (१२३४५६); PINs are stored as ASCII digits.
/// A secret made ONLY of digits is mapped to ASCII digits; a password with letters is returned exactly as typed.
/// Same rule as the server (AuthService::canonicalSecret) — needed here too so older servers also accept it.
String canonicalSecret(String secret) {
  if (secret.isEmpty || !RegExp(r'^[0-9०-९]+$').hasMatch(secret)) return secret;
  final b = StringBuffer();
  for (final r in secret.runes) {
    b.writeCharCode(r >= 0x0966 && r <= 0x096F ? 0x30 + (r - 0x0966) : r);
  }
  return b.toString();
}

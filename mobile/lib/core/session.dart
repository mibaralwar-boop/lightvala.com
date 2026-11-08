import 'dart:convert';

import 'ids.dart';
import 'kv.dart';

/// Login session on this phone. Token + install id live in secure storage only (never SharedPreferences / files).
/// The install id is random per installation; the server binds the account to its hash (one active phone per account).
class Session {
  Session(this.kv);
  final SecureKV kv;

  String? token;
  String? installId;
  Map<String, dynamic>? user;
  String firm = '';

  Future<void> load() async {
    installId = await kv.read('install_id');
    if (installId == null) {
      installId = 'and-${randomId(16)}';
      await kv.write('install_id', installId!);
    }
    token = await kv.read('token');
    firm = await kv.read('firm') ?? '';
    final u = await kv.read('user');
    try {
      user = u == null ? null : jsonDecode(u) as Map<String, dynamic>;
      if (token == null || user == null || !['ADMIN', 'MANAGER', 'LABOUR'].contains(role)) await clear();
    } on FormatException {
      await clear();
    } on TypeError {
      await clear();
    }
  }

  Future<void> save(String newToken, Map<String, dynamic> newUser, String firmCode) async {
    if (newToken.isEmpty || !['ADMIN', 'MANAGER', 'LABOUR'].contains(newUser['role'])) {
      throw const FormatException('Invalid login session');
    }
    // Publish only after secure storage succeeds; token is the final commit marker.
    await kv.delete('token');
    await kv.write('user', jsonEncode(newUser));
    await kv.write('firm', firmCode);
    await kv.write('token', newToken);
    token = newToken;
    user = newUser;
    firm = firmCode;
  }

  Future<void> updateUser(Map<String, dynamic> newUser) async {
    user = newUser;
    await kv.write('user', jsonEncode(newUser));
  }

  /// Logout / revoked device: forget the token but keep the install id (it identifies this installation).
  Future<void> clear() async {
    token = null;
    user = null;
    await kv.delete('token');
    await kv.delete('user');
  }

  bool get loggedIn => token != null && user != null;
  String get role => (user?['role'] as String?) ?? '';
  List<String> get caps => ((user?['capabilities'] as List?) ?? const []).cast<String>();
  bool can(String cap) => role == 'ADMIN' || caps.contains(cap);
  bool get isLabour => role == 'LABOUR';
  /// Driver is a MANAGER capability template, not a role.
  bool get isDriverOnly => role == 'MANAGER' && caps.contains('driver') && !caps.contains('events.manage');
}

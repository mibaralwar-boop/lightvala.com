import 'dart:convert';

import 'ids.dart';
import 'kv.dart';

/// Secure storage could not save the login on this phone (Android Keystore / encrypted storage failure).
/// The login itself succeeded on the server; the app shows a specific message instead of a silent failure.
class SessionStoreError implements Exception {
  SessionStoreError(this.cause);
  final Object cause;
  @override
  String toString() => 'SessionStoreError(${cause.runtimeType})'; // never the token or the user record
}

/// Login session on this phone. Token + install id live in secure storage only (never SharedPreferences / files).
/// The install id is random per installation; the server binds the account to its hash (one active phone per account).
class Session {
  Session(this.kv);
  final SecureKV kv;

  String? token;
  String? installId;
  Map<String, dynamic>? user;
  String firm = '';

  /// True when secure storage failed while starting and was reset (the user simply logs in again).
  bool storageWasReset = false;

  static const roles = ['ADMIN', 'MANAGER', 'LABOUR'];

  Future<String?> _read(String key) async {
    try {
      return await kv.read(key);
    } catch (_) {
      // v0.7.0: some phones throw (Keystore key lost after an update/restore). Never crash the app on start:
      // forget that value and continue; worst case the user logs in again (a new install id may need approval).
      storageWasReset = true;
      try { await kv.delete(key); } catch (_) {}
      return null;
    }
  }

  Future<void> load() async {
    installId = await _read('install_id');
    if (installId == null || installId!.length < 16) {
      installId = 'and-${randomId(16)}';
      try { await kv.write('install_id', installId!); } catch (_) { storageWasReset = true; }
    }
    token = await _read('token');
    firm = await _read('firm') ?? '';
    final u = await _read('user');
    try {
      user = u == null ? null : jsonDecode(u) as Map<String, dynamic>;
      if (token == null || user == null || !roles.contains(role)) await clear();
    } on FormatException {
      await clear();
    } on TypeError {
      await clear();
    }
  }

  Future<void> save(String newToken, Map<String, dynamic> newUser, String firmCode) async {
    if (newToken.isEmpty || !roles.contains(newUser['role'])) {
      throw const FormatException('Invalid login session');
    }
    // Publish only after secure storage succeeds; token is the final commit marker.
    try {
      await kv.delete('token');
      await kv.write('user', jsonEncode(newUser));
      await kv.write('firm', firmCode);
      await kv.write('token', newToken);
    } catch (e) {
      try { await kv.delete('token'); } catch (_) {}
      throw SessionStoreError(e);
    }
    token = newToken;
    user = newUser;
    firm = firmCode;
  }

  Future<void> updateUser(Map<String, dynamic> newUser) async {
    user = newUser;
    try { await kv.write('user', jsonEncode(newUser)); } catch (_) {} // in-memory copy is authoritative for this run
  }

  /// Logout / revoked device: forget the token but keep the install id (it identifies this installation).
  Future<void> clear() async {
    token = null;
    user = null;
    try { await kv.delete('token'); } catch (_) {}
    try { await kv.delete('user'); } catch (_) {}
  }

  bool get loggedIn => token != null && user != null;
  String get role => (user?['role'] as String?) ?? '';
  List<String> get caps => ((user?['capabilities'] as List?) ?? const []).whereType<String>().toList();
  bool can(String cap) => role == 'ADMIN' || caps.contains(cap);
  bool get isLabour => role == 'LABOUR';
  /// Driver is a MANAGER capability template, not a role.
  bool get isDriverOnly => role == 'MANAGER' && caps.contains('driver') && !caps.contains('events.manage');
}

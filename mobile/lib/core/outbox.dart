import 'dart:convert';
import 'dart:io';

import 'package:path/path.dart' as p;
import 'package:sqflite/sqflite.dart';

import 'api.dart';
import 'crypto_box.dart';

/// One queued request. Its idempotency key is fixed at creation, so every retry is the SAME request for the server.
class OutboxItem {
  OutboxItem({required this.id, required this.kind, required this.path, required this.body, required this.idempotencyKey, this.owner, this.filePath, this.attempts = 0, this.lastError, this.createdAt});
  final int? id;
  final String? owner;
  final String kind; // 'json' | 'photo'
  final String path;
  final Map<String, dynamic> body;
  final String idempotencyKey;
  final String? filePath;
  int attempts;
  String? lastError;
  final DateTime? createdAt;

  Map<String, dynamic> toJson() => {'owner': owner, 'kind': kind, 'path': path, 'body': body, 'idem': idempotencyKey, 'file': filePath};
  static OutboxItem fromJson(int id, Map<String, dynamic> j, int attempts, String? err, DateTime created) => OutboxItem(
      id: id, owner: j['owner'] as String?, kind: j['kind'] as String, path: j['path'] as String, body: (j['body'] as Map).cast<String, dynamic>(), idempotencyKey: j['idem'] as String,
      filePath: j['file'] as String?, attempts: attempts, lastError: err, createdAt: created);
}

/// Storage for the outbox; payloads are stored ENCRYPTED (AES-GCM, key in secure storage).
abstract class OutboxStore {
  Future<int> add(String sealed);
  Future<List<(int, String, int, String?, DateTime)>> pending();
  Future<void> remove(int id);
  Future<void> markFailed(int id, String error, {bool dead = false});
  Future<int> count();
  /// Every row including parked (dead) ones, for the "भेजना बाकी" screen.
  Future<List<(int, String, int, String?, DateTime, bool)>> all();
}

class SqfliteOutboxStore implements OutboxStore {
  SqfliteOutboxStore._(this._db);
  final Database _db;
  static Future<SqfliteOutboxStore> open({DatabaseFactory? factory, String? path}) async {
    final f = factory ?? databaseFactory;
    final file = path ?? p.join(await f.getDatabasesPath(), 'outbox_v2.db');
    final db = await f.openDatabase(file, options: OpenDatabaseOptions(version: 1, onCreate: (db, _) async {
      await db.execute('CREATE TABLE outbox (id INTEGER PRIMARY KEY AUTOINCREMENT, payload TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, last_error TEXT, dead INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL)');
    }));
    return SqfliteOutboxStore._(db);
  }

  @override
  Future<int> add(String sealed) => _db.insert('outbox', {'payload': sealed, 'created_at': DateTime.now().millisecondsSinceEpoch});
  @override
  Future<List<(int, String, int, String?, DateTime)>> pending() async => (await _db.query('outbox', where: 'dead = 0', orderBy: 'id'))
      .map((r) => (r['id'] as int, r['payload'] as String, r['attempts'] as int, r['last_error'] as String?, DateTime.fromMillisecondsSinceEpoch(r['created_at'] as int)))
      .toList();
  @override
  Future<void> remove(int id) => _db.delete('outbox', where: 'id = ?', whereArgs: [id]);
  @override
  Future<void> markFailed(int id, String error, {bool dead = false}) =>
      _db.rawUpdate('UPDATE outbox SET attempts = attempts + 1, last_error = ?, dead = ? WHERE id = ?', [error, dead ? 1 : 0, id]);
  @override
  Future<int> count() async => Sqflite.firstIntValue(await _db.rawQuery('SELECT COUNT(*) FROM outbox WHERE dead = 0')) ?? 0;
  @override
  Future<List<(int, String, int, String?, DateTime, bool)>> all() async => (await _db.query('outbox', orderBy: 'id'))
      .map((r) => (r['id'] as int, r['payload'] as String, r['attempts'] as int, r['last_error'] as String?, DateTime.fromMillisecondsSinceEpoch(r['created_at'] as int), (r['dead'] as int) == 1))
      .toList();
  Future<List<String>> rawPayloadsForTest() async => (await _db.query('outbox')).map((r) => r['payload'] as String).toList();
}

class MemoryOutboxStore implements OutboxStore {
  final rows = <int, (String, int, String?, bool, DateTime)>{};
  int _seq = 0;
  @override
  Future<int> add(String sealed) async { rows[++_seq] = (sealed, 0, null, false, DateTime.now()); return _seq; }
  @override
  Future<List<(int, String, int, String?, DateTime)>> pending() async =>
      rows.entries.where((e) => !e.value.$4).map((e) => (e.key, e.value.$1, e.value.$2, e.value.$3, e.value.$5)).toList();
  @override
  Future<void> remove(int id) async => rows.remove(id);
  @override
  Future<void> markFailed(int id, String error, {bool dead = false}) async { final r = rows[id]!; rows[id] = (r.$1, r.$2 + 1, error, dead, r.$5); }
  @override
  Future<int> count() async => rows.values.where((r) => !r.$4).length;
  @override
  Future<List<(int, String, int, String?, DateTime, bool)>> all() async => rows.entries.map((e) => (e.key, e.value.$1, e.value.$2, e.value.$3, e.value.$5, e.value.$4)).toList();
}

/// Offline-first queue: actions taken without network are kept (encrypted) and sent in order when the network is back.
/// The server is authoritative; nothing here is ever shown as "approved" or "verified" before the server says so.
class Outbox {
  Outbox(this.store, this.box, this.api);
  final OutboxStore store;
  final CryptoBox box;
  final ApiClient api;
  bool _flushing = false;

  String? get _owner {
    final ss = api.session;
    final id = ss.user?['id'];
    return ss.loggedIn && id is String && ss.firm.isNotEmpty
        ? jsonEncode([api.baseUrl, ss.firm, id]) : null;
  }

  OutboxItem _bind(OutboxItem item) {
    final owner = _owner;
    if (owner == null || (item.owner != null && item.owner != owner)) {
      throw StateError('Outbox requires its authenticated owner');
    }
    if (item.path.startsWith('/auth/') || item.path.startsWith('/platform/')) throw StateError('Authentication cannot be queued');
    return OutboxItem(id: item.id, owner: owner, kind: item.kind, path: item.path,
        body: item.body, idempotencyKey: item.idempotencyKey, filePath: item.filePath);
  }

  Future<void> _persist(OutboxItem item) async => store.add(await box.seal(jsonEncode(item.toJson())));
  Future<void> enqueue(OutboxItem item) => _persist(_bind(item));
  Future<int> pendingCount() async {
    var count = 0;
    final owner = _owner;
    if (owner == null) return 0;
    for (final (_, sealed, _, _, _) in await store.pending()) {
      try {
        final j = jsonDecode(await box.unseal(sealed)) as Map;
        if (j['owner'] == owner) count++;
      } catch (_) { /* retain unreadable legacy rows for recovery */ }
    }
    return count;
  }

  Future<int> unownedCount() async {
    var count = 0;
    for (final (_, sealed, _, _, _) in await store.pending()) {
      try {
        final j = jsonDecode(await box.unseal(sealed)) as Map;
        if (j['owner'] == null) count++;
      } catch (_) { count++; }
    }
    return count;
  }

  /// Paths whose unsent drafts the worker may throw away. Never: duty stop, attendance, advances or any money.
  static const discardable = ['/voice/reports', '/media/photos', '/me/work-updates', '/me/meals', '/me/disputes'];

  /// The signed-in user's own queued items (newest last), parked ones flagged `needsReview`.
  Future<List<QueuedView>> items() async {
    final owner = _owner;
    if (owner == null) return const [];
    final out = <QueuedView>[];
    for (final (id, sealed, attempts, err, created, dead) in await store.all()) {
      try {
        final j = jsonDecode(await box.unseal(sealed)) as Map;
        if (j['owner'] != owner) continue;
        final path = j['path'] as String;
        out.add(QueuedView(id, path, j['kind'] as String, attempts, err, created, dead, discardable.contains(path)));
      } catch (_) { /* unreadable legacy rows are kept for recovery, not shown */ }
    }
    return out;
  }

  /// Remove one of the user's own unsent drafts. Refused for anything that is not a safe draft.
  Future<bool> discard(int id) async {
    for (final v in await items()) {
      if (v.id == id && v.canDiscard) { await store.remove(id); return true; }
    }
    return false;
  }

  /// Try the request now; queue it if offline. Returns the server data, or null when queued.
  Future<Map<String, dynamic>?> sendOrQueue(OutboxItem item) async {
    final bound = _bind(item);
    try {
      return await _send(bound);
    } on OfflineError {
      await _persist(bound);
      return null;
    }
  }

  Future<Map<String, dynamic>> _send(OutboxItem i) async {
    if (i.owner == null || i.owner != _owner) throw StateError('Outbox owner changed');
    if (i.kind == 'photo') {
      final f = File(i.filePath!);
      return api.uploadPhoto(i.path, f, i.body.map((k, v) => MapEntry(k, '$v')), idempotencyKey: i.idempotencyKey);
    }
    return api.post(i.path, i.body, idempotencyKey: i.idempotencyKey);
  }

  /// Send queued items in order. Stops at the first network failure (keeps order); permanent errors are parked.
  Future<int> flush() async {
    if (_flushing || _owner == null) return 0;
    final owner = _owner;
    _flushing = true;
    var sent = 0;
    try {
      for (final (id, sealed, attempts, err, created) in await store.pending()) {
        if (_owner != owner) break;
        OutboxItem item;
        try {
          item = OutboxItem.fromJson(id, jsonDecode(await box.unseal(sealed)) as Map<String, dynamic>, attempts, err, created);
        } catch (_) { continue; } // preserve corrupt/legacy payloads, never submit them
        if (item.owner != owner) continue; // quarantine unowned rows, retain other accounts' work
        if (_owner != owner) break;
        try {
          await _send(item);
          await store.remove(id);
          sent++;
        } on OfflineError {
          break;
        } on ApiError catch (e) {
          if (e.permanent) {
            await store.markFailed(id, e.code, dead: true);
          } else {
            await store.markFailed(id, e.code);
            break;
          }
        }
      }
    } finally {
      _flushing = false;
    }
    return sent;
  }
}

/// What the "भेजना बाकी" screen shows about one queued request (never the encrypted body).
class QueuedView {
  QueuedView(this.id, this.path, this.kind, this.attempts, this.lastError, this.createdAt, this.needsReview, this.canDiscard);
  final int id;
  final String path, kind;
  final int attempts;
  final String? lastError;
  final DateTime createdAt;
  final bool needsReview, canDiscard;
}

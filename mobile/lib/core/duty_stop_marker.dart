import 'dart:convert';

import 'kv.dart';

/// v0.7.5 (Labour 360 L03): remembers that the worker pressed Off Duty on THIS phone but the server has not confirmed yet
/// (no network, server error, app killed). While it exists the app never restarts GPS for that duty, even if a stale
/// server answer still says ON_DUTY; it keeps re-sending the same idempotent stop until the server agrees.
class DutyStopMarker {
  DutyStopMarker(this.kv);
  final SecureKV kv;
  static const _key = 'duty_stop_pending';

  Future<PendingStop?> read() async {
    try {
      final raw = await kv.read(_key);
      if (raw == null) return null;
      final j = jsonDecode(raw) as Map<String, dynamic>;
      return PendingStop(j['duty_id'] as String?, j['key'] as String, DateTime.parse(j['at'] as String));
    } catch (_) {
      return null;
    }
  }

  Future<PendingStop> mark(String? dutyId, String idempotencyKey) async {
    final p = PendingStop(dutyId, idempotencyKey, DateTime.now().toUtc());
    try { await kv.write(_key, jsonEncode({'duty_id': dutyId, 'key': idempotencyKey, 'at': p.at.toIso8601String()})); } catch (_) {}
    return p;
  }

  Future<void> clear() async { try { await kv.delete(_key); } catch (_) {} }
}

class PendingStop {
  PendingStop(this.dutyId, this.idempotencyKey, this.at);
  final String? dutyId;
  final String idempotencyKey;
  final DateTime at;
  /// A stop pressed for duty X also covers an unknown duty id (GPS was never started on the phone).
  bool covers(String? serverDutyId) => dutyId == null || serverDutyId == null || dutyId == serverDutyId;
}

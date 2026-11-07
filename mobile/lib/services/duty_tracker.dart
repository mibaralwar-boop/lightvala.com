import 'dart:async';

import 'package:geolocator/geolocator.dart';

import '../core/api.dart';
import '../core/ids.dart';

/// One location fix as sent to POST /duty/locations.
class Fix {
  Fix(this.t, this.lat, this.lng, this.acc, this.mock, this.speed);
  final DateTime t;
  final double lat, lng;
  final double? acc, speed;
  final bool mock;
  Map<String, dynamic> toJson() => {'t': t.toUtc().toIso8601String(), 'lat': lat, 'lng': lng, if (acc != null) 'acc': acc!.round(), 'mock': mock, if (speed != null) 'speed': speed, 'id': randomId(8)};
}

/// Where fixes come from. Production: Geolocator with an Android FOREGROUND service notification (no background-location
/// permission). Tests: a fake stream.
abstract class FixSource {
  Stream<Fix> start(int intervalSec);
  Future<void> stop();
}

class GeolocatorFixSource implements FixSource {
  StreamSubscription<Position>? _sub;
  final _ctrl = StreamController<Fix>.broadcast();
  @override
  Stream<Fix> start(int intervalSec) {
    final settings = AndroidSettings(
      accuracy: LocationAccuracy.high,
      distanceFilter: 15,
      intervalDuration: Duration(seconds: intervalSec),
      // Visible, persistent notification while On Duty; tracking stops with it. Wording is shown to the worker.
      foregroundNotificationConfig: const ForegroundNotificationConfig(
        notificationTitle: 'ड्यूटी चालू — लोकेशन ली जा रही है',
        notificationText: 'ड्यूटी बंद करते ही लोकेशन लेना बंद हो जाएगा',
        enableWakeLock: false,
        setOngoing: true,
      ),
    );
    _sub = Geolocator.getPositionStream(locationSettings: settings).listen(
      (p) => _ctrl.add(Fix(p.timestamp, p.latitude, p.longitude, p.accuracy, p.isMocked, p.speed)),
      onError: (_) {},
    );
    return _ctrl.stream;
  }

  @override
  Future<void> stop() async {
    await _sub?.cancel();
    _sub = null;
  }
}

/// Collects fixes ONLY between start() and stop(). Uploads in batches; obeys the server's "tracking: STOP"
/// (e.g. duty ended elsewhere, device changed, auto-off). Off Duty stops collection locally FIRST, then tells the server.
class DutyTracker {
  DutyTracker({required this.api, required this.source, this.batchMax = 20, this.flushEvery = const Duration(seconds: 60)});
  final ApiClient api;
  final FixSource source;
  final int batchMax;
  final Duration flushEvery;

  String? _dutyId;
  StreamSubscription<Fix>? _sub;
  Timer? _timer;
  final List<Map<String, dynamic>> _buffer = [];
  int intervalSec = 30;
  void Function(String reason)? onServerStop;

  bool get active => _dutyId != null;
  int get buffered => _buffer.length;

  Future<void> start(String dutySessionId, {int interval = 30}) async {
    if (_dutyId == dutySessionId) return;
    await stop(flush: false);
    _dutyId = dutySessionId;
    intervalSec = interval;
    _sub = source.start(intervalSec).listen((f) {
      if (_dutyId == null) return; // never keep a fix after Off Duty
      _buffer.add(f.toJson());
      if (_buffer.length >= batchMax) flush();
    });
    _timer = Timer.periodic(flushEvery, (_) => flush());
  }

  /// Off Duty: stop the location stream and the foreground notification immediately. Unsent fixes from the
  /// on-duty period are flushed once (server still checks they are inside the duty window); nothing new is collected.
  Future<void> stop({bool flush = true}) async {
    final id = _dutyId;
    await _sub?.cancel();
    _sub = null;
    _timer?.cancel();
    _timer = null;
    await source.stop();
    if (flush && id != null && _buffer.isNotEmpty) await _upload(id);
    _dutyId = null;
    _buffer.clear();
  }

  Future<void> flush() async {
    final id = _dutyId;
    if (id == null || _buffer.isEmpty) return;
    await _upload(id);
  }

  Future<void> _upload(String id) async {
    final batch = _buffer.take(batchMax).toList();
    try {
      final r = await api.post('/duty/locations', {'duty_session_id': id, 'samples': batch});
      _buffer.removeRange(0, batch.length);
      final next = r['next_interval_sec'];
      if (next is int && next > 0) intervalSec = next;
      if (r['tracking'] == 'STOP') {
        await stop(flush: false);
        onServerStop?.call((r['reason'] ?? 'SERVER') as String);
      }
    } on OfflineError {
      // keep the buffer (bounded) and retry on the next tick
      if (_buffer.length > 500) _buffer.removeRange(0, _buffer.length - 500);
    }
  }
}

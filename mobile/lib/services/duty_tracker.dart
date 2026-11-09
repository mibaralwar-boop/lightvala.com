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
  int _generation = 0;
  bool _uploading = false;
  Future<void> _sourceIdle = Future<void>.value();
  void Function(String reason)? onServerStop;

  bool get active => _dutyId != null;
  String? get dutyId => _dutyId;
  int get buffered => _buffer.length;

  Future<void> start(String dutySessionId, {int interval = 30}) async {
    if (_dutyId == dutySessionId) return;
    final generation = _generation + 1;
    await stop(flush: false);
    if (generation != _generation) return;
    _dutyId = dutySessionId;
    intervalSec = interval;
    _listen(generation);
    _timer = Timer.periodic(flushEvery, (_) => flush());
  }

  void _listen(int generation) {
    _sub = source.start(intervalSec).listen((f) {
      if (_dutyId == null || generation != _generation) return;
      _buffer.add(f.toJson());
      if (_buffer.length > 500) _buffer.removeAt(0);
      if (_buffer.length >= batchMax) flush();
    });
  }

  Future<void> _endSource(StreamSubscription<Fix>? sub) {
    final done = _sourceIdle.then((_) async {
      await sub?.cancel();
      await source.stop();
    });
    _sourceIdle = done.catchError((Object _) {});
    return done;
  }

  Future<void> stop({bool flush = true}) async {
    final id = _dutyId;
    final batch = _buffer.take(batchMax).toList();
    _generation++;
    _dutyId = null; // invalidate collection and late responses immediately
    _buffer.clear();
    final sub = _sub;
    _sub = null;
    _timer?.cancel();
    _timer = null;
    await _endSource(sub);
    if (flush && !_uploading && id != null && batch.isNotEmpty) {
      try {
        final r = await api.post('/duty/locations', {'duty_session_id': id, 'samples': batch});
        final next = r['next_interval_sec'];
        if (_dutyId == null && next is int && next > 0) intervalSec = next;
      }
      on OfflineError { /* collection is stopped even without connectivity */ }
      on ApiError { /* expired/revoked duty cannot keep tracking alive */ }
    }
  }

  Future<void> flush() async {
    final id = _dutyId;
    if (id == null || _buffer.isEmpty || _uploading) return;
    _uploading = true;
    final generation = _generation;
    final batch = _buffer.take(batchMax).toList();
    final ids = batch.map((f) => f['id']).toSet();
    try {
      final r = await api.post('/duty/locations', {'duty_session_id': id, 'samples': batch});
      if (generation != _generation || id != _dutyId) return;
      _buffer.removeWhere((f) => ids.contains(f['id']));
      if (r['tracking'] == 'STOP') {
        await stop(flush: false);
        onServerStop?.call((r['reason'] ?? 'SERVER') as String);
        return;
      }
      final next = r['next_interval_sec'];
      if (next is int && next > 0 && next != intervalSec) {
        intervalSec = next;
        final sub = _sub;
        _sub = null;
        await _endSource(sub);
        if (generation == _generation && id == _dutyId) _listen(generation);
      }
    } on OfflineError {
      // Retain the bounded batch, including stable sample identities, for retry.
    } on ApiError catch (e) {
      if (e.status == 401 || e.status == 403) {
        if (generation == _generation) await stop(flush: false);
      }
    } finally {
      _uploading = false;
    }
  }
}

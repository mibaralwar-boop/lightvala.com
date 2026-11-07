import 'package:flutter_test/flutter_test.dart';

import 'fakes.dart';

void main() {
  test('collects only between start and stop; Off Duty stops the source before anything else', () async {
    final (sv, server, src, _) = await makeServices(user: labourUser);
    server.routes['POST /duty/locations'] = (200, {'accepted': 2, 'rejected': 0, 'tracking': 'CONTINUE', 'next_interval_sec': 120});
    src.emit(1, 1); // before start: no stream yet, ignored
    await sv.tracker.start('duty-1');
    src.emit(27.55, 76.63);
    src.emit(27.56, 76.64);
    await Future<void>.delayed(Duration.zero);
    expect(sv.tracker.buffered, 2);
    await sv.tracker.stop();
    expect(src.stopped, isTrue);
    expect(sv.tracker.active, isFalse);
    final body = server.bodyOf('POST /duty/locations');
    expect(body['duty_session_id'], 'duty-1');
    expect((body['samples'] as List).length, 2);
    expect(sv.tracker.intervalSec, 120, reason: 'server-adaptive interval adopted');
    src.emit(28, 77);
    await Future<void>.delayed(Duration.zero);
    expect(sv.tracker.buffered, 0, reason: 'nothing collected after Off Duty');
  });

  test('server says STOP (auto-off / device changed) → tracking stops on the phone', () async {
    final (sv, server, src, _) = await makeServices(user: labourUser);
    server.routes['POST /duty/locations'] = (200, {'accepted': 0, 'rejected': 1, 'tracking': 'STOP', 'reason': 'NOT_ON_DUTY'});
    String? reason;
    sv.tracker.onServerStop = (r) => reason = r;
    await sv.tracker.start('duty-2');
    src.emit(27.55, 76.63);
    await Future<void>.delayed(Duration.zero);
    await sv.tracker.flush();
    expect(sv.tracker.active, isFalse);
    expect(src.stopped, isTrue);
    expect(reason, 'NOT_ON_DUTY');
  });

  test('offline: fixes are kept (bounded) and sent later', () async {
    final (sv, server, src, _) = await makeServices(user: labourUser);
    server.offline = true;
    await sv.tracker.start('duty-3');
    src.emit(1, 1);
    await Future<void>.delayed(Duration.zero);
    await sv.tracker.flush();
    expect(sv.tracker.buffered, 1);
    server.offline = false;
    server.routes['POST /duty/locations'] = (200, {'accepted': 1, 'tracking': 'CONTINUE'});
    await sv.tracker.flush();
    expect(sv.tracker.buffered, 0);
  });
}

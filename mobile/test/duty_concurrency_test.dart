import 'dart:async';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:lighthouse/core/api.dart';
import 'package:lighthouse/services/duty_tracker.dart';
import 'fakes.dart';

class DelayedStopSource extends FakeFixSource {
  final gate = Completer<void>();
  var stops = 0;
  var starts = 0;
  @override
  Stream<Fix> start(int intervalSec) { starts++; return super.start(intervalSec); }
  @override
  Future<void> stop() async {
    if (stops++ == 0) await gate.future;
    await super.stop();
  }
}

void main() {
  test('Off Duty invalidates a start still waiting for source cleanup', () async {
    final (sv, _, _, _) = await makeServices(user: labourUser);
    final src = DelayedStopSource();
    final tracker = DutyTracker(api: sv.api, source: src);
    final start = tracker.start('delayed-duty');
    await Future<void>.delayed(Duration.zero);
    final stop = tracker.stop(flush: false);
    src.gate.complete();
    await Future.wait([start, stop]);
    expect(tracker.active, isFalse);
    expect(src.starts, 0);
  });
  test('overlapping flush sends once and a late response cannot remove a new duty fix', () async {
    final (sv, _, src, _) = await makeServices(user: labourUser);
    final response = Completer<http.Response>();
    var calls = 0;
    final api = ApiClient(baseUrl: 'https://test.invalid/api/v1', session: sv.session, client: MockClient((_) { calls++; return response.future; }));
    final tracker = DutyTracker(api: api, source: src, flushEvery: const Duration(hours: 1));
    await tracker.start('old-duty');
    src.emit(1, 2);
    await Future<void>.delayed(Duration.zero);
    final first = tracker.flush();
    await Future<void>.delayed(Duration.zero);
    await tracker.flush();
    expect(calls, 1);
    await tracker.stop(flush: false);
    await tracker.start('new-duty');
    src.emit(3, 4);
    await Future<void>.delayed(Duration.zero);
    response.complete(http.Response('{"ok":true,"data":{"tracking":"STOP"}}', 200));
    await first;
    expect(tracker.active, isTrue);
    expect(tracker.buffered, 1);
    await tracker.stop(flush: false);
  });

  test('adaptive interval is applied to the actual source', () async {
    final (sv, server, src, _) = await makeServices(user: labourUser);
    server.routes['POST /duty/locations'] = (200, {'next_interval_sec': 120});
    await sv.tracker.start('duty');
    src.emit(1, 2);
    await Future<void>.delayed(Duration.zero);
    await sv.tracker.flush();
    expect(src.lastInterval, 120);
    await sv.tracker.stop(flush: false);
  });
}

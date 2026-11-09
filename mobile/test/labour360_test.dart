import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:lighthouse/core/outbox.dart';
import 'package:lighthouse/screens/corrections_screen.dart';
import 'package:lighthouse/screens/labour_home.dart';
import 'package:lighthouse/screens/sync_screen.dart';

import 'fakes.dart';

/// v0.7.5 Labour 360 — phone-side duty privacy, tiffin, queue screen and correction requests (fake server, no network).
void main() {
  testWidgets('offline Off Duty survives an app restart: stale ON_DUTY never restarts GPS and the same stop is re-sent', (t) async {
    phoneSize(t);
    final (sv, server, src, _) = await makeServices(user: labourUser);
    server.routes['GET /duty/state'] = (200, {'duty': {'status': 'ON_DUTY', 'id': 'd1', 'started_at': '2026-11-10 03:00:00'}});
    await t.pumpWidget(wrap(sv, const LabourHome()));
    await settle(t);
    expect(sv.tracker.active, isTrue);

    server.offline = true;
    await t.tap(find.byKey(const Key('actDuty')));
    await settle(t);
    expect(src.stopped, isTrue);
    expect(sv.tracker.active, isFalse);
    expect(find.byKey(const Key('stopPending')), findsOneWidget, reason: 'फोन पर लोकेशन बंद; सर्वर अपडेट बाकी');
    expect(find.text('ड्यूटी चालू करें'), findsOneWidget, reason: 'local Off Duty wins on screen');
    final marker = await sv.dutyStop.read();
    expect(marker?.dutyId, 'd1');

    // "restart": a new home screen; network back but the server still says ON (stop not processed yet) and the first
    // stop attempt fails with a server error -> GPS must stay off
    await t.pumpWidget(const SizedBox());
    server.offline = false;
    var stopCalls = 0;
    final keys = <String?>[];
    server.routes['POST /duty/stop'] = (req) { stopCalls++; keys.add(req.headers['idempotency-key']); return stopCalls <= 3 ? (503, {'code': 'busy', 'message_hi': 'व्यस्त', 'message_en': 'busy'}) : (200, {'duty': {'status': 'OFF_DUTY'}}); };
    await sv.outbox.flush(); // let the queued copy fail once like a real retry would
    await t.pumpWidget(wrap(sv, const LabourHome()));
    await settle(t);
    expect(sv.tracker.active, isFalse, reason: 'never restart tracking on a stale ON_DUTY while our stop is pending');
    expect(find.byKey(const Key('stopPending')), findsOneWidget);

    await t.tap(find.text('फिर से भेजें'));
    await settle(t);
    expect(sv.tracker.active, isFalse);
    expect(await sv.dutyStop.read(), isNull, reason: 'server confirmed → marker cleared');
    expect(find.byKey(const Key('stopPending')), findsNothing);
    expect(keys.toSet().length, 1, reason: 'every retry is the SAME idempotent stop: $keys');
  });

  testWidgets('server unreachable is shown, not hidden behind old state', (t) async {
    phoneSize(t);
    final (sv, server, _, _) = await makeServices(user: labourUser);
    server.offline = true;
    await t.pumpWidget(wrap(sv, const LabourHome()));
    await settle(t);
    expect(find.byKey(const Key('serverUnknown')), findsOneWidget);
    expect(sv.tracker.active, isFalse);
  });

  testWidgets('a NEW duty started after the server confirmed stop is tracked normally', (t) async {
    phoneSize(t);
    final (sv, server, _, _) = await makeServices(user: labourUser);
    await sv.dutyStop.mark('old-duty', 'stop-x');
    server.routes['GET /duty/state'] = (200, {'duty': {'status': 'ON_DUTY', 'id': 'new-duty'}});
    await t.pumpWidget(wrap(sv, const LabourHome()));
    await settle(t);
    expect(sv.tracker.active, isTrue);
    expect(sv.tracker.dutyId, 'new-duty');
    expect(await sv.dutyStop.read(), isNull);
    sv.tracker.stop(flush: false).ignore(); // cancels the periodic flush timer synchronously
    await settle(t);
  });

  testWidgets('tiffin: one tap sends one idempotent entry; offline tap is kept as pending', (t) async {
    t.view.physicalSize = const Size(1080, 5200); // tall phone so the whole home screen is on screen
    t.view.devicePixelRatio = 2.75;
    addTearDown(t.view.reset);
    final (sv, server, _, _) = await makeServices(user: labourUser);
    server.routes['GET /duty/state'] = (200, {'duty': {'status': 'OFF_DUTY'}});
    server.routes['GET /me/meals'] = (200, {'today_meals': [], 'self_report_enabled': true});
    server.routes['POST /me/meals'] = (req) => (200, {'meal': {'id': 'm1', 'meal': 'MORNING', 'received': true, 'status': 'RECORDED'}});
    await t.pumpWidget(wrap(sv, const LabourHome()));
    await settle(t);
    await t.tap(find.byKey(const Key('meal-MORNING-yes')));
    await settle(t);
    final body = server.bodyOf('POST /me/meals');
    expect(body['meal'], 'MORNING');
    expect(body['received'], isTrue);
    expect((body['client_submission_id'] as String).startsWith('meal-'), isTrue);

    server.offline = true;
    await t.tap(find.byKey(const Key('meal-EVENING-no')));
    await settle(t);
    expect(await sv.outbox.pendingCount(), 1);
    expect(find.text('भेजना बाकी'), findsWidgets);
  });

  testWidgets('queue screen: photo draft can be discarded after confirmation; duty stop cannot', (t) async {
    phoneSize(t);
    final (sv, server, _, _) = await makeServices(user: labourUser);
    server.offline = true;
    await sv.outbox.enqueue(OutboxItem(id: null, kind: 'json', path: '/duty/stop', body: {}, idempotencyKey: 'stop-1'));
    await sv.outbox.enqueue(OutboxItem(id: null, kind: 'json', path: '/media/photos', body: {'client_submission_id': 'p1'}, idempotencyKey: 'p1'));
    await t.pumpWidget(wrap(sv, const SyncScreen()));
    await settle(t);
    final items = await sv.outbox.items();
    expect(items.length, 2);
    final stop = items.firstWhere((v) => v.path == '/duty/stop');
    final photo = items.firstWhere((v) => v.path == '/media/photos');
    expect(stop.canDiscard, isFalse);
    expect(await sv.outbox.discard(stop.id), isFalse, reason: 'Off Duty can never be thrown away');
    expect(find.byKey(Key('discard-${stop.id}')), findsNothing);
    await t.tap(find.byKey(Key('discard-${photo.id}')));
    await t.pumpAndSettle();
    await t.tap(find.text('रहने दें')); // Cancel is the default → nothing removed
    await settle(t);
    expect((await sv.outbox.items()).length, 2);
    await t.tap(find.byKey(Key('discard-${photo.id}')));
    await t.pumpAndSettle();
    await t.tap(find.byKey(const Key('discardYes')));
    await settle(t);
    expect((await sv.outbox.items()).map((v) => v.path).toList(), ['/duty/stop']);
  });

  testWidgets('correction request: ready sentence, no typing needed, one client id per form', (t) async {
    phoneSize(t);
    final (sv, server, _, _) = await makeServices(user: labourUser);
    var disputes = <Map<String, Object?>>[];
    server.routes['GET /me/disputes'] = (_) => (200, {'disputes': disputes});
    server.routes['POST /me/disputes'] = (req) {
      disputes = [{'id': 'd1', 'category': 'ATTENDANCE', 'message': 'मैं काम पर था, हाज़िरी नहीं लगी', 'status': 'SUBMITTED', 'business_date': '2026-11-10', 'shift_kind': 'DAY', 'events': []}];
      return (200, {'dispute': disputes.first});
    };
    await t.pumpWidget(wrap(sv, const CorrectionsScreen()));
    await settle(t);
    await t.tap(find.byKey(const Key('dispAttendance')));
    await settle(t);
    await t.tap(find.byKey(const Key('quick-quickPresentNoAtt')));
    await t.pump();
    await t.tap(find.byKey(const Key('dispSend')));
    await settle(t);
    final b = server.bodyOf('POST /me/disputes');
    expect(b['category'], 'ATTENDANCE');
    expect(b['message'], 'मैं काम पर था, हाज़िरी नहीं लगी');
    expect(b.containsKey('worker_id'), isFalse, reason: 'worker id always comes from the session');
    expect(find.text('भेजी गई'), findsOneWidget);
  });
}

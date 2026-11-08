import 'dart:convert';
import 'package:flutter_test/flutter_test.dart';
import 'package:lighthouse/core/outbox.dart';
import 'fakes.dart';

void main() {
  test('A queue cannot flush as B; same owner relogin preserves idempotency', () async {
    final (sv, server, _, _) = await makeServices(user: labourUser);
    final item = OutboxItem(id: null, kind: 'json', path: '/me/advances', body: {'amount_paise': 10000}, idempotencyKey: 'owner-fixed-key');
    await sv.outbox.enqueue(item);
    await sv.session.clear();
    expect(await sv.outbox.flush(), 0);
    await sv.session.save('synthetic-b', {...labourUser, 'id': 'u2'}, 'other-firm');
    expect(await sv.outbox.pendingCount(), 0);
    expect(await sv.outbox.flush(), 0);
    expect(server.calls, isEmpty);
    await sv.session.save('synthetic-a', labourUser, 'lightvala');
    server.routes['POST /me/advances'] = (200, {'advance_request': {}});
    expect(await sv.outbox.flush(), 1);
    expect(server.calls.single.headers['Idempotency-Key'], 'owner-fixed-key');
  });

  test('legacy unowned rows are retained and never sent as the current account', () async {
    final (sv, server, _, _) = await makeServices(user: labourUser);
    await sv.outbox.store.add(await sv.outbox.box.seal(jsonEncode({'kind': 'json', 'path': '/me/advances', 'body': {}, 'idem': 'legacy'})));
    expect(await sv.outbox.flush(), 0);
    expect(server.calls, isEmpty);
    expect(await sv.outbox.store.count(), 1);
  });

  test('authentication requests cannot be queued', () async {
    final (sv, _, _, _) = await makeServices(user: labourUser);
    expect(() => sv.outbox.enqueue(OutboxItem(id: null, kind: 'json', path: '/auth/login', body: {}, idempotencyKey: 'never')), throwsStateError);
  });
}

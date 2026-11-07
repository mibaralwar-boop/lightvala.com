import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:lighthouse/core/api.dart';
import 'package:lighthouse/core/crypto_box.dart';
import 'package:lighthouse/core/kv.dart';
import 'package:lighthouse/core/money.dart';
import 'package:lighthouse/core/outbox.dart';
import 'package:lighthouse/core/session.dart';
import 'package:lighthouse/core/strings.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import 'fakes.dart';

void main() {
  group('money', () {
    test('Indian grouping, integer paise', () {
      expect(inr(0), '₹0');
      expect(inr(80000), '₹800');
      expect(inr(400000), '₹4,000');
      expect(inr(12345678900), '₹12,34,56,789');
      expect(inr(-50050), '-₹500.50');
      expect(rupeesToPaise('1,000'), 100000);
      expect(rupeesToPaise('abc'), isNull);
      expect(rupeesToPaise('0'), isNull);
    });
  });

  group('strings', () {
    test('every key has Hindi and English; Hindi is default', () {
      for (final k in S.keys) {
        final v = S.raw(k)!;
        expect(v.length, 2, reason: k);
        expect(v[0].trim(), isNotEmpty, reason: '$k hi');
        expect(v[1].trim(), isNotEmpty, reason: '$k en');
      }
      expect(S('hi').t('startDuty'), 'ड्यूटी चालू करें');
      expect(S('en').t('startDuty'), 'Start duty');
    });
  });

  group('session', () {
    test('install id is random, created once and kept across logout; token only in secure storage', () async {
      final kv = MemoryKV();
      final s = Session(kv);
      await s.load();
      final id = s.installId;
      expect(id, startsWith('and-'));
      await s.save('t1', {'role': 'LABOUR'}, 'lightvala');
      final s2 = Session(kv);
      await s2.load();
      expect(s2.installId, id);
      expect(s2.token, 't1');
      await s2.clear();
      expect(await kv.read('token'), isNull);
      expect(await kv.read('install_id'), id);
    });
    test('driver is a manager capability template, not a role', () async {
      final s = Session(MemoryKV());
      await s.load();
      await s.save('t', {'role': 'MANAGER', 'capabilities': ['driver', 'transport', 'pickup']}, 'f');
      expect(s.isDriverOnly, isTrue);
      expect(s.can('finance.post'), isFalse);
      await s.save('t', {'role': 'MANAGER', 'capabilities': ['driver', 'events.manage']}, 'f');
      expect(s.isDriverOnly, isFalse);
      await s.save('t', {'role': 'ADMIN', 'capabilities': []}, 'f');
      expect(s.can('finance.post'), isTrue);
    });
  });

  group('api client', () {
    test('sends bearer, bound device id and an idempotency key on POST only', () async {
      final (sv, server, _, _) = await makeServices(user: labourUser);
      server.routes['GET /me'] = (200, {'user': labourUser});
      server.routes['POST /me/advances'] = (200, {'advance_request': {}});
      await sv.api.get('/me');
      await sv.api.post('/me/advances', {'amount_paise': 50000, 'client_submission_id': 'a1'}, idempotencyKey: 'key-1');
      final g = server.calls[0], p = server.calls[1];
      expect(g.headers['Authorization'], 'Bearer tok');
      expect(g.headers['X-Device-Id'], sv.session.installId);
      expect(g.headers.containsKey('Idempotency-Key'), isFalse);
      expect(p.headers['Idempotency-Key'], 'key-1');
      expect(jsonDecode(p.body)['amount_paise'], 50000);
    });
    test('errors keep Hindi message and code; 401 notifies; offline is distinct', () async {
      final (sv, server, _, _) = await makeServices(user: labourUser);
      var unauthorized = 0;
      sv.api.onUnauthorized = (_) => unauthorized++;
      server.routes['GET /workers'] = (403, {'code': 'staff_only', 'message_hi': 'आपको यह करने की अनुमति नहीं है।', 'message_en': 'You are not allowed to do this.'});
      server.routes['GET /me'] = (401, {'code': 'device_not_active', 'message_hi': 'यह फोन अब इस खाते से जुड़ा नहीं है।', 'message_en': 'Device binding not active'});
      await expectLater(sv.api.get('/workers'), throwsA(isA<ApiError>().having((e) => e.code, 'code', 'staff_only').having((e) => e.permanent, 'permanent', true)));
      await expectLater(sv.api.get('/me'), throwsA(isA<ApiError>()));
      expect(unauthorized, 1);
      server.offline = true;
      await expectLater(sv.api.get('/me'), throwsA(isA<OfflineError>()));
    });
    test('refuses a non-HTTPS API base', () async {
      final (sv, _, _, _) = await makeServices(user: labourUser);
      final insecure = ApiClient(baseUrl: 'http://lightvala.com/api/v1', session: sv.session);
      expect(() => insecure.get('/health'), throwsStateError);
    });
  });

  group('encrypted outbox (real SQLite via FFI)', () {
    setUpAll(sqfliteFfiInit);
    test('queues offline, stores ciphertext only, replays in order with the SAME idempotency key', () async {
      final (sv, server, _, _) = await makeServices(user: labourUser);
      final store = await SqfliteOutboxStore.open(factory: databaseFactoryFfi, path: inMemoryDatabasePath);
      final kv = MemoryKV();
      final box = await CryptoBox.open(kv);
      final ob = Outbox(store, box, sv.api);
      server.offline = true;
      final r1 = await ob.sendOrQueue(OutboxItem(id: null, kind: 'json', path: '/voice/reports', body: {'client_submission_id': 'v1', 'transcript': 'बीस PAR लाइट लग गई'}, idempotencyKey: 'voice-v1'));
      await ob.sendOrQueue(OutboxItem(id: null, kind: 'json', path: '/me/advances', body: {'amount_paise': 100000, 'client_submission_id': 'a1'}, idempotencyKey: 'a1'));
      expect(r1, isNull);
      expect(await ob.pendingCount(), 2);
      final raw = (await store.rawPayloadsForTest()).join();
      expect(raw.contains('PAR'), isFalse, reason: 'payload must be encrypted at rest');
      expect(raw.contains('amount_paise'), isFalse);
      // wrong key cannot read it
      final other = await CryptoBox.open(MemoryKV());
      await expectLater(other.unseal((await store.rawPayloadsForTest()).first), throwsA(anything));
      server.offline = false;
      server.routes['POST /voice/reports'] = (200, {'results': []});
      server.routes['POST /me/advances'] = (200, {'advance_request': {}});
      expect(await ob.flush(), 2);
      expect(server.paths.where((p) => p.startsWith('POST')).toList(), ['POST /voice/reports', 'POST /me/advances', 'POST /voice/reports', 'POST /me/advances']);
      final sentKeys = server.calls.where((c) => c.method == 'POST').map((c) => c.headers['Idempotency-Key']).toList();
      expect(sentKeys, ['voice-v1', 'a1', 'voice-v1', 'a1'], reason: 'retry reuses the original key');
      expect(await ob.pendingCount(), 0);
    });
    test('permanent error is parked, network error keeps order', () async {
      final (sv, server, _, _) = await makeServices(user: labourUser);
      final ob = Outbox(MemoryOutboxStore(), await CryptoBox.open(MemoryKV()), sv.api);
      server.offline = true;
      for (final p in ['/a', '/b', '/c']) {
        await ob.sendOrQueue(OutboxItem(id: null, kind: 'json', path: p, body: {}, idempotencyKey: 'k$p'));
      }
      server.offline = false;
      server.routes['POST /a'] = (422, {'code': 'invalid_field', 'message_hi': 'x', 'message_en': 'x'});
      server.routes['POST /b'] = (429, {'code': 'rate_limited', 'message_hi': 'x', 'message_en': 'x'});
      expect(await ob.flush(), 0);
      expect(await ob.pendingCount(), 2, reason: '/a parked (permanent), /b and /c wait');
    });
  });
}

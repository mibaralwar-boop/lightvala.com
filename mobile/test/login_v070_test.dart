import 'dart:async';
import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:lighthouse/core/api.dart';
import 'package:lighthouse/core/app_scope.dart';
import 'package:lighthouse/core/crypto_box.dart';
import 'package:lighthouse/core/kv.dart';
import 'package:lighthouse/core/outbox.dart';
import 'package:lighthouse/core/phone.dart';
import 'package:lighthouse/core/session.dart';
import 'package:lighthouse/main.dart';
import 'package:lighthouse/screens/labour_home.dart';
import 'package:lighthouse/screens/login_screen.dart';
import 'package:lighthouse/services/duty_tracker.dart';

import 'fakes.dart';

/// Secure storage that fails like a broken Android Keystore (after reinstall / restore on some phones).
class BrokenKV implements SecureKV {
  BrokenKV({this.failReads = false, this.failWrites = false});
  final bool failReads;
  final bool failWrites;
  final inner = MemoryKV();
  @override
  Future<String?> read(String key) async { if (failReads) throw Exception('keystore'); return inner.read(key); }
  @override
  Future<void> write(String key, String value) async {
    // the installation id must still be writable on first start for the test to reach the login step
    if (failWrites && key != 'install_id') throw Exception('keystore');
    return inner.write(key, value);
  }
  @override
  Future<void> delete(String key) => inner.delete(key);
}

Future<(Services, FakeServer)> servicesWith(SecureKV kv, {http.Client? client}) async {
  final session = Session(kv);
  await session.load();
  final server = FakeServer();
  final api = ApiClient(baseUrl: 'https://lightvala.test/api/v1', session: session, client: client ?? server.client);
  final outbox = Outbox(MemoryOutboxStore(), await CryptoBox.open(MemoryKV()), api);
  final tracker = DutyTracker(api: api, source: FakeFixSource(), flushEvery: const Duration(hours: 1));
  return (Services(session: session, api: api, outbox: outbox, tracker: tracker, voice: FakeVoice(), photoPicker: () async => null), server);
}

Future<void> typeAndLogin(WidgetTester t, String phone, String pin) async {
  await t.enterText(find.byKey(const Key('phone')), phone);
  await t.enterText(find.byKey(const Key('pin')), pin);
  await t.tap(find.byKey(const Key('loginBtn')));
  await settle(t);
}

String? loginMsg(WidgetTester t) {
  final f = find.byKey(const Key('loginMsg'));
  return f.evaluate().isEmpty ? null : t.widget<Text>(f).data;
}

void main() {
  group('phone normalisation matches the server (AuthService::normalizePhone)', () {
    const valid = {
      '9876543210': '9876543210',
      '+91 98765 43210': '9876543210',
      '+91-98765-43210': '9876543210',
      '919876543210': '9876543210',
      '09876543210': '9876543210',
      '(98765) 43210': '9876543210',
      ' 6000000001 ': '6000000001',
    };
    valid.forEach((input, out) => test('accepts [$input]', () => expect(normalizeIndianMobile(input), out)));
    for (final bad in ['', '12345', '5876543210', '98765432101', '+1 9876543210', 'abcdefghij']) {
      test('rejects [$bad]', () => expect(normalizeIndianMobile(bad), isNull));
    }
  });

  group('PIN digits typed on a Hindi keyboard', () {
    test('Devanagari digit PIN becomes ASCII', () => expect(canonicalSecret('४८२९१३'), '482913'));
    test('mixed digits become ASCII', () => expect(canonicalSecret('48२९13'), '482913'));
    test('password with letters is untouched', () => expect(canonicalSecret('Abc१२३4567'), 'Abc१२३4567'));
    test('spaces are not removed by the app', () => expect(canonicalSecret(' 482913'), ' 482913'));
  });

  testWidgets('pasted +91 number and Hindi-digit PIN are sent in the server format', (t) async {
    phoneSize(t);
    final (sv, server, _, _) = await makeServices(token: null);
    server.routes['POST /auth/login'] = (200, {'token': 'synthetic-token', 'user': labourUser});
    server.routes['GET /duty/state'] = (200, {'duty': {'status': 'OFF_DUTY'}});
    await t.pumpWidget(LighthouseApp(services: sv));
    await typeAndLogin(t, '+91 98765-43210', '४८२९१३');
    final body = server.bodyOf('POST /auth/login');
    expect(body['phone'], '9876543210');
    expect(body['secret'], '482913');
    expect(body['client'], 'mobile');
    expect((body['install_id'] as String).length, greaterThanOrEqualTo(16));
    expect(body.containsKey('firm'), isFalse, reason: 'no firm code: the server finds the firm');
    expect(find.byType(LabourHome), findsOneWidget);
  });

  testWidgets('double tap sends exactly one login request', (t) async {
    phoneSize(t);
    // The response is held open (slow mobile network) until both taps happened.
    final gate = Completer<void>();
    var calls = 0;
    final client = MockClient((req) async {
      calls++;
      await gate.future;
      return http.Response.bytes(utf8.encode(jsonEncode({'ok': false, 'error': {'code': 'login_failed', 'message_hi': 'मोबाइल नंबर या पासवर्ड/PIN गलत है।', 'message_en': 'Invalid'}})), 401,
          headers: {'content-type': 'application/json'});
    });
    final (sv, _) = await servicesWith(MemoryKV(), client: client);
    await t.pumpWidget(wrap(sv, const LoginScreen()));
    await t.enterText(find.byKey(const Key('phone')), '9876543210');
    await t.enterText(find.byKey(const Key('pin')), '482913');
    await t.tap(find.byKey(const Key('loginBtn')));
    await t.pump();
    expect(t.widget<FilledButton>(find.byKey(const Key('loginBtn'))).onPressed, isNull, reason: 'button disabled while checking');
    await t.tap(find.byKey(const Key('loginBtn')), warnIfMissed: false);
    await t.pump();
    gate.complete();
    await settle(t);
    expect(calls, 1);
    expect(loginMsg(t), contains('login_failed'));
    expect(loginMsg(t), isNot(contains('482913')));
  });

  testWidgets('new phone: explains Admin approval on lightvala.com, no session', (t) async {
    phoneSize(t);
    final (sv, server, _, _) = await makeServices(token: null);
    server.routes['POST /auth/login'] = (403, {'code': 'device_change_pending', 'message_hi': 'नया फोन है।', 'message_en': 'New device', 'request_id': '0a1b2c3d-1111-2222-3333-444455556666'});
    await t.pumpWidget(wrap(sv, const LoginScreen()));
    await typeAndLogin(t, '9876543210', '482913');
    expect(loginMsg(t), contains('lightvala.com'));
    expect(loginMsg(t), contains('0a1b2c3d'));
    expect(sv.session.loggedIn, isFalse);
  });

  for (final c in [
    (423, 'account_locked', 'बहुत बार गलत कोशिश हुई।'),
    (429, 'rate_limited', 'बहुत ज़्यादा कोशिशें।'),
    (402, 'firm_suspended', 'फर्म की सेवा बंद है।'),
  ]) {
    testWidgets('shows server reason for ${c.$2}', (t) async {
      phoneSize(t);
      final (sv, server, _, _) = await makeServices(token: null);
      server.routes['POST /auth/login'] = (c.$1, {'code': c.$2, 'message_hi': c.$3, 'message_en': c.$2});
      await t.pumpWidget(wrap(sv, const LoginScreen()));
      await typeAndLogin(t, '9876543210', '482913');
      expect(loginMsg(t), contains(c.$3));
      expect(loginMsg(t), contains(c.$2));
      expect(sv.session.loggedIn, isFalse);
    });
  }

  testWidgets('server 5xx is reported as a server problem, not as a wrong PIN', (t) async {
    phoneSize(t);
    final (sv, server, _, _) = await makeServices(token: null);
    server.routes['POST /auth/login'] = (500, {'code': 'server_error', 'message_hi': 'सर्वर में दिक्कत है।', 'message_en': 'Internal error'});
    await t.pumpWidget(wrap(sv, const LoginScreen()));
    await typeAndLogin(t, '9876543210', '482913');
    expect(loginMsg(t), contains('HTTP 500'));
  });

  testWidgets('secure-storage failure after a successful login is shown, not a silent no-op', (t) async {
    phoneSize(t);
    final (sv, server) = await servicesWith(BrokenKV(failWrites: true));
    server.routes['POST /auth/login'] = (200, {'token': 'synthetic-token', 'user': labourUser});
    await t.pumpWidget(LighthouseApp(services: sv));
    await typeAndLogin(t, '9876543210', '482913');
    expect(loginMsg(t), contains('secure_storage'));
    expect(sv.session.loggedIn, isFalse);
    expect(find.byType(LoginScreen), findsOneWidget);
  });

  test('broken secure storage on start never crashes; user is asked to log in again', () async {
    final s = Session(BrokenKV(failReads: true));
    await s.load();
    expect(s.loggedIn, isFalse);
    expect(s.installId, isNotNull);
    expect(s.installId!.length, greaterThanOrEqualTo(16));
    expect(s.storageWasReset, isTrue);
  });

  testWidgets('forced PIN change: mismatch sends nothing, logout always possible', (t) async {
    phoneSize(t);
    final (sv, server, _, _) = await makeServices(user: {...labourUser, 'must_change_secret': true});
    server.routes['POST /auth/logout'] = (200, {'logged_out': true});
    await t.pumpWidget(LighthouseApp(services: sv));
    expect(find.byType(ChangeSecretScreen), findsOneWidget);
    await t.enterText(find.byKey(const Key('curSecret')), '482913');
    await t.enterText(find.byKey(const Key('newSecret')), '730561');
    await t.enterText(find.byKey(const Key('newSecretAgain')), '730562');
    await t.tap(find.byKey(const Key('saveSecret')));
    await settle(t);
    expect(server.paths.where((p) => p == 'POST /auth/secret/change'), isEmpty);
    expect(find.byKey(const Key('changeSecretMsg')), findsOneWidget);
    await t.tap(find.byKey(const Key('changeSecretLogout')));
    await settle(t);
    expect(sv.session.loggedIn, isFalse);
    expect(find.byType(LoginScreen), findsOneWidget);
  });

  testWidgets('forced PIN change success returns to the role home', (t) async {
    phoneSize(t);
    final (sv, server, _, _) = await makeServices(user: {...labourUser, 'must_change_secret': true});
    server.routes['POST /auth/secret/change'] = (200, {'ok': true});
    server.routes['GET /me'] = (200, {'user': labourUser});
    server.routes['GET /duty/state'] = (200, {'duty': {'status': 'OFF_DUTY'}});
    await t.pumpWidget(LighthouseApp(services: sv));
    await t.enterText(find.byKey(const Key('curSecret')), '४८२९१३');
    await t.enterText(find.byKey(const Key('newSecret')), '730561');
    await t.enterText(find.byKey(const Key('newSecretAgain')), '730561');
    await t.tap(find.byKey(const Key('saveSecret')));
    await settle(t);
    expect(jsonEncode(server.bodyOf('POST /auth/secret/change')), jsonEncode({'current': '482913', 'new': '730561'}));
    expect(find.byType(LabourHome), findsOneWidget);
  });
}

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:lighthouse/core/kv.dart';
import 'package:lighthouse/core/session.dart';
import 'package:lighthouse/main.dart';
import 'package:lighthouse/screens/admin_home.dart';
import 'package:lighthouse/screens/driver_home.dart';
import 'package:lighthouse/screens/labour_home.dart';
import 'package:lighthouse/screens/login_screen.dart';
import 'package:lighthouse/screens/manager_home.dart';

import 'fakes.dart';

void main() {
  for (final role in ['ADMIN', 'MANAGER', 'LABOUR', 'DRIVER']) {
    testWidgets('first login routes $role without rebuilding the root', (t) async {
      phoneSize(t);
      final (sv, server, _, _) = await makeServices(token: null);
      final user = {...labourUser, 'role': role == 'DRIVER' ? 'MANAGER' : role,
        'capabilities': role == 'DRIVER' ? ['driver', 'transport'] : <String>[]};
      server.routes['POST /auth/login'] = (200, {'token': 'synthetic-token', 'user': user});
      server.routes['GET /duty/state'] = (200, {'duty': {'status': 'OFF_DUTY'}});
      server.routes['GET /admin/overview'] = (200, {'sites': [], 'money': {}, 'on_duty': {}});
      server.routes['GET /approvals'] = (200, {'groups': []});
      server.routes['GET /lookups'] = (200, {'vehicles': []});
      await t.pumpWidget(LighthouseApp(services: sv));
      await t.enterText(find.byKey(const Key('phone')), '9876543210');
      await t.enterText(find.byKey(const Key('pin')), 'SyntheticSecret123');
      await t.tap(find.byKey(const Key('loginBtn')));
      await settle(t);
      expect(server.paths.where((p) => p == 'POST /auth/login').length, 1);
      expect(find.byType(LoginScreen), findsNothing);
      expect(find.byType(role == 'ADMIN' ? AdminHome : role == 'LABOUR' ? LabourHome : role == 'DRIVER' ? DriverHome : ManagerHome), findsOneWidget);
      final restored = Session(sv.session.kv);
      await restored.load();
      expect(restored.loggedIn, isTrue);
      expect(restored.role, user['role']);
      await sv.session.clear();
      sv.authChanged.changed();
      await settle(t);
      expect(find.byType(LoginScreen), findsOneWidget);
    });
  }

  test('corrupt stored user returns to login without changing installation identity', () async {
    final kv = MemoryKV();
    await kv.write('install_id', 'synthetic-installation');
    await kv.write('token', 'synthetic-token');
    await kv.write('user', '{broken');
    final session = Session(kv);
    await session.load();
    expect(session.loggedIn, isFalse);
    expect(await kv.read('token'), isNull);
    expect(session.installId, 'synthetic-installation');
  });

  test('public login failure never revokes an existing session', () async {
    final (sv, server, _, _) = await makeServices(user: labourUser);
    var revoked = false;
    sv.api.onUnauthorized = (_) { revoked = true; };
    server.routes['POST /auth/login'] = (401, {'code': 'login_failed'});
    try { await sv.api.post('/auth/login', {'phone': '9876543210', 'secret': 'synthetic'}); } catch (_) {}
    expect(server.calls.single.headers.containsKey('Authorization'), isFalse);
    expect(revoked, isFalse);
    expect(sv.session.loggedIn, isTrue);
  });
}

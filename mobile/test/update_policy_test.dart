import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:lighthouse/core/api.dart';
import 'package:lighthouse/core/app_info.dart';
import 'package:lighthouse/core/app_scope.dart';
import 'package:lighthouse/core/crypto_box.dart';
import 'package:lighthouse/core/kv.dart';
import 'package:lighthouse/core/outbox.dart';
import 'package:lighthouse/core/session.dart';
import 'package:lighthouse/core/update_policy.dart';
import 'package:lighthouse/main.dart';
import 'package:lighthouse/screens/labour_home.dart';
import 'package:lighthouse/screens/login_screen.dart';
import 'package:lighthouse/services/duty_tracker.dart';

import 'fakes.dart';

class FakeAppInfo implements AppInfo {
  FakeAppInfo(this.build);
  final int? build;
  final opened = <String>[];
  @override
  Future<int?> buildNumber() async => build;
  @override
  Future<bool> openTrustedUrl(String url) async { opened.add(url); return true; }
}

const play = 'https://play.google.com/store/apps/details?id=com.lightvala.lighthouse';
Map<String, Object> pol({bool enabled = true, bool force = true, int latest = 75, int min = 74, String url = play}) =>
    {'enabled': enabled, 'force_update': force, 'latest_build': latest, 'minimum_build': min, 'download_url': url, 'message_hi': 'नया ऐप लें', 'message_en': 'Get the new app'};

Future<(Services, FakeServer, FakeAppInfo)> svc(int? build, {bool loggedIn = true}) async {
  final kv = MemoryKV();
  final session = Session(kv);
  await session.load();
  if (loggedIn) await session.save('tok-a', labourUser, 'firm-a');
  final server = FakeServer();
  final api = ApiClient(baseUrl: 'https://lightvala.test/api/v1', session: session, client: server.client);
  final info = FakeAppInfo(build);
  final sv = Services(session: session, api: api, outbox: Outbox(MemoryOutboxStore(), await CryptoBox.open(kv), api),
      tracker: DutyTracker(api: api, source: FakeFixSource(), flushEvery: const Duration(hours: 1)), voice: FakeVoice(), appInfo: info);
  server.routes['GET /duty/state'] = (200, {'duty': {'status': 'OFF_DUTY'}});
  return (sv, server, info);
}

void main() {
  group('trusted links only', () {
    for (final ok in [play, 'https://lightvala.com/download/lightvala-74.apk', 'https://LIGHTVALA.com/app']) {
      test('accepts $ok', () => expect(isTrustedUpdateUrl(ok), isTrue));
    }
    for (final bad in ['', 'http://lightvala.com/a.apk', 'https://evil.example/a.apk', 'https://lightvala.com.evil.io/a', 'https://u:p@lightvala.com/a', 'https://lightvala.com:8443/a',
      'https://play.google.com/store/apps/details?id=com.other', 'https://play.google.com/store/search?q=x', 'javascript:alert(1)', 'intent://x#Intent;end', 'file:///sdcard/a.apk']) {
      test('rejects [$bad]', () => expect(isTrustedUpdateUrl(bad), isFalse));
    }
  });

  group('decision', () {
    test('below minimum + forced → must update', () => expect(UpdatePolicy.fromJson(pol()).mustUpdate(73), isTrue));
    test('equal to minimum → not forced, optional', () {
      final p = UpdatePolicy.fromJson(pol());
      expect(p.mustUpdate(74), isFalse);
      expect(p.updateAvailable(74), isTrue);
    });
    test('above latest → nothing', () { final p = UpdatePolicy.fromJson(pol()); expect(p.mustUpdate(80), isFalse); expect(p.updateAvailable(80), isFalse); });
    test('not forced → optional only', () => expect(UpdatePolicy.fromJson(pol(force: false)).mustUpdate(1), isFalse));
    test('disabled → nothing', () => expect(UpdatePolicy.fromJson(pol(enabled: false)).updateAvailable(1), isFalse));
    test('unknown build never blocks', () => expect(UpdatePolicy.fromJson(pol()).mustUpdate(null), isFalse));
    test('malicious link never blocks (nowhere safe to go)', () => expect(UpdatePolicy.fromJson(pol(url: 'https://evil.example/x.apk')).mustUpdate(1), isFalse));
    test('garbage JSON → no policy', () { expect(UpdatePolicy.fromJson('x').enabled, isFalse); expect(UpdatePolicy.fromJson({'enabled': 'yes', 'minimum_build': 'a'}).mustUpdate(1), isFalse); });
  });

  testWidgets('forced: old build sees a non-dismissible update screen, no business screen; link opens', (t) async {
    phoneSize(t);
    final (sv, server, info) = await svc(73);
    server.routes['GET /mobile/update-policy'] = (200, pol());
    await t.pumpWidget(LighthouseApp(services: sv));
    await settle(t);
    expect(server.calls.any((c) => c.url.path.endsWith('/mobile/update-policy') && c.url.queryParameters['build'] == '73'), isTrue);
    expect(find.byKey(const Key('updateRequired')), findsOneWidget);
    expect(find.byType(LabourHome), findsNothing);
    await t.binding.handlePopRoute(); // Android back button
    await settle(t);
    expect(find.byKey(const Key('updateRequired')), findsOneWidget, reason: 'back cannot leave the update screen');
    expect(find.byType(LabourHome), findsNothing);
    await t.tap(find.byKey(const Key('updateOpen')));
    await settle(t);
    expect(info.opened, [play]);
  });

  testWidgets('optional: banner with Later, app usable', (t) async {
    phoneSize(t);
    final (sv, server, _) = await svc(74);
    server.routes['GET /mobile/update-policy'] = (200, pol());
    await t.pumpWidget(LighthouseApp(services: sv));
    await settle(t);
    expect(find.byKey(const Key('updateRequired')), findsNothing);
    expect(find.byType(LabourHome), findsOneWidget);
    expect(find.byKey(const Key('updateBanner')), findsOneWidget);
    await t.tap(find.byKey(const Key('updateLater')));
    await settle(t);
    expect(find.byKey(const Key('updateBanner')), findsNothing);
  });

  for (final failure in ['offline', '503', '401', 'timeout']) {
    testWidgets('$failure during the check never locks the user out', (t) async {
      phoneSize(t);
      final (sv, server, _) = await svc(10);
      if (failure == 'offline' || failure == 'timeout') server.offline = true;
      if (failure == '503') server.routes['GET /mobile/update-policy'] = (503, {'code': 'upgrade_pending', 'message_hi': 'अपडेट', 'message_en': 'upgrade'});
      if (failure == '401') server.routes['GET /mobile/update-policy'] = (401, {'code': 'session_invalid', 'message_hi': 'लॉगिन', 'message_en': 'login'});
      await t.pumpWidget(LighthouseApp(services: sv));
      await settle(t);
      expect(find.byKey(const Key('updateRequired')), findsNothing);
      expect(find.byType(LabourHome), findsOneWidget, reason: 'failure of the policy call is never an update lock');
    });
  }

  testWidgets('login response gives the first decision; another firm/session does not inherit it', (t) async {
    phoneSize(t);
    final (sv, server, _) = await svc(73, loggedIn: false);
    server.routes['POST /auth/login'] = (200, {'token': 'tok-new', 'user': labourUser, 'mobile_update': pol()});
    server.offline = false;
    await t.pumpWidget(LighthouseApp(services: sv));
    await t.enterText(find.byKey(const Key('phone')), '9876543210');
    await t.enterText(find.byKey(const Key('pin')), '482913');
    await t.tap(find.byKey(const Key('loginBtn')));
    await settle(t);
    expect(find.byKey(const Key('updateRequired')), findsOneWidget, reason: 'policy from the login response, even if the check call fails');
    await t.tap(find.byKey(const Key('updateLogout')));
    await settle(t);
    expect(find.byType(LoginScreen), findsOneWidget);
    await sv.session.save('tok-other-firm', labourUser, 'firm-b');
    expect(sv.updates.policy.enabled, isFalse, reason: 'policy is bound to the session that received it');
  });

  testWidgets('resume re-checks; policy turned off by Admin releases the user', (t) async {
    phoneSize(t);
    final (sv, server, _) = await svc(73);
    server.routes['GET /mobile/update-policy'] = (200, pol());
    await t.pumpWidget(LighthouseApp(services: sv));
    await settle(t);
    expect(find.byKey(const Key('updateRequired')), findsOneWidget);
    server.routes['GET /mobile/update-policy'] = (200, pol(enabled: false));
    t.binding.handleAppLifecycleStateChanged(AppLifecycleState.paused);
    t.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await settle(t);
    expect(find.byKey(const Key('updateRequired')), findsNothing);
    expect(find.byType(LabourHome), findsOneWidget);
  });

  testWidgets('unknown installed build: no policy call, never blocked', (t) async {
    phoneSize(t);
    final (sv, server, _) = await svc(null);
    server.routes['GET /mobile/update-policy'] = (200, pol(min: 999999));
    await t.pumpWidget(LighthouseApp(services: sv));
    await settle(t);
    expect(server.paths.contains('GET /mobile/update-policy'), isFalse);
    expect(find.byType(LabourHome), findsOneWidget);
  });
}

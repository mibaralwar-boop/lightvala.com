import 'dart:convert';
import 'dart:async';

import 'package:flutter/material.dart';
import 'package:lighthouse/config.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:lighthouse/core/app_scope.dart';
import 'package:lighthouse/main.dart';
import 'package:lighthouse/screens/approvals_screen.dart';
import 'package:lighthouse/screens/driver_home.dart';
import 'package:lighthouse/screens/labour_home.dart';
import 'package:lighthouse/screens/login_screen.dart';
import 'package:lighthouse/widgets/common.dart';

import 'fakes.dart';

void main() {
  testWidgets('labour home shows exactly five large actions in Hindi', (t) async {
    phoneSize(t);
    final (sv, server, _, _) = await makeServices(user: labourUser);
    server.routes['GET /duty/state'] = (200, {'duty': {'status': 'OFF_DUTY'}});
    await t.pumpWidget(wrap(sv, const LabourHome()));
    await settle(t);
    expect(find.byType(BigAction), findsNWidgets(5));
    for (final label in ['ड्यूटी चालू करें', 'बोलो', 'मेरी हाज़िरी', 'मेरे पैसे / एडवांस', 'मेरा काम / फोटो']) {
      expect(find.text(label), findsOneWidget, reason: label);
    }
    expect(find.text('ड्यूटी बंद है — लोकेशन नहीं ली जा रही'), findsOneWidget);
  });

  testWidgets('On Duty: consent first, then start with consent version + fix, GPS tracking, one site question', (t) async {
    phoneSize(t);
    final (sv, server, src, voice) = await makeServices(user: labourUser);
    var on = false;
    server.routes['GET /duty/state'] = (_) => (200, {'duty': on ? {'status': 'ON_DUTY', 'id': 'd1'} : {'status': 'OFF_DUTY'}});
    server.routes['POST /duty/start'] = (_) { on = true; return (200, {'duty': {'id': 'd1', 'status': 'ON_DUTY'}, 'prefill': {'question_hi': 'क्या आप Royal Garden में हैं?', 'options': [{'event_site_id': 's1', 'venue_hi': 'Royal Garden', 'site_code': 'JOB-1'}]}}); };
    server.routes['POST /duty/confirm-site'] = (200, {'duty': {}});
    await t.pumpWidget(wrap(sv, LabourHome(fix: () async => {'lat': 27.55, 'lng': 76.63, 'accuracy_m': 9, 'is_mock': false})));
    await settle(t);
    await t.tap(find.byKey(const Key('actDuty')));
    await settle(t);
    expect(find.textContaining('ड्यूटी चालू रहने तक ही'), findsOneWidget, reason: 'disclosure shown before any GPS');
    expect(server.paths.contains('POST /duty/start'), isFalse);
    await t.tap(find.byKey(const Key('consentAgree')));
    await settle(t);
    final start = server.bodyOf('POST /duty/start');
    expect(start['consent'], 'gps-v1');
    expect(start['lat'], 27.55);
    expect(sv.tracker.active, isTrue);
    expect(find.text('क्या आप Royal Garden में हैं?'), findsOneWidget);
    expect(voice.said, contains('क्या आप Royal Garden में हैं?'));
    await t.tap(find.byKey(const Key('siteYes')));
    await settle(t);
    expect(server.bodyOf('POST /duty/confirm-site')['event_site_id'], 's1');
    expect(src.stopped, isFalse);
    unawaited(sv.tracker.stop(flush: false)); // end the periodic upload timer before the test ends
    await settle(t);
    await t.pump(const Duration(seconds: 30)); // let any request timeout timers expire
  });

  testWidgets('Off Duty stops GPS on the phone before telling the server', (t) async {
    phoneSize(t);
    final (sv, server, src, _) = await makeServices(user: labourUser);
    var on = true;
    var gpsStoppedWhenServerCalled = false;
    server.routes['GET /duty/state'] = (_) => (200, {'duty': on ? {'status': 'ON_DUTY', 'id': 'd1'} : {'status': 'OFF_DUTY'}});
    server.routes['POST /duty/stop'] = (_) { gpsStoppedWhenServerCalled = src.stopped; on = false; return (200, {'duty': {'status': 'OFF_DUTY'}, 'tracking': 'STOPPED'}); };
    await t.pumpWidget(wrap(sv, const LabourHome()));
    await settle(t);
    expect(sv.tracker.active, isTrue, reason: 'server says on duty → phone resumes tracking after restart');
    expect(find.text('ड्यूटी बंद करें'), findsOneWidget);
    await t.tap(find.byKey(const Key('actDuty')));
    await settle(t);
    expect(gpsStoppedWhenServerCalled, isTrue, reason: server.paths.join(' , '));
    expect(sv.tracker.active, isFalse);
    expect(find.text('ड्यूटी चालू करें'), findsOneWidget);
  });

  testWidgets('Off Duty while offline: GPS stops anyway and the stop is queued', (t) async {
    phoneSize(t);
    final (sv, server, src, _) = await makeServices(user: labourUser);
    server.routes['GET /duty/state'] = (200, {'duty': {'status': 'ON_DUTY', 'id': 'd1'}});
    await t.pumpWidget(wrap(sv, const LabourHome()));
    await settle(t);
    server.offline = true;
    await t.tap(find.byKey(const Key('actDuty')));
    await settle(t);
    expect(src.stopped, isTrue);
    expect(await sv.outbox.pendingCount(), 1);
    expect(find.byKey(const Key('pendingSync')), findsOneWidget);
  });

  testWidgets('new phone: login refused with Hindi "waiting for Admin" and no token saved', (t) async {
    phoneSize(t);
    final (sv, server, _, _) = await makeServices(token: null);
    server.routes['POST /auth/login'] = (403, {'code': 'device_change_pending', 'message_hi': 'नया फोन है।', 'message_en': 'New device', 'request_id': 'r1'});
    await t.pumpWidget(wrap(sv, const LoginScreen()));
    await t.enterText(find.byKey(const Key('phone')), '9876543210');
    await t.enterText(find.byKey(const Key('pin')), '482913');
    await t.tap(find.byKey(const Key('loginBtn')));
    await settle(t);
    expect((t.widget<Text>(find.byKey(const Key('loginMsg')))).data, startsWith('नया फोन है। एडमिन की मंज़ूरी के बाद ही लॉगिन होगा।'));
    expect((t.widget<Text>(find.byKey(const Key('loginMsg')))).data, contains('lightvala.com'), reason: 'v0.7.0: says where the Admin approves');
    expect(sv.session.token, isNull);
    final body = server.bodyOf('POST /auth/login');
    expect(body['client'], 'mobile');
    expect(body['install_id'], sv.session.installId);
    expect(body.containsKey('otp'), isFalse);
  });

  testWidgets('role router: three roles, driver template, forced PIN change', (t) async {
    phoneSize(t);
    Future<Widget> route(Map<String, dynamic> user) async {
      final (sv, server, _, _) = await makeServices(user: user);
      server.routes['GET /duty/state'] = (200, {'duty': {'status': 'OFF_DUTY'}});
      server.routes['GET /lookups'] = (200, {'vehicles': []});
      server.routes['GET /approvals'] = (200, {'groups': []});
      await t.pumpWidget(AppScope(services: sv, child: const MaterialApp(home: RoleRouter())));
      await settle(t);
      return t.widget(find.byWidgetPredicate((w) => w is LabourHome || w is DriverHome || w is ChangeSecretScreen || w.runtimeType.toString() == 'ManagerHome'));
    }
    expect(await route(labourUser), isA<LabourHome>());
    expect(await route({...labourUser, 'role': 'MANAGER', 'capabilities': ['driver', 'transport', 'pickup']}), isA<DriverHome>());
    expect((await route({...labourUser, 'role': 'MANAGER', 'capabilities': ['events.manage', 'work.verify']})).runtimeType.toString(), 'ManagerHome');
    expect(await route({...labourUser, 'must_change_secret': true}), isA<ChangeSecretScreen>());
  });

  testWidgets('grouped approval: one card, conflict shown, approving needs a counted quantity', (t) async {
    phoneSize(t);
    final (sv, server, _, _) = await makeServices(user: {...labourUser, 'role': 'MANAGER', 'capabilities': ['work.verify']});
    var decided = false;
    server.routes['GET /approvals'] = (_) => (200, {'groups': decided ? [] : [
          {'id': 'g1', 'version': 1, 'kind': 'WORK_PROGRESS', 'venue_hi': 'Royal Garden', 'item_hi': 'पार लाइट', 'report_count': 3, 'has_conflict': true,
           'quantity_distribution': [{'quantity': 20, 'reports': 2}, {'quantity': 18, 'reports': 1}], 'majority_suggestion': 20}
        ]});
    server.routes['POST /approvals/g1/decide'] = (_) { decided = true; return (200, {'status': 'MANAGER_REVIEWED'}); };
    await t.pumpWidget(wrap(sv, const Scaffold(body: ApprovalsScreen())));
    await settle(t);
    expect(find.byType(GroupCard), findsOneWidget);
    expect(find.byKey(const Key('conflictBox')), findsOneWidget);
    expect(find.textContaining('20 × 2, 18 × 1'), findsOneWidget);
    expect(find.textContaining('सुझाव है, सच नहीं'), findsOneWidget);
    await t.tap(find.text('मंज़ूर'));
    await settle(t);
    expect(find.text('गिनकर सही संख्या'), findsOneWidget);
    await t.enterText(find.byType(TextField), '19');
    await t.tap(find.text('सेव करें'));
    await settle(t);
    await settle(t);
    final b = server.bodyOf('POST /approvals/g1/decide');
    expect(b['quantity'], 19);
    expect(b['version'], 1);
    expect(find.byType(GroupCard), findsNothing, reason: 'card leaves the inbox after the decision');
  });

  testWidgets('voice: transcript becomes a suggestion; advance needs a spoken/tapped yes', (t) async {
    phoneSize(t);
    final (sv, server, _, voice) = await makeServices(user: labourUser);
    server.routes['GET /duty/state'] = (200, {'duty': {'status': 'OFF_DUTY'}});
    server.routes['POST /voice/reports'] = (200, {'speak_hi': '1000 रुपये एडवांस माँगें?', 'results': [{'report_id': 'r1', 'intent': 'ADVANCE_REQUEST', 'status': 'NEEDS_CONFIRMATION'}]});
    server.routes['POST /voice/confirm'] = (200, {'status': 'CONFIRMED', 'speak_hi': 'एडवांस का अनुरोध एडमिन को भेज दिया।'});
    voice.next = 'मुझे 1000 रुपये एडवांस चाहिए';
    await t.pumpWidget(wrap(sv, const LabourHome()));
    await settle(t);
    await t.tap(find.byKey(const Key('actVoice')));
    await settle(t);
    await t.tap(find.byKey(const Key('micBtn')));
    await settle(t);
    expect(server.bodyOf('POST /voice/reports')['transcript'], 'मुझे 1000 रुपये एडवांस चाहिए');
    expect(server.paths.contains('POST /voice/confirm'), isFalse, reason: 'nothing confirmed without the user');
    await t.tap(find.byKey(const Key('voiceYes')));
    await settle(t);
    expect(server.bodyOf('POST /voice/confirm'), {'report_id': 'r1', 'answer': 'yes'});
    expect(voice.said.last, 'एडवांस का अनुरोध एडमिन को भेज दिया।');
  });

  testWidgets('single platform login: no firm field, firm chosen only when the server asks, firm saved from the account', (t) async {
    phoneSize(t);
    final (sv, server, _, _) = await makeServices(token: null);
    expect(AppConfig.apiBase, 'https://lightvala.com/api/v1', reason: 'default build talks to the one production platform');
    var n = 0;
    server.routes['POST /auth/login'] = (req) {
      final b = jsonDecode(req.body) as Map<String, dynamic>;
      n++;
      if (!b.containsKey('firm')) {
        return (409, {'code': 'choose_firm', 'message_hi': 'चुनें', 'message_en': 'choose', 'firms': [
          {'slug': 'firm-a', 'name_hi': 'रोशनी लाइट हाउस', 'name_en': 'Roshni'}, {'slug': 'firm-b', 'name_hi': 'दीपक डेकोरेशन', 'name_en': 'Deepak'}]});
      }
      return (200, {'token': 'tok-b', 'user': {'id': 'u1', 'name': 'X', 'role': 'MANAGER', 'capabilities': <String>[], 'lang': 'hi', 'must_change_secret': false, 'firm': {'slug': b['firm'], 'name_hi': 'दीपक डेकोरेशन'}}});
    };
    await t.pumpWidget(wrap(sv, const LoginScreen()));
    expect(find.byKey(const Key('firm')), findsNothing, reason: 'no firm code field');
    await t.enterText(find.byKey(const Key('phone')), '9876543210');
    await t.enterText(find.byKey(const Key('pin')), 'SharedPass123');
    await t.tap(find.byKey(const Key('loginBtn')));
    await settle(t);
    expect(server.bodyOf('POST /auth/login').containsKey('firm'), isFalse);
    expect(find.byKey(const Key('chooseFirmMsg')), findsOneWidget);
    expect(find.text('रोशनी लाइट हाउस'), findsOneWidget);
    expect(sv.session.token, isNull, reason: 'no session before the firm is chosen');
    await t.tap(find.byKey(const Key('firm_firm-b')));
    await settle(t);
    expect(n, 2);
    expect(server.bodyOf('POST /auth/login')['firm'], 'firm-b');
    expect(sv.session.token, 'tok-b');
    expect(sv.session.firm, 'firm-b');
  });

  testWidgets('PIN can be shown to check what was typed', (t) async {
    phoneSize(t);
    final (sv, _, _, _) = await makeServices(token: null);
    await t.pumpWidget(wrap(sv, const LoginScreen()));
    TextField pin() => t.widget<TextField>(find.byKey(const Key('pin')));
    expect(pin().obscureText, isTrue);
    await t.tap(find.byKey(const Key('showPin')));
    await t.pump();
    expect(pin().obscureText, isFalse);
  });

  testWidgets('login shows a useful network error, never the offline outbox queued message', (t) async {
    phoneSize(t);
    final (sv, server, _, _) = await makeServices(token: null);
    server.offline = true;
    await t.pumpWidget(wrap(sv, const LoginScreen()));
    await t.enterText(find.byKey(const Key('phone')), '9876543210');
    await t.enterText(find.byKey(const Key('pin')), '482913');
    await t.tap(find.byKey(const Key('loginBtn')));
    await settle(t);
    expect((t.widget<Text>(find.byKey(const Key('loginMsg')))).data, contains('सर्वर से संपर्क नहीं हो पाया'));
    expect(find.textContaining('जाँचें'), findsWidgets);
    expect(sv.session.token, isNull);
  });

  testWidgets('server check uses unauthenticated health, and shows API host', (t) async {
    phoneSize(t);
    final (sv, server, _, _) = await makeServices(token: null);
    server.routes['GET /health'] = (200, {'status': 'healthy'});
    await t.pumpWidget(wrap(sv, const LoginScreen()));
    expect(find.text('सर्वर: lightvala.test'), findsOneWidget);
    await t.tap(find.byKey(const Key('serverCheckBtn')));
    await settle(t);
    expect(server.paths, contains('GET /health'));
    expect(find.textContaining('सर्वर से कनेक्शन सही है'), findsOneWidget);
    expect(server.paths.where((p) => p == 'POST /auth/login'), isEmpty);
  });

  testWidgets('login rejects missing credentials without server request', (t) async {
    phoneSize(t);
    final (sv, server, _, _) = await makeServices(token: null);
    await t.pumpWidget(wrap(sv, const LoginScreen()));
    await t.tap(find.byKey(const Key('loginBtn')));
    await t.pump();
    expect(find.textContaining('मोबाइल नंबर और PIN'), findsOneWidget);
    expect(server.paths, isEmpty);
  });

}

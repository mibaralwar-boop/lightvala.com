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
import 'package:lighthouse/core/session.dart';
import 'package:lighthouse/services/duty_tracker.dart';
import 'package:lighthouse/services/voice.dart';

/// Records every request; answers from a route table: 'METHOD /path' -> (status, json body) or a function.
class FakeServer {
  final calls = <http.Request>[];
  final routes = <String, Object>{};
  bool offline = false;
  late final client = MockClient((req) async {
    calls.add(req);
    if (offline) throw http.ClientException('offline');
    final key = '${req.method} ${req.url.path.replaceFirst('/api/v1', '')}';
    final r = routes[key];
    if (r == null) return http.Response(jsonEncode({'ok': false, 'error': {'code': 'no_route', 'message_hi': 'नहीं', 'message_en': 'no'}}), 404);
    final (int status, Object body) = r is Function ? (r as (int, Object) Function(http.Request))(req) : r as (int, Object);
    final wrapped = status < 400 ? {'ok': true, 'data': body} : {'ok': false, 'error': body};
    return http.Response.bytes(utf8.encode(jsonEncode(wrapped)), status, headers: {'content-type': 'application/json'});
  });
  List<String> get paths => calls.map((c) => '${c.method} ${c.url.path.replaceFirst('/api/v1', '')}').toList();
  Map<String, dynamic> bodyOf(String key) => jsonDecode(calls.lastWhere((c) => '${c.method} ${c.url.path.replaceFirst('/api/v1', '')}' == key).body) as Map<String, dynamic>;
}

class FakeVoice implements Voice {
  final said = <String>[];
  String? next;
  @override
  Future<bool> init() async => true;
  @override
  Future<String?> listen({Duration max = const Duration(seconds: 1)}) async => next;
  @override
  Future<void> say(String text) async => said.add(text);
  @override
  Future<void> stop() async {}
}

class FakeFixSource implements FixSource {
  StreamController<Fix>? ctrl;
  bool stopped = false;
  int? lastInterval;
  @override
  Stream<Fix> start(int intervalSec) { lastInterval = intervalSec; stopped = false; ctrl = StreamController<Fix>(); return ctrl!.stream; }
  @override
  Future<void> stop() async => stopped = true; // like cancelling the OS location stream
  void emit(double lat, double lng) { if (ctrl == null || ctrl!.isClosed) return; ctrl!.add(Fix(DateTime.utc(2026, 11, 10, 5), lat, lng, 10, false, 0)); }
}

Future<(Services, FakeServer, FakeFixSource, FakeVoice)> makeServices({Map<String, dynamic>? user, String? token = 'tok', String apiBase = 'https://lightvala.test/api/v1'}) async {
  final kv = MemoryKV();
  final session = Session(kv);
  await session.load();
  if (user != null && token != null) await session.save(token, user, 'lightvala');
  final server = FakeServer();
  final api = ApiClient(baseUrl: apiBase, session: session, client: server.client);
  final outbox = Outbox(MemoryOutboxStore(), await CryptoBox.open(kv), api);
  final src = FakeFixSource();
  final tracker = DutyTracker(api: api, source: src, flushEvery: const Duration(hours: 1));
  final voice = FakeVoice();
  return (Services(session: session, api: api, outbox: outbox, tracker: tracker, voice: voice, photoPicker: () async => null), server, src, voice);
}

Widget wrap(Services sv, Widget child) => AppScope(services: sv, child: MaterialApp(home: child));

/// Typical low-end Android phone: 1080×2400 px at 2.75 dpr (≈ 393×873 dp).
void phoneSize(WidgetTester t) {
  t.view.physicalSize = const Size(1080, 2400);
  t.view.devicePixelRatio = 2.75;
  addTearDown(t.view.reset);
}

const labourUser = {'id': 'u1', 'name': 'राम', 'role': 'LABOUR', 'capabilities': [], 'worker_id': 'w1', 'lang': 'hi', 'must_change_secret': false};

/// pumpAndSettle only waits for frames; also let pending async work (API calls, outbox, tracker) run to completion.
Future<void> settle(WidgetTester t) async {
  for (var i = 0; i < 6; i++) {
    await t.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 20)));
    await t.pumpAndSettle();
  }
}

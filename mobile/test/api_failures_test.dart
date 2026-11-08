import 'dart:async';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:lighthouse/core/api.dart';
import 'package:lighthouse/core/kv.dart';
import 'package:lighthouse/core/session.dart';

void main() {
  test('HTML 500 is actionable bad_response, not offline or successful login', () async {
    final api = ApiClient(baseUrl: 'https://test.invalid/api/v1', session: Session(MemoryKV()),
      client: MockClient((_) async => http.Response('<html>failure</html>', 500)));
    await expectLater(api.post('/auth/login', {}), throwsA(isA<ApiError>().having((e) => e.code, 'code', 'bad_response')));
  });
  test('a timeout has a distinct cause and never returns a session', () async {
    final api = ApiClient(baseUrl: 'https://test.invalid/api/v1', session: Session(MemoryKV()),
      timeout: const Duration(milliseconds: 1),
      client: MockClient((_) => Completer<http.Response>().future));
    await expectLater(api.post('/auth/login', {}), throwsA(isA<OfflineError>().having((e) => e.cause, 'cause', isA<TimeoutException>())));
  });
  test('late 401 for an old bearer cannot revoke a replacement session', () async {
    final session = Session(MemoryKV())..token = 'old-synthetic';
    final response = Completer<http.Response>();
    final api = ApiClient(baseUrl: 'https://test.invalid/api/v1', session: session,
      client: MockClient((_) => response.future));
    var revoked = false;
    api.onUnauthorized = (_) { revoked = true; };
    final request = api.get('/me');
    session.token = 'replacement-synthetic';
    response.complete(http.Response('{"ok":false,"error":{"code":"expired"}}', 401));
    await expectLater(request, throwsA(isA<ApiError>()));
    expect(revoked, isFalse);
  });
}

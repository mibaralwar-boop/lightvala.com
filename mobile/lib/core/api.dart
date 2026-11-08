import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:http/http.dart' as http;

import 'ids.dart';
import 'session.dart';

/// Server error with stable code and Hindi/English messages (see HttpError on the server).
class ApiError implements Exception {
  ApiError(this.status, this.code, this.messageHi, this.messageEn, [this.extra = const {}]);
  final int status;
  final String code;
  final String messageHi;
  final String messageEn;
  final Map<String, dynamic> extra;
  String message(String lang) => lang == 'hi' ? messageHi : messageEn;

  /// Errors after which a retry can never succeed (validation, permission): drop from the outbox instead of retrying.
  bool get permanent => status >= 400 && status < 500 && status != 401 && status != 408 && status != 429;
  @override
  String toString() => 'ApiError($status $code)';
}

/// No connection / timeout: the request may be queued in the outbox.
class OfflineError implements Exception {
  OfflineError(this.cause);
  final Object cause;
  @override
  String toString() => 'OfflineError($cause)';
}

/// HTTPS JSON client. Adds Bearer token, X-Device-Id (bound phone) and an Idempotency-Key on every POST,
/// so a retried request (flaky network, double tap) is replayed by the server, never applied twice.
class ApiClient {
  ApiClient({required this.baseUrl, required this.session, http.Client? client, this.timeout = const Duration(seconds: 20)}) : _c = client ?? http.Client();
  final String baseUrl;
  final Session session;
  final http.Client _c;
  final Duration timeout;

  /// Called when the server says the session or device binding is no longer valid.
  void Function(ApiError e)? onUnauthorized;

  Map<String, String> _headers({String? idem, bool json = true, bool authenticated = true}) => {
        'Accept': 'application/json',
        if (json) 'Content-Type': 'application/json',
        if (authenticated && session.token != null) 'Authorization': 'Bearer ${session.token}',
        if (session.installId != null) 'X-Device-Id': session.installId!,
        'Idempotency-Key': ?idem,
      };

  Uri _uri(String path, [Map<String, String>? q]) {
    if (!baseUrl.startsWith('https://') && !baseUrl.startsWith('http://127.0.0.1') && !baseUrl.startsWith('http://10.0.2.2')) {
      throw StateError('API base must be HTTPS');
    }
    return Uri.parse('$baseUrl$path').replace(queryParameters: q);
  }

  Future<Map<String, dynamic>> get(String path, {Map<String, String>? query}) => _send(() => _c.get(_uri(path, query), headers: _headers(authenticated: path != '/health')), authenticated: path != '/health');

  Future<Map<String, dynamic>> post(String path, Map<String, dynamic> body, {String? idempotencyKey}) {
    final key = idempotencyKey ?? 'm-${randomId(12)}';
    return _send(() => _c.post(_uri(path), headers: _headers(idem: key, authenticated: path != '/auth/login'), body: jsonEncode(body)), authenticated: path != '/auth/login');
  }

  /// Multipart photo upload (field "file"); idempotent through client_submission_id.
  Future<Map<String, dynamic>> uploadPhoto(String path, File file, Map<String, String> fields, {String? idempotencyKey}) {
    return _send(() async {
      final req = http.MultipartRequest('POST', _uri(path))
        ..headers.addAll(_headers(idem: idempotencyKey ?? 'm-${randomId(12)}', json: false))
        ..fields.addAll(fields)
        ..files.add(await http.MultipartFile.fromPath('file', file.path));
      return http.Response.fromStream(await _c.send(req));
    });
  }

  Future<Map<String, dynamic>> _send(Future<http.Response> Function() call, {bool authenticated = true}) async {
    final requestToken = authenticated ? session.token : null;
    http.Response r;
    try {
      r = await call().timeout(timeout);
    } on HandshakeException catch (e) {
      throw OfflineError(e);
    } on SocketException catch (e) {
      throw OfflineError(e);
    } on TimeoutException catch (e) {
      throw OfflineError(e);
    } on http.ClientException catch (e) {
      throw OfflineError(e);
    }
    Map<String, dynamic> body;
    try {
      body = jsonDecode(utf8.decode(r.bodyBytes)) as Map<String, dynamic>;
    } catch (_) {
      throw ApiError(r.statusCode, 'bad_response', 'सर्वर से गलत जवाब आया।', 'Unexpected server response');
    }
    if (r.statusCode >= 200 && r.statusCode < 300 && body['ok'] == true) return (body['data'] as Map?)?.cast<String, dynamic>() ?? <String, dynamic>{};
    final e = (body['error'] as Map?)?.cast<String, dynamic>() ?? {};
    final err = ApiError(r.statusCode, (e['code'] ?? 'error') as String, (e['message_hi'] ?? 'कुछ गड़बड़ हुई।') as String, (e['message_en'] ?? 'Error') as String,
        Map<String, dynamic>.from(e)..removeWhere((k, _) => k == 'code' || k == 'message_hi' || k == 'message_en'));
    if (r.statusCode == 401 && requestToken != null && session.token == requestToken) onUnauthorized?.call(err);
    throw err;
  }
}

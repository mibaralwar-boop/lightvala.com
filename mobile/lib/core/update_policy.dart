import 'dart:async';

import 'package:flutter/foundation.dart';

import 'api.dart';
import 'app_info.dart';
import 'session.dart';

/// Official production package on Google Play (must match MobileUpdates::PLAY_PACKAGE on the server).
const playPackage = 'com.lightvala.lighthouse';

/// Only https://lightvala.com/... or the official Play Store page of this app; no credentials, no custom port.
bool isTrustedUpdateUrl(String url) {
  final u = Uri.tryParse(url.trim());
  if (u == null || u.scheme != 'https' || u.userInfo.isNotEmpty || u.hasPort || u.fragment.isNotEmpty) return false;
  final host = u.host.toLowerCase();
  if (host == 'lightvala.com') return true;
  if (host == 'play.google.com') return u.path == '/store/apps/details' && u.queryParameters['id'] == playPackage;
  return false;
}

/// The firm's Android update policy as sent by the server (tolerant parsing: a bad value never blocks anyone).
class UpdatePolicy {
  const UpdatePolicy({this.enabled = false, this.forceUpdate = false, this.latestBuild = 1, this.minimumBuild = 1, this.downloadUrl = '', this.messageHi = '', this.messageEn = ''});
  final bool enabled;
  final bool forceUpdate;
  final int latestBuild;
  final int minimumBuild;
  final String downloadUrl;
  final String messageHi;
  final String messageEn;

  static const none = UpdatePolicy();

  factory UpdatePolicy.fromJson(Object? raw) {
    if (raw is! Map) return none;
    int n(Object? v) => v is int ? v : (v is num ? v.toInt() : 1);
    String s(Object? v) => v is String ? v : '';
    return UpdatePolicy(enabled: raw['enabled'] == true, forceUpdate: raw['force_update'] == true, latestBuild: n(raw['latest_build']), minimumBuild: n(raw['minimum_build']),
        downloadUrl: s(raw['download_url']), messageHi: s(raw['message_hi']), messageEn: s(raw['message_en']));
  }

  bool get hasTrustedLink => isTrustedUpdateUrl(downloadUrl);

  /// Blocking only when the server forces it, the installed build is known and below the minimum, AND there is a
  /// trusted place to get the new build. Unknown build or untrusted/missing link → never locked out.
  bool mustUpdate(int? build) => enabled && forceUpdate && build != null && build < minimumBuild && hasTrustedLink;

  /// Optional "new version" notice (with Later).
  bool updateAvailable(int? build) => enabled && build != null && build < latestBuild && hasTrustedLink && !mustUpdate(build);

  String message(String lang) => lang == 'hi' ? (messageHi.isNotEmpty ? messageHi : 'ऐप का नया संस्करण उपलब्ध है।') : (messageEn.isNotEmpty ? messageEn : 'A new version of the app is available.');
}

/// Holds the policy for the CURRENT session/firm only. Checks on login (from the login response), start, resume.
/// Any failure (offline, timeout, TLS, 5xx, malformed) keeps the last policy of this same session — or none.
class UpdateController extends ChangeNotifier {
  UpdateController({required this.api, required this.session, required this.appInfo});
  final ApiClient api;
  final Session session;
  final AppInfo appInfo;

  UpdatePolicy _policy = UpdatePolicy.none;
  String? _policyToken; // policy belongs to this login (firm); another login never inherits it
  int? build;
  bool laterPressed = false;
  bool _checking = false;
  DateTime? lastCheckedAt;

  UpdatePolicy get policy => session.token != null && session.token == _policyToken ? _policy : UpdatePolicy.none;
  bool get mustUpdate => policy.mustUpdate(build);
  bool get showOptional => !laterPressed && policy.updateAvailable(build);

  Future<int?> _build() async => build ??= await appInfo.buildNumber();

  /// First check right after a successful login (the server includes `mobile_update`).
  Future<void> applyLoginResponse(Object? mobileUpdate) async {
    await _build();
    _set(UpdatePolicy.fromJson(mobileUpdate));
  }

  /// Start-up / resume check. Never throws.
  Future<void> check() async {
    if (_checking || !session.loggedIn) return;
    _checking = true;
    final tokenAtStart = session.token;
    try {
      final b = await _build();
      if (b == null) return; // cannot compare versions → do not ask the server, do not block
      final d = await api.get('/mobile/update-policy', query: {'build': '$b'});
      if (session.token != tokenAtStart) return; // logged out / other firm meanwhile: discard
      _set(UpdatePolicy.fromJson(d));
      lastCheckedAt = DateTime.now();
    } catch (_) {
      // offline / timeout / 401 / 503 / bad JSON: keep what we had for this session; never lock out because of it
    } finally {
      _checking = false;
    }
  }

  void _set(UpdatePolicy p) {
    _policy = p;
    _policyToken = session.token;
    notifyListeners();
  }

  void later() {
    laterPressed = true;
    notifyListeners();
  }

  Future<bool> openUpdate() async => policy.hasTrustedLink && await appInfo.openTrustedUrl(policy.downloadUrl);
}

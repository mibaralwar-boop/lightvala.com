import 'package:flutter/services.dart';

/// Installed app build number + opening the official update link (native channel in MainActivity.kt).
abstract class AppInfo {
  /// versionCode of the installed APK, or null if it cannot be read (then nothing is ever blocked).
  Future<int?> buildNumber();
  /// Opens an already-validated trusted HTTPS link in the browser / Play Store. Returns false if it could not.
  Future<bool> openTrustedUrl(String url);
}

/// Used when no platform is available (tests, old embedders): unknown build → update checks never block.
class NoAppInfo implements AppInfo {
  const NoAppInfo();
  @override
  Future<int?> buildNumber() async => null;
  @override
  Future<bool> openTrustedUrl(String url) async => false;
}

class PlatformAppInfo implements AppInfo {
  const PlatformAppInfo();
  static const _ch = MethodChannel('lightvala/app_info');
  @override
  Future<int?> buildNumber() async {
    try {
      final v = await _ch.invokeMethod<Object>('buildNumber');
      return v is int ? v : (v is num ? v.toInt() : null);
    } catch (_) {
      return null;
    }
  }

  @override
  Future<bool> openTrustedUrl(String url) async {
    try {
      return await _ch.invokeMethod<bool>('openTrustedUrl', {'url': url}) ?? false;
    } catch (_) {
      return false;
    }
  }
}

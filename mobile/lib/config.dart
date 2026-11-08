/// Build-time configuration. Contains NO secrets: the APK only knows where the API is.
/// Single production platform: every release build talks to https://lightvala.com/api/v1 (one backend, one database).
/// A test build may point elsewhere ONLY via --dart-define=API_BASE=... (debug/staging testing, never shipped).
/// No firm code is configured: the server finds the firm from the mobile number + PIN/password.
class AppConfig {
  static const productionApi = 'https://lightvala.com/api/v1';
  static const apiBase = String.fromEnvironment('API_BASE', defaultValue: productionApi);

  /// Temporary compatibility with the previously deployed live rc2 API.
  /// Used only after a 422 missing_field: firm response from production.
  static const legacyLiveFirm = 'lightvala';

  /// Must match Duty::CONSENT_VERSION on the server.
  static const gpsConsentVersion = 'gps-v1';
}

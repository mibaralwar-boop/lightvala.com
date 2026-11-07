/// Build-time configuration. Contains NO secrets: the APK only knows where the API is.
/// Override at build time:  flutter build apk --dart-define=API_BASE=https://staging.lightvala.com/api/v1
class AppConfig {
  static const apiBase = String.fromEnvironment('API_BASE', defaultValue: 'https://lightvala.com/api/v1');
  static const defaultFirm = String.fromEnvironment('FIRM_CODE', defaultValue: 'lightvala');

  /// Must match Duty::CONSENT_VERSION on the server.
  static const gpsConsentVersion = 'gps-v1';
}

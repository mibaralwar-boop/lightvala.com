import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';

import 'config.dart';
import 'core/api.dart';
import 'core/app_info.dart';
import 'core/app_scope.dart';
import 'core/crypto_box.dart';
import 'core/kv.dart';
import 'core/outbox.dart';
import 'core/session.dart';
import 'screens/admin_home.dart';
import 'screens/driver_home.dart';
import 'screens/labour_home.dart';
import 'screens/login_screen.dart';
import 'screens/manager_home.dart';
import 'screens/update_gate.dart';
import 'services/duty_tracker.dart';
import 'services/voice.dart';
import 'widgets/common.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  // A shipped (release) app must talk to the single production platform; test servers are for debug builds only.
  if (kReleaseMode && AppConfig.apiBase != AppConfig.productionApi) throw StateError('Release builds must use ${AppConfig.productionApi}');
  final kv = DeviceSecureKV();
  final session = Session(kv);
  await session.load();
  final api = ApiClient(baseUrl: AppConfig.apiBase, session: session);
  final outbox = Outbox(await SqfliteOutboxStore.open(), await CryptoBox.open(kv), api);
  final tracker = DutyTracker(api: api, source: GeolocatorFixSource());
  final services = Services(session: session, api: api, outbox: outbox, tracker: tracker, voice: DeviceVoice(), appInfo: const PlatformAppInfo(), photoPicker: () async {
    final x = await ImagePicker().pickImage(source: ImageSource.camera, maxWidth: 1600, imageQuality: 80);
    return x?.path;
  });
  services.lang.value = (session.user?['lang'] as String?) ?? 'hi';
  api.onUnauthorized = (e) async {
    // revoked session or device no longer bound: stop GPS, forget the token, show login
    final revokedToken = session.token;
    await tracker.stop(flush: false);
    if (session.token != revokedToken) return;
    await session.clear();
    services.authChanged.changed();
  };
  runApp(LighthouseApp(services: services));
}

class LighthouseApp extends StatelessWidget {
  const LighthouseApp({super.key, required this.services});
  final Services services;
  @override
  Widget build(BuildContext context) => AppScope(
        services: services,
        child: ListenableBuilder(
          listenable: Listenable.merge([services.lang, services.authChanged]),
          builder: (c, _) => MaterialApp(title: 'Lighthouse', debugShowCheckedModeBanner: false, theme: lighthouseTheme(), home: const RoleRouter()),
        ),
      );
}

/// Exactly three firm roles. Driver = MANAGER with the driver template (not a fourth role).
class RoleRouter extends StatelessWidget {
  const RoleRouter({super.key});
  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    return ListenableBuilder(
      listenable: sv.authChanged,
      builder: (context, _) => _route(sv),
    );
  }

  Widget _route(Services sv) {
    final ss = sv.session;
    if (!ss.loggedIn) return const LoginScreen();
    if (ss.user?['must_change_secret'] == true) return const ChangeSecretScreen();
    // v0.7.3: every role home sits behind the firm's update policy (blocking only below the forced minimum build)
    if (ss.role == 'ADMIN') return const UpdateGate(child: AdminHome());
    if (ss.isLabour) return const UpdateGate(child: LabourHome());
    if (ss.isDriverOnly) return const UpdateGate(child: DriverHome());
    return const UpdateGate(child: ManagerHome());
  }
}

// keep the ApiError type referenced for consumers of this library
typedef LighthouseApiError = ApiError;

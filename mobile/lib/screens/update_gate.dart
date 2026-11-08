import 'package:flutter/material.dart';

import '../core/app_scope.dart';

/// Wraps every role home. Checks the firm's update policy on first show and whenever the app comes back to the
/// foreground. Below the forced minimum build → non-dismissible "Update required" screen (no business screens).
/// Below the latest build → optional banner with "Later". Offline / errors → the app works normally.
class UpdateGate extends StatefulWidget {
  const UpdateGate({super.key, required this.child});
  final Widget child;
  @override
  State<UpdateGate> createState() => _UpdateGateState();
}

class _UpdateGateState extends State<UpdateGate> with WidgetsBindingObserver {
  bool _started = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
  }

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (!_started) {
      _started = true;
      AppScope.of(context).updates.check();
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed && mounted) AppScope.of(context).updates.check();
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    return ListenableBuilder(
      listenable: sv.updates,
      builder: (context, _) {
        final u = sv.updates;
        if (u.mustUpdate) return const UpdateRequiredScreen();
        if (!u.showOptional) return widget.child;
        final hi = sv.lang.value == 'hi';
        return Column(children: [
          Material(
            color: const Color(0xFFFFF7E0),
            child: SafeArea(bottom: false, child: Padding(
              padding: const EdgeInsets.fromLTRB(12, 8, 8, 8),
              child: Row(children: [
                Expanded(child: Text(u.policy.message(sv.lang.value), key: const Key('updateBanner'), style: const TextStyle(fontSize: 15))),
                TextButton(key: const Key('updateNow'), onPressed: () => u.openUpdate(), child: Text(hi ? 'अपडेट' : 'Update')),
                TextButton(key: const Key('updateLater'), onPressed: u.later, child: Text(hi ? 'बाद में' : 'Later')),
              ]),
            )),
          ),
          Expanded(child: widget.child),
        ]);
      },
    );
  }
}

/// Non-dismissible: back button does nothing, no navigation to business screens. Logout stays possible.
class UpdateRequiredScreen extends StatefulWidget {
  const UpdateRequiredScreen({super.key});
  @override
  State<UpdateRequiredScreen> createState() => _UpdateRequiredScreenState();
}

class _UpdateRequiredScreenState extends State<UpdateRequiredScreen> {
  String? _note;

  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    final u = sv.updates;
    final hi = sv.lang.value == 'hi';
    return PopScope(
      canPop: false,
      child: Scaffold(
        key: const Key('updateRequired'),
        body: SafeArea(child: ListView(padding: const EdgeInsets.all(24), children: [
          const SizedBox(height: 24),
          const Icon(Icons.system_update, size: 64),
          const SizedBox(height: 16),
          Text(hi ? 'ऐप अपडेट ज़रूरी है' : 'Update required', textAlign: TextAlign.center, style: const TextStyle(fontSize: 26, fontWeight: FontWeight.w800)),
          const SizedBox(height: 12),
          Text(u.policy.message(sv.lang.value), textAlign: TextAlign.center, style: const TextStyle(fontSize: 18)),
          const SizedBox(height: 8),
          Text(hi ? 'आपका बिल्ड: ${u.build} · ज़रूरी: ${u.policy.minimumBuild}' : 'Your build: ${u.build} · required: ${u.policy.minimumBuild}',
              key: const Key('updateBuilds'), textAlign: TextAlign.center, style: const TextStyle(color: Colors.black54)),
          const SizedBox(height: 8),
          Text(hi ? 'आपका बिना भेजा डेटा फ़ोन में सुरक्षित रहता है; नया ऐप उसी फ़ोन पर ऊपर से इंस्टॉल करें (पुराना न हटाएँ)।'
                  : 'Unsent entries stay on this phone; install the new app over this one (do not uninstall).',
              textAlign: TextAlign.center),
          const SizedBox(height: 24),
          SizedBox(height: 56, child: FilledButton(key: const Key('updateOpen'), onPressed: () async {
            final ok = await u.openUpdate();
            if (!ok && mounted) setState(() => _note = hi ? 'लिंक नहीं खुला। Admin से नया ऐप लें।' : 'Could not open the link. Ask your Admin for the new app.');
          }, child: Text(hi ? 'नया ऐप डाउनलोड करें' : 'Get the new app', style: const TextStyle(fontSize: 18)))),
          const SizedBox(height: 12),
          OutlinedButton(key: const Key('updateRecheck'), onPressed: u.check, child: Text(hi ? 'फिर जाँचें' : 'Check again')),
          TextButton(key: const Key('updateLogout'), onPressed: () async {
            try { await sv.api.post('/auth/logout', {}); } catch (_) {}
            await sv.session.clear();
            sv.authChanged.changed();
          }, child: Text(sv.s.t('logout'))),
          if (_note != null) Padding(padding: const EdgeInsets.only(top: 12), child: Text(_note!, textAlign: TextAlign.center, style: const TextStyle(color: Color(0xFFB00020)))),
        ])),
      ),
    );
  }
}

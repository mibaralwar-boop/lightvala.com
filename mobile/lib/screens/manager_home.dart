import 'package:flutter/material.dart';

import '../core/app_scope.dart';
import '../widgets/common.dart';
import 'approvals_screen.dart';
import 'assisted_screen.dart';
import 'duty_flow.dart';
import 'notifications_screen.dart';
import 'settings_screen.dart';

/// Manager (and Admin on the phone): grouped approvals, no-phone attendance, own duty. Only actions allowed by the
/// server-side capabilities are offered; the server re-checks every call anyway.
class ManagerHome extends StatelessWidget {
  const ManagerHome({super.key});
  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    final s = sv.s;
    return Scaffold(
      appBar: AppBar(title: Text(s.t('approvals')), actions: [
        IconButton(icon: const Icon(Icons.how_to_reg), tooltip: s.t('assisted'), onPressed: sv.session.can('attendance.assist') ? () => Navigator.push(context, MaterialPageRoute(builder: (_) => const AssistedScreen())) : null),
        IconButton(icon: const Icon(Icons.notifications_outlined), onPressed: () => Navigator.push(context, MaterialPageRoute(builder: (_) => const NotificationsScreen()))),
        IconButton(icon: const Icon(Icons.settings_outlined), onPressed: () => Navigator.push(context, MaterialPageRoute(builder: (_) => const SettingsScreen()))),
      ]),
      body: const ApprovalsScreen(),
      floatingActionButton: FloatingActionButton.extended(
        backgroundColor: sv.tracker.active ? const Color(0xFFB4433A) : green,
        onPressed: () async => sv.tracker.active ? stopDutyFlow(context) : startDutyFlow(context, mode: sv.session.can('driver') ? 'DRIVER' : 'WORKER'),
        icon: const Icon(Icons.power_settings_new, color: Colors.white),
        label: Text(sv.tracker.active ? s.t('endDuty') : s.t('startDuty'), style: const TextStyle(color: Colors.white)),
      ),
    );
  }
}

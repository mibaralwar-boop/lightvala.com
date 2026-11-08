import 'package:flutter/material.dart';

import '../core/app_scope.dart';
import '../widgets/common.dart';
import 'duty_flow.dart';
import 'hajiri_screen.dart';
import 'kaam_screen.dart';
import 'notifications_screen.dart';
import 'paise_screen.dart';
import 'settings_screen.dart';
import 'voice_sheet.dart';

/// Labour home: exactly five large actions — ON/OFF DUTY, BOLO, मेरी हाज़िरी, मेरे पैसे/एडवांस, मेरा काम/फोटो.
/// Only the worker's OWN data is ever loaded here (/me/*).
class LabourHome extends StatefulWidget {
  const LabourHome({super.key, this.fix = deviceFix});
  final FixProvider fix;
  @override
  State<LabourHome> createState() => _LabourHomeState();
}

class _LabourHomeState extends State<LabourHome> {
  Map<String, dynamic>? _duty;
  int _pending = 0;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    _refresh();
  }

  Future<void> _refresh() async {
    final sv = AppScope.of(context);
    final token = sv.session.token;
    try {
      await sv.outbox.flush();
      if (!mounted || token != sv.session.token) return;
      final d = await sv.api.get('/duty/state');
      if (!mounted || token != sv.session.token) return;
      final duty = (d['duty'] as Map).cast<String, dynamic>();
      // the phone tracks only while the SERVER says this user is on duty (survives app restarts, obeys auto-off)
      if (duty['status'] == 'ON_DUTY' && duty['id'] != null) {
        if (!sv.tracker.active) await sv.tracker.start(duty['id'] as String);
      } else if (sv.tracker.active) {
        await sv.tracker.stop(flush: false);
      }
      final n = await sv.outbox.pendingCount();
      if (mounted) setState(() { _duty = duty; _pending = n; });
    } catch (_) {
      final n = await sv.outbox.pendingCount();
      if (mounted) setState(() => _pending = n);
    }
  }

  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    final s = sv.s;
    final on = _duty?['status'] == 'ON_DUTY';
    final name = (sv.session.user?['name'] as String?) ?? '';
    return Scaffold(
      appBar: AppBar(
        title: Text(name, style: const TextStyle(fontWeight: FontWeight.w800)),
        actions: [
          IconButton(icon: const Icon(Icons.notifications_outlined), tooltip: s.t('notifications'), onPressed: () => Navigator.push(context, MaterialPageRoute(builder: (_) => const NotificationsScreen()))),
          IconButton(icon: const Icon(Icons.settings_outlined), tooltip: s.t('settings'), onPressed: () => Navigator.push(context, MaterialPageRoute(builder: (_) => const SettingsScreen()))),
        ],
      ),
      body: RefreshIndicator(onRefresh: _refresh, child: ListView(padding: const EdgeInsets.all(16), children: [
        Container(
          key: const Key('dutyBanner'),
          padding: const EdgeInsets.all(12),
          decoration: BoxDecoration(color: on ? const Color(0xFFDFF6EE) : Colors.white, borderRadius: BorderRadius.circular(14)),
          child: Row(children: [
            Icon(on ? Icons.location_on : Icons.location_off, color: on ? greenDark : Colors.grey),
            const SizedBox(width: 8),
            Expanded(child: Text(on ? s.t('trackingOn') : s.t('trackingOff'), style: const TextStyle(fontSize: 16))),
          ]),
        ),
        if (_pending > 0) Padding(padding: const EdgeInsets.only(top: 8), child: Text('${s.t('pendingSync')}: $_pending', key: const Key('pendingSync'), style: const TextStyle(color: orange, fontWeight: FontWeight.w700))),
        const SizedBox(height: 14),
        BigAction(
          key: const Key('actDuty'),
          big: true,
          icon: on ? Icons.stop_circle_outlined : Icons.play_circle_outline,
          label: on ? s.t('endDuty') : s.t('startDuty'),
          color: on ? const Color(0xFFB4433A) : green,
          onTap: () async {
            if (on) { await stopDutyFlow(context); } else { await startDutyFlow(context, fix: widget.fix); }
            await _refresh();
          },
        ),
        const SizedBox(height: 12),
        BigAction(key: const Key('actVoice'), big: true, icon: Icons.mic, label: s.t('speak'), color: greenDark,
            onTap: () => showModalBottomSheet(context: context, isScrollControlled: true, builder: (_) => const VoiceSheet()).then((_) => _refresh())),
        const SizedBox(height: 12),
        BigAction(key: const Key('actHajiri'), icon: Icons.calendar_month, label: s.t('myAttendance'), color: purple,
            onTap: () => Navigator.push(context, MaterialPageRoute(builder: (_) => const HajiriScreen()))),
        const SizedBox(height: 12),
        BigAction(key: const Key('actPaise'), icon: Icons.currency_rupee, label: s.t('myMoney'), color: orange,
            onTap: () => Navigator.push(context, MaterialPageRoute(builder: (_) => const PaiseScreen()))),
        const SizedBox(height: 12),
        BigAction(key: const Key('actKaam'), icon: Icons.photo_camera, label: s.t('myWork'), color: ink,
            onTap: () => Navigator.push(context, MaterialPageRoute(builder: (_) => const KaamScreen()))),
      ])),
    );
  }
}

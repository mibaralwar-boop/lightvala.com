import 'package:flutter/material.dart';

import '../core/app_scope.dart';
import '../widgets/common.dart';
import 'corrections_screen.dart';
import 'duty_flow.dart';
import 'hajiri_screen.dart';
import 'kaam_screen.dart';
import 'notifications_screen.dart';
import 'paise_screen.dart';
import 'settings_screen.dart';
import 'sync_screen.dart';
import 'tiffin_card.dart';
import 'voice_sheet.dart';

/// Labour home: exactly five large actions — ON/OFF DUTY, BOLO, मेरी हाज़िरी, मेरे पैसे/एडवांस, मेरा काम/फोटो —
/// plus the one-tap tiffin card and a small "शिकायत / सुधार" link. Only the worker's OWN data is loaded (/me/*).
///
/// v0.7.5 duty-state rules (Labour 360 L03):
///  * Off Duty pressed on this phone = OFF on screen at once, even if the server has not heard yet.
///  * While that stop is unconfirmed, GPS is never restarted, whatever a stale server answer says.
///  * If the server cannot be reached, the screen says so instead of presenting old state as the truth.
class LabourHome extends StatefulWidget {
  const LabourHome({super.key, this.fix = deviceFix});
  final FixProvider fix;
  @override
  State<LabourHome> createState() => _LabourHomeState();
}

class _LabourHomeState extends State<LabourHome> {
  Map<String, dynamic>? _duty;
  int _pending = 0;
  bool _serverReachable = true;
  bool _stopPending = false;
  DateTime? _lastSync;
  bool _busy = false;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    _refresh();
  }

  Future<void> _refresh() async {
    final sv = AppScope.of(context);
    final token = sv.session.token;
    var stop = await sv.dutyStop.read();
    try {
      await sv.outbox.flush();
      if (!mounted || token != sv.session.token) return;
      final d = await sv.api.get('/duty/state');
      if (!mounted || token != sv.session.token) return;
      var duty = (d['duty'] as Map).cast<String, dynamic>();
      final serverOn = duty['status'] == 'ON_DUTY' && duty['id'] != null;
      if (serverOn && stop != null && stop.covers(duty['id'] as String?)) {
        // worker already pressed Off Duty here: keep GPS off and re-send the SAME idempotent stop
        if (sv.tracker.active) await sv.tracker.stop(flush: false);
        try {
          await sv.api.post('/duty/stop', {}, idempotencyKey: stop.idempotencyKey);
          await sv.dutyStop.clear();
          stop = null;
          duty = {'status': 'OFF_DUTY'};
        } catch (_) { /* still pending; shown as a banner */ }
      } else if (serverOn) {
        if (stop != null) { await sv.dutyStop.clear(); stop = null; } // a different, newer duty the worker started
        if (!sv.tracker.active) await sv.tracker.start(duty['id'] as String);
      } else {
        if (stop != null) { await sv.dutyStop.clear(); stop = null; } // server agrees: OFF
        if (sv.tracker.active) await sv.tracker.stop(flush: false);
      }
      final n = await sv.outbox.pendingCount();
      if (mounted) setState(() { _duty = duty; _pending = n; _serverReachable = true; _stopPending = stop != null; _lastSync = DateTime.now(); });
    } catch (_) {
      final n = await sv.outbox.pendingCount();
      if (stop != null && sv.tracker.active) await sv.tracker.stop(flush: false);
      if (mounted) setState(() { _pending = n; _serverReachable = false; _stopPending = stop != null; });
    }
  }

  String _time(String? sql) {
    if (sql == null || sql.length < 16) return '—';
    try {
      final t = DateTime.parse('${sql.replaceFirst(' ', 'T')}Z').toLocal();
      return '${t.hour.toString().padLeft(2, '0')}:${t.minute.toString().padLeft(2, '0')}';
    } catch (_) {
      return '—';
    }
  }

  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    final s = sv.s;
    // local Off Duty wins over any server state that has not caught up yet
    final on = !_stopPending && _duty?['status'] == 'ON_DUTY';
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
        if (!_serverReachable)
          _Banner(key: const Key('serverUnknown'), icon: Icons.cloud_off, color: const Color(0xFFFFF3E0), text: s.t('serverUnknown'), action: s.t('retry'), onAction: _refresh),
        if (_stopPending)
          _Banner(key: const Key('stopPending'), icon: Icons.location_disabled, color: const Color(0xFFFFF3E0), text: s.t('stopPendingServer'), action: s.t('sendAgain'), onAction: _refresh),
        Semantics(
          container: true,
          label: s.t('myDutyStatus'),
          child: Container(
            key: const Key('dutyBanner'),
            padding: const EdgeInsets.all(12),
            decoration: BoxDecoration(color: on ? const Color(0xFFDFF6EE) : Colors.white, borderRadius: BorderRadius.circular(14)),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Row(children: [
                Icon(on ? Icons.location_on : Icons.location_off, color: on ? greenDark : Colors.grey),
                const SizedBox(width: 8),
                Expanded(child: Text(on ? s.t('trackingOn') : s.t('trackingOff'), style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w700))),
              ]),
              if (on && _duty?['started_at'] != null) Padding(padding: const EdgeInsets.only(top: 4), child: Text('${s.t('startedAt')}: ${_time(_duty!['started_at'] as String?)}', key: const Key('dutyStarted'))),
              if (_lastSync != null) Text('${s.t('lastSync')}: ${_lastSync!.hour.toString().padLeft(2, '0')}:${_lastSync!.minute.toString().padLeft(2, '0')}', style: const TextStyle(color: Colors.black54)),
            ]),
          ),
        ),
        if (_pending > 0)
          Padding(padding: const EdgeInsets.only(top: 8), child: TextButton.icon(
            key: const Key('pendingSync'),
            style: TextButton.styleFrom(minimumSize: const Size(48, 48), alignment: Alignment.centerLeft),
            icon: const Icon(Icons.sync_problem, color: orange),
            label: Text('${s.t('pendingSync')}: $_pending', style: const TextStyle(color: orange, fontWeight: FontWeight.w700, fontSize: 16)),
            onPressed: () => Navigator.push(context, MaterialPageRoute(builder: (_) => const SyncScreen())).then((_) => _refresh()),
          )),
        const SizedBox(height: 14),
        BigAction(
          key: const Key('actDuty'),
          big: true,
          icon: on ? Icons.stop_circle_outlined : Icons.play_circle_outline,
          label: on ? s.t('endDuty') : s.t('startDuty'),
          color: on ? const Color(0xFFB4433A) : green,
          onTap: () async {
            if (_busy) return; // no double tap
            setState(() => _busy = true);
            try {
              if (on) {
                final confirmed = await stopDutyFlow(context, serverDutyId: _duty?['id'] as String?);
                if (mounted) setState(() { _stopPending = !confirmed; if (confirmed) _duty = {'status': 'OFF_DUTY'}; });
              } else {
                await startDutyFlow(context, fix: widget.fix);
              }
              await _refresh();
            } finally {
              if (mounted) setState(() => _busy = false);
            }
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
        const SizedBox(height: 16),
        const TiffinCard(key: Key('tiffinCard')),
        const SizedBox(height: 8),
        OutlinedButton.icon(
          key: const Key('actCorrections'),
          style: OutlinedButton.styleFrom(minimumSize: const Size(48, 52)),
          icon: const Icon(Icons.report_problem_outlined),
          label: Text(s.t('corrections'), style: const TextStyle(fontSize: 18)),
          onPressed: () => Navigator.push(context, MaterialPageRoute(builder: (_) => const CorrectionsScreen())),
        ),
      ])),
    );
  }
}

class _Banner extends StatelessWidget {
  const _Banner({super.key, required this.icon, required this.color, required this.text, required this.action, required this.onAction});
  final IconData icon;
  final Color color;
  final String text, action;
  final Future<void> Function() onAction;
  @override
  Widget build(BuildContext context) => Container(
        margin: const EdgeInsets.only(bottom: 10),
        padding: const EdgeInsets.all(12),
        decoration: BoxDecoration(color: color, borderRadius: BorderRadius.circular(12), border: Border.all(color: orange)),
        child: Row(children: [
          Icon(icon, color: orange),
          const SizedBox(width: 8),
          Expanded(child: Text(text, style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w700))),
          TextButton(onPressed: onAction, style: TextButton.styleFrom(minimumSize: const Size(48, 48)), child: Text(action)),
        ]),
      );
}

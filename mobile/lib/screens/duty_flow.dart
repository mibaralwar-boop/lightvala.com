import 'package:flutter/material.dart';
import 'package:geolocator/geolocator.dart';

import '../config.dart';
import '../core/app_scope.dart';
import '../core/ids.dart';
import '../core/outbox.dart';
import '../widgets/common.dart';

/// Pluggable for tests: request permission + one current fix. Returns null when denied/unavailable.
typedef FixProvider = Future<Map<String, dynamic>?> Function();

Future<Map<String, dynamic>?> deviceFix() async {
  var perm = await Geolocator.checkPermission();
  if (perm == LocationPermission.denied) perm = await Geolocator.requestPermission();
  if (perm == LocationPermission.denied || perm == LocationPermission.deniedForever) return null;
  if (!await Geolocator.isLocationServiceEnabled()) return null;
  try {
    final p = await Geolocator.getCurrentPosition(locationSettings: const LocationSettings(accuracy: LocationAccuracy.high, timeLimit: Duration(seconds: 15)));
    return {'lat': p.latitude, 'lng': p.longitude, 'accuracy_m': p.accuracy.round(), 'is_mock': p.isMocked};
  } catch (_) {
    return null;
  }
}

/// ON DUTY: disclosure → permission → start (server) → GPS foreground tracking → "क्या आप X में हैं?" (one question).
Future<void> startDutyFlow(BuildContext context, {String mode = 'WORKER', String? vehicleId, FixProvider fix = deviceFix}) async {
  final sv = AppScope.of(context);
  final s = sv.s;
  final ok = await showDialog<bool>(context: context, builder: (c) => AlertDialog(
        title: Text(s.t('consentTitle')),
        content: Text(s.t('consentText'), style: const TextStyle(fontSize: 17)),
        actions: [TextButton(onPressed: () => Navigator.pop(c, false), child: Text(s.t('cancel'))), FilledButton(key: const Key('consentAgree'), onPressed: () => Navigator.pop(c, true), child: Text(s.t('agree')))],
      ));
  if (ok != true || !context.mounted) return;
  // a queued Off Duty from earlier must reach the server BEFORE a new start (keeps server order = what the worker did)
  try { await sv.outbox.flush(); } catch (_) {}
  if (await sv.dutyStop.read() != null) {
    try {
      final p = (await sv.dutyStop.read())!;
      await sv.api.post('/duty/stop', {}, idempotencyKey: p.idempotencyKey);
      await sv.dutyStop.clear();
    } catch (e) {
      if (context.mounted) toast(context, sv.s.t('stopPendingServer'));
      return; // never start a new duty on top of an unconfirmed stop
    }
  }
  if (!context.mounted) return;
  final f = await fix();
  if (f == null && context.mounted) toast(context, s.t('gpsDenied'));
  try {
    final d = await sv.api.post('/duty/start', {'consent': AppConfig.gpsConsentVersion, 'mode': mode, 'vehicle_id': ?vehicleId, ...?f});
    final duty = (d['duty'] as Map).cast<String, dynamic>();
    if (f != null) await sv.tracker.start(duty['id'] as String);
    await sv.voice.say(s.t('onDuty'));
    final prefill = (d['prefill'] as Map?)?.cast<String, dynamic>();
    if (mode == 'WORKER' && prefill != null && context.mounted) await confirmSiteFlow(context, prefill);
  } catch (e) {
    if (context.mounted) toast(context, errText(context, e));
  }
}

/// One short question with large Yes/No; options list only when ambiguous. Never assumes a site from GPS alone.
Future<void> confirmSiteFlow(BuildContext context, Map<String, dynamic> prefill) async {
  final sv = AppScope.of(context);
  final s = sv.s;
  final options = ((prefill['options'] as List?) ?? const []).cast<Map>();
  final question = (prefill['question_hi'] as String?) ?? s.t('whereAreYou');
  await sv.voice.say(question);
  if (!context.mounted) return;
  final chosen = await showModalBottomSheet<String>(context: context, isScrollControlled: true, builder: (c) => SafeArea(child: Padding(
        padding: const EdgeInsets.all(20),
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Text(question, style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w800), key: const Key('siteQuestion')),
          const SizedBox(height: 16),
          if (options.length == 1) ...[
            FilledButton(key: const Key('siteYes'), onPressed: () => Navigator.pop(c, options.first['event_site_id'] as String), child: Text(s.t('yes'))),
            const SizedBox(height: 10),
            OutlinedButton(onPressed: () => Navigator.pop(c), child: Text(s.t('no'))),
          ] else
            for (final o in options.take(3)) Padding(padding: const EdgeInsets.only(bottom: 10), child: FilledButton(
                onPressed: () => Navigator.pop(c, o['event_site_id'] as String), child: Text('${o['venue_hi']} (${o['site_code']})'))),
        ]),
      )));
  if (chosen == null || !context.mounted) return;
  try {
    await sv.api.post('/duty/confirm-site', {'event_site_id': chosen});
    if (context.mounted) toast(context, s.t('sent'));
  } catch (e) {
    if (context.mounted) toast(context, errText(context, e));
  }
}

/// OFF DUTY: stop GPS on the phone FIRST (privacy), then tell the server (queued if offline, idempotent).
/// A stop marker survives app restarts so a stale "ON_DUTY" answer can never restart tracking (v0.7.5).
/// Returns true when the server confirmed, false when the stop is waiting to be sent.
Future<bool> stopDutyFlow(BuildContext context, {String? serverDutyId}) async {
  final sv = AppScope.of(context);
  final key = 'stop-${randomId(8)}';
  await sv.dutyStop.mark(sv.tracker.dutyId ?? serverDutyId, key);
  await sv.tracker.stop();
  Map<String, dynamic>? r;
  try {
    r = await sv.outbox.sendOrQueue(OutboxItem(id: null, kind: 'json', path: '/duty/stop', body: {}, idempotencyKey: key));
  } catch (_) {
    r = null; // server error: the marker + direct retry on the next refresh keep trying
  }
  if (r != null) await sv.dutyStop.clear();
  await sv.voice.say(sv.s.t('offDuty'));
  if (context.mounted) toast(context, r == null ? sv.s.t('stopPendingServer') : sv.s.t('trackingOff'));
  return r != null;
}

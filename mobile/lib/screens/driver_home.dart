import 'package:flutter/material.dart';

import '../core/app_scope.dart';
import '../core/ids.dart';
import '../widgets/common.dart';
import 'assisted_screen.dart';
import 'duty_flow.dart';
import 'settings_screen.dart';

/// Driver mode = MANAGER account with the driver template. Vehicle duty (GPS only On Duty), trip, pickup/drop manifest.
/// The manifest never contains wages or phone numbers (server-side guarantee, tested).
class DriverHome extends StatefulWidget {
  const DriverHome({super.key});
  @override
  State<DriverHome> createState() => _DriverHomeState();
}

class _DriverHomeState extends State<DriverHome> {
  String? _vehicle;
  Map<String, dynamic>? _trip;
  Map<String, dynamic>? _manifest;
  bool _tripStateAvailable = true;
  final _picked = <String>{};

  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    final s = sv.s;
    return Scaffold(
      appBar: AppBar(title: Text(s.t('driverDuty')), actions: [
        IconButton(icon: const Icon(Icons.how_to_reg), onPressed: sv.session.can('attendance.assist') ? () => Navigator.push(context, MaterialPageRoute(builder: (_) => const AssistedScreen())) : null),
        IconButton(icon: const Icon(Icons.settings_outlined), onPressed: () => Navigator.push(context, MaterialPageRoute(builder: (_) => const SettingsScreen()))),
      ]),
      body: Loader<Map<String, dynamic>>(
        load: _load,
        builder: (c, d, _) {
          final vehicles = ((d['vehicles'] as List?) ?? const []).cast<Map>();
          return ListView(padding: const EdgeInsets.all(14), children: [
            DropdownButtonFormField<String>(initialValue: _vehicle, decoration: InputDecoration(labelText: s.t('vehicle')),
                items: [for (final v in vehicles) DropdownMenuItem(value: v['id'] as String, child: Text('${v['reg_no']} ${v['label'] ?? ''}'))], onChanged: (v) => setState(() => _vehicle = v)),
            const SizedBox(height: 12),
            BigAction(icon: sv.tracker.active ? Icons.stop_circle_outlined : Icons.local_shipping, big: true, color: sv.tracker.active ? const Color(0xFFB4433A) : green,
                label: sv.tracker.active ? s.t('endDuty') : s.t('startDuty'),
                onTap: () async { sv.tracker.active ? await stopDutyFlow(c) : await startDutyFlow(c, mode: 'DRIVER', vehicleId: _vehicle); if (mounted) setState(() {}); }),
            const SizedBox(height: 12),
            if (!_tripStateAvailable) const Text('चल रही यात्रा की जानकारी उपलब्ध नहीं है। पहले से यात्रा चालू हो तो नई यात्रा न बनाएँ।'),
            if (_trip == null)
              FilledButton.icon(icon: const Icon(Icons.route), label: Text(s.t('startTrip')), onPressed: _vehicle == null ? null : () => _startTrip(c))
            else ...[
              Text('${s.t('trip')}: ${_trip!['id'].toString().substring(0, 8)}', style: const TextStyle(fontWeight: FontWeight.w700)),
              Text(s.t('pickupNotAttendance'), style: const TextStyle(color: orange)),
              for (final w in ((_manifest?['assigned_today'] as List?) ?? const []).cast<Map>())
                CheckboxListTile(value: _picked.contains(w['worker_id']), title: Text('${w['name_hi']} (${w['code']})'), subtitle: Text('${w['venue_hi']}'),
                    onChanged: (v) => setState(() => v == true ? _picked.add(w['worker_id'] as String) : _picked.remove(w['worker_id']))),
              FilledButton(onPressed: _picked.isEmpty ? null : () => _pickup(c), child: Text(s.t('pickup'))),
              const SizedBox(height: 8),
              OutlinedButton(onPressed: () => _endTrip(c), child: Text(s.t('endTrip'))),
            ],
          ]);
        },
      ),
    );
  }

  Future<Map<String, dynamic>> _load() async {
    final sv = AppScope.of(context);
    final token = sv.session.token;
    final lookups = await sv.api.get('/lookups');
    final state = await sv.api.get('/duty/state');
    if (!mounted || token != sv.session.token) return lookups;
    final duty = (state['duty'] as Map?) ?? {};
    if (duty['status'] == 'ON_DUTY' && duty['id'] is String) {
      _vehicle = duty['vehicle_id'] as String?;
      await sv.tracker.start(duty['id'] as String);
    } else if (sv.tracker.active) {
      await sv.tracker.stop(flush: false);
    }
    _tripStateAvailable = state.containsKey('trip');
    _trip = (state['trip'] as Map?)?.cast<String, dynamic>();
    if (_trip != null) {
      _vehicle = _trip!['vehicle_id'] as String?;
      if (sv.session.can('pickup')) _manifest = await sv.api.get('/trips/${_trip!['id']}/manifest');
    }
    return lookups;
  }

  Future<void> _startTrip(BuildContext c) async {
    final sv = AppScope.of(c);
    try {
      final t = await sv.api.post('/trips', {'vehicle_id': _vehicle, 'client_submission_id': 'trip-${randomId(8)}'});
      final trip = (t['trip'] as Map).cast<String, dynamic>();
      final m = await sv.api.get('/trips/${trip['id']}/manifest');
      if (!mounted) return;
      setState(() { _trip = trip; _manifest = m; });
    } catch (e) { if (c.mounted) toast(c, errText(c, e)); }
  }

  Future<void> _pickup(BuildContext c) async {
    final sv = AppScope.of(c);
    try { await sv.api.post('/trips/${_trip!['id']}/pickup', {'worker_ids': _picked.toList()}); if (c.mounted) toast(c, sv.s.t('sent')); }
    catch (e) { if (c.mounted) toast(c, errText(c, e)); }
  }

  Future<void> _endTrip(BuildContext c) async {
    final sv = AppScope.of(c);
    try { await sv.api.post('/trips/${_trip!['id']}/end', {}); if (!mounted) return; setState(() { _trip = null; _manifest = null; _picked.clear(); }); }
    catch (e) { if (c.mounted) toast(c, errText(c, e)); }
  }
}

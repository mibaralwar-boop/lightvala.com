import 'package:flutter/material.dart';

import '../core/app_scope.dart';
import '../core/ids.dart';
import '../core/outbox.dart';
import '../widgets/common.dart';

/// "सुबह टिफिन मिला? / शाम का टिफिन मिला?" — one tap each. One entry per worker + date + meal on the server; an offline
/// tap is queued with a fixed client id, so a retry can never count two meals. Never deducts wages (Admin policy).
class TiffinCard extends StatefulWidget {
  const TiffinCard({super.key});
  @override
  State<TiffinCard> createState() => _TiffinCardState();
}

class _TiffinCardState extends State<TiffinCard> {
  Map<String, Map<String, dynamic>> _today = {};
  final Map<String, bool> _local = {}; // tapped on this phone, not yet confirmed
  bool _enabled = true;
  bool _loaded = false;
  String? _busy;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (!_loaded) _load();
  }

  Future<void> _load() async {
    final sv = AppScope.of(context);
    try {
      final d = await sv.api.get('/me/meals');
      final list = ((d['today_meals'] as List?) ?? const []).cast<Map>();
      if (!mounted) return;
      setState(() {
        _today = {for (final m in list) m['meal'] as String: m.cast<String, dynamic>()};
        _enabled = d['self_report_enabled'] != false;
        _loaded = true;
      });
    } catch (_) {
      if (mounted) setState(() => _loaded = true);
    }
  }

  Future<void> _tap(String meal, bool got) async {
    if (_busy != null) return;
    final sv = AppScope.of(context);
    setState(() => _busy = meal);
    final id = 'meal-${randomId(10)}';
    try {
      final r = await sv.outbox.sendOrQueue(OutboxItem(id: null, kind: 'json', path: '/me/meals', body: {'meal': meal, 'received': got, 'client_submission_id': id}, idempotencyKey: id));
      if (!mounted) return;
      if (r == null) {
        setState(() => _local[meal] = got);
        toast(context, sv.s.t('queued'));
      } else {
        setState(() { _today[meal] = (r['meal'] as Map).cast<String, dynamic>(); _local.remove(meal); });
        toast(context, sv.s.t('sent'));
      }
    } catch (e) {
      if (mounted) toast(context, errText(context, e));
    } finally {
      if (mounted) setState(() => _busy = null);
    }
  }

  Widget _row(String meal, String question) {
    final s = AppScope.of(context).s;
    final m = _today[meal];
    final local = _local[meal];
    final got = local ?? (m == null ? null : m['received'] == true);
    final status = m?['status'] as String?;
    final locked = status == 'VERIFIED' || status == 'REJECTED';
    String? note;
    if (local != null) {
      note = s.t('pendingSync');
    } else if (status == 'VERIFIED') {
      note = s.t('tiffinVerified');
    } else if (status == 'CONFLICT') {
      note = s.t('tiffinConflict');
    }
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 6),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Text(question, style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w700)),
        const SizedBox(height: 6),
        Row(children: [
          Expanded(child: _choice(Key('meal-$meal-yes'), '✓ ${s.t('tiffinGot')}', got == true, locked || !_enabled || _busy != null, () => _tap(meal, true))),
          const SizedBox(width: 8),
          Expanded(child: _choice(Key('meal-$meal-no'), '✗ ${s.t('tiffinNotGot')}', got == false, locked || !_enabled || _busy != null, () => _tap(meal, false))),
        ]),
        if (note != null) Padding(padding: const EdgeInsets.only(top: 4), child: Text(note, style: const TextStyle(color: orange, fontWeight: FontWeight.w600))),
      ]),
    );
  }

  Widget _choice(Key key, String label, bool selected, bool disabled, VoidCallback onTap) => Semantics(
        selected: selected,
        button: true,
        child: selected
            ? FilledButton(key: key, onPressed: disabled ? null : onTap, style: FilledButton.styleFrom(minimumSize: const Size(48, 52)), child: Text(label))
            : OutlinedButton(key: key, onPressed: disabled ? null : onTap, style: OutlinedButton.styleFrom(minimumSize: const Size(48, 52)), child: Text(label, style: const TextStyle(fontSize: 17))),
      );

  @override
  Widget build(BuildContext context) {
    final s = AppScope.of(context).s;
    if (!_loaded) return const SizedBox(height: 4);
    if (!_enabled && _today.isEmpty) return const SizedBox.shrink();
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Row(children: [const Icon(Icons.lunch_dining, color: greenDark), const SizedBox(width: 8), Text(s.t('tiffinToday'), style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w800))]),
          _row('MORNING', s.t('tiffinMorningQ')),
          _row('EVENING', s.t('tiffinEveningQ')),
        ]),
      ),
    );
  }
}

import 'package:flutter/material.dart';

import '../core/app_scope.dart';
import '../core/money.dart';
import '../widgets/common.dart';

/// मेरी हाज़िरी: month calendar of the worker's OWN days. No-work days stay blank (server omits them).
class HajiriScreen extends StatefulWidget {
  const HajiriScreen({super.key});
  @override
  State<HajiriScreen> createState() => _HajiriScreenState();
}

const stateColors = {
  'PAID_FULL': Color(0xFF0F967D), 'PAID_PARTIAL': Color(0xFFE0B03A), 'UNPAID': Color(0xFFBB7526),
  'PENDING_VERIFICATION': Color(0xFF8AA0AE), 'SCHEDULED': Color(0xFF6657AD), 'SCHEDULED_PAST': Color(0xFFB9C3CA), 'REJECTED': Color(0xFFB4433A),
};

class _HajiriScreenState extends State<HajiriScreen> {
  DateTime _month = DateTime(DateTime.now().year, DateTime.now().month);

  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    final s = sv.s;
    final key = '${_month.year}-${_month.month.toString().padLeft(2, '0')}';
    return Scaffold(
      appBar: AppBar(title: Text(s.t('myAttendance'))),
      body: Loader<Map<String, dynamic>>(
        key: ValueKey(key),
        load: () => sv.api.get('/me/calendar', query: {'month': key}),
        builder: (c, d, _) {
          final days = (d['days'] is Map) ? (d['days'] as Map).cast<String, dynamic>() : <String, dynamic>{};
          final first = DateTime(_month.year, _month.month, 1);
          final daysIn = DateTime(_month.year, _month.month + 1, 0).day;
          final lead = first.weekday % 7;
          return ListView(padding: const EdgeInsets.all(12), children: [
            Row(mainAxisAlignment: MainAxisAlignment.spaceBetween, children: [
              IconButton(icon: const Icon(Icons.chevron_left, size: 36), onPressed: () => setState(() => _month = DateTime(_month.year, _month.month - 1))),
              Text(key, style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w800)),
              IconButton(icon: const Icon(Icons.chevron_right, size: 36), onPressed: () => setState(() => _month = DateTime(_month.year, _month.month + 1))),
            ]),
            GridView.count(crossAxisCount: 7, shrinkWrap: true, physics: const NeverScrollableScrollPhysics(), children: [
              for (var i = 0; i < lead; i++) const SizedBox(),
              for (var dd = 1; dd <= daysIn; dd++) _day(c, '$key-${dd.toString().padLeft(2, '0')}', dd, days),
            ]),
            const SizedBox(height: 12),
            Wrap(spacing: 10, runSpacing: 6, children: [
              for (final e in [('PAID_FULL', 'paidFull'), ('PAID_PARTIAL', 'paidPartial'), ('UNPAID', 'unpaid'), ('PENDING_VERIFICATION', 'pendingVerification'), ('SCHEDULED', 'scheduled')])
                Row(mainAxisSize: MainAxisSize.min, children: [Container(width: 14, height: 14, color: stateColors[e.$1]), const SizedBox(width: 4), Text(s.t(e.$2))]),
            ]),
          ]);
        },
      ),
    );
  }

  Widget _day(BuildContext c, String date, int n, Map<String, dynamic> days) {
    final info = (days[date] as Map?)?.cast<String, dynamic>();
    final st = info?['state'] as String?;
    final color = st == null ? null : stateColors[st];
    return GestureDetector(
      onTap: info == null ? null : () => showModalBottomSheet(context: c, builder: (_) => Padding(padding: const EdgeInsets.all(20), child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(date, style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w800)),
            for (final a in ((info['scheduled'] as List?) ?? const [])) Text('${a['shift']} · ${a['venue_hi']}'),
            for (final a in ((info['attendance'] as List?) ?? const [])) Text('${a['shift']} · ${a['status']}'),
            if (info['amount_paise'] != null) Text('${inr(info['amount_paise'] as int)} · ${AppScope.of(c).s.t('wagesPending')}: ${inr((info['outstanding_paise'] ?? 0) as int)}'),
          ]))),
      child: Container(
        margin: const EdgeInsets.all(3),
        decoration: BoxDecoration(color: color?.withValues(alpha: st == 'PENDING_VERIFICATION' ? 0.0 : 0.9), border: Border.all(color: color ?? const Color(0xFFE3EBEF), width: st == 'PENDING_VERIFICATION' ? 2 : 1), borderRadius: BorderRadius.circular(10)),
        alignment: Alignment.center,
        child: Text('$n', style: TextStyle(fontSize: 17, fontWeight: FontWeight.w700, color: color != null && st != 'PENDING_VERIFICATION' ? Colors.white : ink)),
      ),
    );
  }
}

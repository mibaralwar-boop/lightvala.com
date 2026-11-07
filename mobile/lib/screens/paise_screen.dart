import 'package:flutter/material.dart';

import '../core/app_scope.dart';
import '../core/ids.dart';
import '../core/money.dart';
import '../core/outbox.dart';
import '../widgets/common.dart';

/// मेरे पैसे: own balance (derived on the server from the journal) + own transactions + advance request.
class PaiseScreen extends StatelessWidget {
  const PaiseScreen({super.key});
  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    final s = sv.s;
    return Scaffold(
      appBar: AppBar(title: Text(s.t('myMoney'))),
      body: Loader<Map<String, dynamic>>(
        load: () => sv.api.get('/me/ledger'),
        builder: (c, d, reload) {
          final b = (d['balance'] as Map).cast<String, dynamic>();
          final tx = ((d['transactions'] as List?) ?? const []).cast<Map>();
          Widget card(String k, int v, Color col) => Expanded(child: Card(child: Padding(padding: const EdgeInsets.all(14), child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text(inr(v), style: TextStyle(fontSize: 24, fontWeight: FontWeight.w900, color: col)), Text(s.t(k)),
              ]))));
          return ListView(padding: const EdgeInsets.all(12), children: [
            Row(children: [card('wagesPending', b['pending_wages_paise'] as int, greenDark), card('advanceOutstanding', b['advance_outstanding_paise'] as int, orange)]),
            Row(children: [card('netDue', b['net_due_after_advance_paise'] as int, ink), card('grossEarnings', b['gross_earned_paise'] as int, purple)]),
            const SizedBox(height: 10),
            FilledButton.icon(key: const Key('askAdvance'), icon: const Icon(Icons.request_quote), label: Text(s.t('requestAdvance')), onPressed: () => _ask(c, reload)),
            Padding(padding: const EdgeInsets.all(8), child: Text(s.t('advanceNote'), style: const TextStyle(color: orange))),
            for (final t in tx.reversed)
              ListTile(dense: true, title: Text('${t['date']} · ${t['kind']}'), trailing: Text(inr(((t['effect_on_pending_wages_paise'] as int) != 0 ? t['effect_on_pending_wages_paise'] : t['effect_on_advance_paise']) as int))),
          ]);
        },
      ),
    );
  }

  Future<void> _ask(BuildContext context, VoidCallback reload) async {
    final sv = AppScope.of(context);
    final s = sv.s;
    final ctrl = TextEditingController();
    final amount = await showDialog<int>(context: context, builder: (c) => AlertDialog(
          title: Text(s.t('requestAdvance')),
          content: Column(mainAxisSize: MainAxisSize.min, children: [
            Wrap(spacing: 8, children: [for (final r in [500, 1000, 2000]) ActionChip(label: Text(inr(r * 100), style: const TextStyle(fontSize: 18)), onPressed: () => Navigator.pop(c, r * 100))]),
            TextField(controller: ctrl, keyboardType: TextInputType.number, decoration: const InputDecoration(prefixText: '₹ ')),
          ]),
          actions: [FilledButton(onPressed: () => Navigator.pop(c, rupeesToPaise(ctrl.text)), child: Text(s.t('save')))],
        ));
    if (amount == null || !context.mounted) return;
    final sub = 'adv-${randomId(10)}';
    try {
      final r = await sv.outbox.sendOrQueue(OutboxItem(id: null, kind: 'json', path: '/me/advances', body: {'amount_paise': amount, 'client_submission_id': sub}, idempotencyKey: sub));
      if (context.mounted) toast(context, r == null ? s.t('queued') : s.t('sent'));
      reload();
    } catch (e) {
      if (context.mounted) toast(context, errText(context, e));
    }
  }
}

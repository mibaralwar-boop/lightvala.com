import 'package:flutter/material.dart';

import '../core/app_scope.dart';
import '../core/ids.dart';
import '../widgets/common.dart';

/// One card per group of matching reports (not one per report). Conflicts show the distribution; approving a
/// conflict needs a counted quantity. The majority is labelled as a suggestion, never as truth.
class ApprovalsScreen extends StatelessWidget {
  const ApprovalsScreen({super.key});
  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    return Loader<Map<String, dynamic>>(
      load: () => sv.api.get('/approvals'),
      builder: (c, d, reload) {
        final groups = ((d['groups'] as List?) ?? const []).cast<Map>().map((g) => g.cast<String, dynamic>()).toList();
        if (groups.isEmpty) return Center(child: Text('✓', style: Theme.of(c).textTheme.displaySmall));
        return ListView(padding: const EdgeInsets.all(12), children: [for (final g in groups) GroupCard(group: g, onDone: reload)]);
      },
    );
  }
}

class GroupCard extends StatelessWidget {
  const GroupCard({super.key, required this.group, required this.onDone});
  final Map<String, dynamic> group;
  final VoidCallback onDone;
  @override
  Widget build(BuildContext context) {
    final s = AppScope.of(context).s;
    final g = group;
    final dist = ((g['quantity_distribution'] as List?) ?? const []).cast<Map>();
    final conflict = g['has_conflict'] == true;
    return Card(child: Padding(padding: const EdgeInsets.all(14), child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      Text('${g['venue_hi'] ?? ''} · ${g['item_hi'] ?? g['task_title'] ?? g['kind']}', style: const TextStyle(fontSize: 19, fontWeight: FontWeight.w800)),
      Text('${s.t('oneCard')}: ${g['report_count']}'),
      if (conflict) Container(
        key: const Key('conflictBox'),
        margin: const EdgeInsets.only(top: 8), padding: const EdgeInsets.all(8),
        decoration: BoxDecoration(color: const Color(0xFFFFF2DF), borderRadius: BorderRadius.circular(10)),
        child: Text('${s.t('conflict')}: ${dist.map((x) => '${x['quantity']} × ${x['reports']}').join(', ')}', style: const TextStyle(color: orange, fontWeight: FontWeight.w700)),
      ),
      if (g['majority_suggestion'] != null) Text('${g['majority_suggestion']} — ${s.t('majorityNote')}', style: const TextStyle(fontSize: 14)),
      const SizedBox(height: 8),
      Row(children: [
        Expanded(child: FilledButton(onPressed: () => _decide(context, 'approve', conflict), child: Text(s.t('approve')))),
        const SizedBox(width: 8),
        Expanded(child: OutlinedButton(onPressed: () => _decide(context, 'reject', false), child: Text(s.t('reject')))),
      ]),
    ])));
  }

  Future<void> _decide(BuildContext context, String decision, bool needQty) async {
    final sv = AppScope.of(context);
    int? qty;
    if (needQty) {
      final ctrl = TextEditingController();
      qty = await showDialog<int>(context: context, builder: (c) => AlertDialog(
            title: Text(sv.s.t('countedQty')),
            content: TextField(controller: ctrl, keyboardType: TextInputType.number, autofocus: true),
            actions: [FilledButton(onPressed: () => Navigator.pop(c, int.tryParse(ctrl.text)), child: Text(sv.s.t('save')))],
          ));
      if (qty == null) return;
    }
    try {
      await sv.api.post('/approvals/${group['id']}/decide', {'decision': decision, 'version': group['version'], 'quantity': ?qty}, idempotencyKey: 'dec-${randomId(8)}');
      onDone();
    } catch (e) {
      if (context.mounted) toast(context, errText(context, e));
    }
  }
}

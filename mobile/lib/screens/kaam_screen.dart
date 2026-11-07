import 'package:flutter/material.dart';

import '../core/app_scope.dart';
import '../core/ids.dart';
import '../core/outbox.dart';
import '../widgets/common.dart';

/// मेरा काम: own jobs (today + upcoming) and work photos. A completion photo is required to verify work; video optional.
class KaamScreen extends StatelessWidget {
  const KaamScreen({super.key});
  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    final s = sv.s;
    return Scaffold(
      appBar: AppBar(title: Text(s.t('myWork'))),
      body: Loader<Map<String, dynamic>>(
        load: () => sv.api.get('/me/jobs'),
        builder: (c, d, _) {
          final jobs = ((d['jobs'] as List?) ?? const []).cast<Map>();
          if (jobs.isEmpty) return Center(child: Text(s.t('noWork'), style: const TextStyle(fontSize: 20)));
          return ListView(padding: const EdgeInsets.all(12), children: [
            for (final j in jobs)
              Card(child: Padding(padding: const EdgeInsets.all(12), child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                Text('${j['name_hi']}', style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w800)),
                Text('${j['business_date']} · ${j['kind']} · ${j['code']}'),
                const SizedBox(height: 8),
                Row(children: [
                  Expanded(child: OutlinedButton.icon(icon: const Icon(Icons.photo_camera), label: Text(s.t('takePhoto')), onPressed: () => _photo(c, j['event_site_id'] as String, 'PROGRESS'))),
                  const SizedBox(width: 8),
                  Expanded(child: FilledButton.icon(icon: const Icon(Icons.task_alt), label: Text(s.t('completionPhoto')), onPressed: () => _photo(c, j['event_site_id'] as String, 'COMPLETION'))),
                ]),
              ]))),
          ]);
        },
      ),
    );
  }

  Future<void> _photo(BuildContext context, String siteId, String purpose) async {
    final sv = AppScope.of(context);
    final path = await (sv.photoPicker ?? () async => null)();
    if (path == null || !context.mounted) return;
    final sub = 'ph-${randomId(10)}';
    final r = await sv.outbox.sendOrQueue(OutboxItem(id: null, kind: 'photo', path: '/media/photos', body: {'client_submission_id': sub, 'purpose': purpose, 'event_site_id': siteId}, idempotencyKey: sub, filePath: path));
    if (context.mounted) toast(context, r == null ? sv.s.t('queued') : sv.s.t('sent'));
  }
}

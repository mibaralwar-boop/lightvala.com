import 'package:flutter/material.dart';

import '../core/app_scope.dart';
import '../widgets/common.dart';

/// In-app notifications (push via FCM is not configured; nothing is lost — the app polls this list).
class NotificationsScreen extends StatelessWidget {
  const NotificationsScreen({super.key});
  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    return Scaffold(
      appBar: AppBar(title: Text(sv.s.t('notifications'))),
      body: Loader<Map<String, dynamic>>(
        load: () => sv.api.get('/me/notifications'),
        builder: (c, d, _) {
          final list = ((d['notifications'] as List?) ?? const []).cast<Map>();
          return ListView(children: [for (final n in list) ListTile(leading: const Icon(Icons.notifications), title: Text('${n['kind']}'), subtitle: Text('${n['created_at']}'))]);
        },
      ),
    );
  }
}

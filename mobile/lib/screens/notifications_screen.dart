import 'package:flutter/material.dart';

import '../core/app_scope.dart';
import '../core/strings.dart';
import '../widgets/common.dart';

/// In-app notifications (push via FCM is not configured; nothing is lost — the app polls this list).
/// v0.7.5: Hindi text per kind (no raw codes), unread marked, and opening the list marks them read.
class NotificationsScreen extends StatefulWidget {
  const NotificationsScreen({super.key});
  @override
  State<NotificationsScreen> createState() => _NotificationsScreenState();
}

class _NotificationsScreenState extends State<NotificationsScreen> {
  bool _marked = false;
  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    final s = sv.s;
    return Scaffold(
      appBar: AppBar(title: Text(s.t('notifications'))),
      body: Loader<Map<String, dynamic>>(
        load: () => sv.api.get('/me/notifications'),
        builder: (c, d, _) {
          final list = ((d['notifications'] as List?) ?? const []).cast<Map>();
          if (!_marked && (d['unread'] ?? 0) is int && (d['unread'] ?? 0) > 0) {
            _marked = true;
            sv.api.post('/me/notifications/read-all', {}).catchError((_) => <String, dynamic>{});
          }
          if (list.isEmpty) return Center(child: Text(s.t('nothingQueued'), style: const TextStyle(fontSize: 18)));
          return ListView(children: [
            for (final n in list)
              ListTile(
                leading: Icon(n['read_at'] == null ? Icons.notifications_active : Icons.notifications_none, color: n['read_at'] == null ? orange : null),
                title: Text(S.raw('notif${n['kind']}') != null ? s.t('notif${n['kind']}') : s.t('notifGeneric'), style: TextStyle(fontWeight: n['read_at'] == null ? FontWeight.w800 : FontWeight.w500)),
                subtitle: Text('${n['created_at']}'),
              ),
          ]);
        },
      ),
    );
  }
}

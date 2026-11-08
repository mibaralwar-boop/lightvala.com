import 'package:flutter/material.dart';

import '../core/app_scope.dart';
import 'login_screen.dart';

/// Language (Hindi default / English), change PIN, logout (server-side session revoke; GPS stopped first).
class SettingsScreen extends StatelessWidget {
  const SettingsScreen({super.key});
  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    final s = sv.s;
    return Scaffold(
      appBar: AppBar(title: Text(s.t('settings'))),
      body: ListView(children: [
        ListTile(title: Text(s.t('language'))),
        SegmentedButton<String>(
          segments: const [ButtonSegment(value: 'hi', label: Text('हिंदी')), ButtonSegment(value: 'en', label: Text('English'))],
          selected: {sv.lang.value},
          onSelectionChanged: (v) async { sv.lang.value = v.first; try { await sv.api.post('/me/lang', {'lang': v.first}); } catch (_) {} },
        ),
        FutureBuilder<int>(future: sv.outbox.unownedCount(), builder: (c, snapshot) => (snapshot.data ?? 0) == 0
            ? const SizedBox.shrink()
            : const ListTile(leading: Icon(Icons.warning_amber), title: Text('पुराने ऑफ़लाइन रिकॉर्ड सुरक्षित रखे हैं।'), subtitle: Text('खाता पहचान उपलब्ध नहीं होने से अपने आप नहीं भेजेंगे। सुरक्षित पुनर्प्राप्ति के लिए सहायता लें।'))),
        ListTile(leading: const Icon(Icons.password), title: Text(s.t('changePin')), onTap: () => Navigator.push(context, MaterialPageRoute(builder: (_) => const ChangeSecretScreen()))),
        ListTile(leading: const Icon(Icons.logout), title: Text(s.t('logout')), onTap: () async {
          await sv.tracker.stop();
          try { await sv.api.post('/auth/logout', {}); } catch (_) {}
          await sv.session.clear();
          sv.authChanged.changed();
          if (context.mounted) Navigator.of(context).popUntil((r) => r.isFirst);
        }),
      ]),
    );
  }
}

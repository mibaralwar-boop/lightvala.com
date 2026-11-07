import 'package:flutter/material.dart';

import '../core/app_scope.dart';
import '../widgets/common.dart';

/// बिना फोन हाज़िरी: Manager/driver marks a worker without a phone. Evidence is the ASSISTANT's phone, never the
/// worker's GPS; the entry stays "pending check" until a second person approves.
class AssistedScreen extends StatefulWidget {
  const AssistedScreen({super.key});
  @override
  State<AssistedScreen> createState() => _AssistedScreenState();
}

class _AssistedScreenState extends State<AssistedScreen> {
  String? _site;
  String _by = 'PHOTO_MATCH';
  final _q = TextEditingController();
  List<Map> _matches = [];

  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    final s = sv.s;
    return Scaffold(
      appBar: AppBar(title: Text(s.t('assisted'))),
      body: Loader<Map<String, dynamic>>(
        load: () => sv.api.get('/calendar', query: {'from': _today(), 'to': _today()}),
        builder: (c, d, _) {
          final sites = ((d['sites'] as List?) ?? const []).cast<Map>();
          return ListView(padding: const EdgeInsets.all(14), children: [
            DropdownButtonFormField<String>(
              initialValue: _site, decoration: InputDecoration(labelText: s.t('site')),
              items: [for (final x in sites) DropdownMenuItem(value: x['event_site_id'] as String? ?? x['id'] as String?, child: Text('${x['venue_hi'] ?? x['name_hi'] ?? ''} ${x['code'] ?? ''}'))],
              onChanged: (v) => setState(() => _site = v),
            ),
            TextField(controller: _q, decoration: InputDecoration(labelText: s.t('labour'), suffixIcon: IconButton(icon: const Icon(Icons.search), onPressed: _search))),
            Wrap(spacing: 8, children: [
              for (final e in [('PHOTO_MATCH', 'photoMatch'), ('ID_CARD', 'idCard'), ('KNOWN_PERSONALLY', 'known')])
                ChoiceChip(label: Text(s.t(e.$2)), selected: _by == e.$1, onSelected: (_) => setState(() => _by = e.$1)),
            ]),
            Padding(padding: const EdgeInsets.symmetric(vertical: 8), child: Text(s.t('assistedNote'), style: const TextStyle(color: orange))),
            for (final m in _matches)
              ListTile(title: Text('${m['name_hi']} (${m['code']})'), trailing: FilledButton(onPressed: _site == null ? null : () => _mark(m['id'] as String), child: Text(s.t('yes')))),
          ]);
        },
      ),
    );
  }

  String _today() => DateTime.now().toIso8601String().substring(0, 10);

  Future<void> _search() async {
    final sv = AppScope.of(context);
    try {
      final r = await sv.api.get('/workers/matches', query: {'name': _q.text.trim()});
      setState(() => _matches = ((r['matches'] as List?) ?? const []).cast<Map>());
    } catch (e) { if (mounted) toast(context, errText(context, e)); }
  }

  Future<void> _mark(String workerId) async {
    final sv = AppScope.of(context);
    try {
      await sv.api.post('/attendance/assisted', {'worker_id': workerId, 'event_site_id': _site, 'verified_by': _by});
      if (mounted) toast(context, sv.s.t('pendingVerification'));
    } catch (e) { if (mounted) toast(context, errText(context, e)); }
  }
}

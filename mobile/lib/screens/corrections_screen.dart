import 'package:flutter/material.dart';

import '../core/app_scope.dart';
import '../core/ids.dart';
import '../core/outbox.dart';
import '../widgets/common.dart';

/// शिकायत / सुधार: "हाज़िरी गलत है" / "पैसे में फर्क है". Tap a ready sentence (typing optional), pick date + shift,
/// send. Status and the Admin's reason appear here. Only the worker's OWN requests are ever loaded (/me/disputes).
class CorrectionsScreen extends StatefulWidget {
  const CorrectionsScreen({super.key});
  @override
  State<CorrectionsScreen> createState() => _CorrectionsScreenState();
}

class _CorrectionsScreenState extends State<CorrectionsScreen> {
  int _reload = 0;

  Future<void> _new(String category) async {
    final sent = await Navigator.push<bool>(context, MaterialPageRoute(builder: (_) => _DisputeForm(category: category)));
    if (sent == true && mounted) setState(() => _reload++);
  }

  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    final s = sv.s;
    return Scaffold(
      appBar: AppBar(title: Text(s.t('corrections'))),
      body: ListView(padding: const EdgeInsets.all(12), children: [
        BigAction(key: const Key('dispAttendance'), icon: Icons.event_busy, label: s.t('wrongAttendance'), color: purple, onTap: () => _new('ATTENDANCE')),
        const SizedBox(height: 10),
        BigAction(key: const Key('dispMoney'), icon: Icons.currency_rupee, label: s.t('wrongMoney'), color: orange, onTap: () => _new('WAGE')),
        const SizedBox(height: 16),
        Loader<Map<String, dynamic>>(
          key: ValueKey(_reload),
          load: () => sv.api.get('/me/disputes'),
          builder: (c, d, reload) {
            final list = ((d['disputes'] as List?) ?? const []).cast<Map>();
            return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
              for (final x in list) _DisputeCard(d: x.cast<String, dynamic>(), onChanged: reload),
            ]);
          },
        ),
      ]),
    );
  }
}

class _DisputeCard extends StatelessWidget {
  const _DisputeCard({required this.d, required this.onChanged});
  final Map<String, dynamic> d;
  final VoidCallback onChanged;
  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    final s = sv.s;
    final st = d['status'] as String;
    final events = ((d['events'] as List?) ?? const []).cast<Map>();
    return Card(child: Padding(padding: const EdgeInsets.all(12), child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      Text(d['category'] == 'ATTENDANCE' ? s.t('wrongAttendance') : s.t('wrongMoney'), style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w800)),
      Text('${d['business_date'] ?? ''} ${d['shift_kind'] == 'NIGHT' ? s.t('nightShift') : (d['shift_kind'] == 'DAY' ? s.t('dayShift') : '')}'.trim()),
      Text(d['message'] as String, style: const TextStyle(fontSize: 16)),
      const SizedBox(height: 6),
      Text(s.t('st$st'), key: Key('dispStatus-${d['id']}'), style: TextStyle(fontWeight: FontWeight.w800, color: st == 'APPROVED' ? greenDark : (st == 'REJECTED' ? Colors.red.shade700 : orange))),
      if (d['decision_reason'] != null) Text('${d['decision_reason']}', style: const TextStyle(fontSize: 16)),
      for (final e in events) Text('· ${s.t('st${e['to_status']}')}  ${e['created_at']}', style: const TextStyle(color: Colors.black54)),
      if (st == 'NEEDS_INFO') Padding(padding: const EdgeInsets.only(top: 8), child: FilledButton(onPressed: () async {
        final ctrl = TextEditingController();
        final msg = await showDialog<String>(context: context, builder: (c) => AlertDialog(
              title: Text(s.t('reply')),
              content: TextField(controller: ctrl, maxLines: 3, maxLength: 500, autofocus: true),
              actions: [TextButton(onPressed: () => Navigator.pop(c), child: Text(s.t('cancel'))), FilledButton(onPressed: () => Navigator.pop(c, ctrl.text.trim()), child: Text(s.t('send')))],
            ));
        if (msg == null || msg.isEmpty || !context.mounted) return;
        try {
          await sv.api.post('/me/disputes/${d['id']}/reply', {'message': msg});
          onChanged();
        } catch (e) {
          if (context.mounted) toast(context, errText(context, e));
        }
      }, child: Text(s.t('reply')))),
    ])));
  }
}

class _DisputeForm extends StatefulWidget {
  const _DisputeForm({required this.category});
  final String category;
  @override
  State<_DisputeForm> createState() => _DisputeFormState();
}

class _DisputeFormState extends State<_DisputeForm> {
  final _text = TextEditingController();
  late DateTime _date = DateTime.now();
  String _shift = 'DAY';
  bool _busy = false;
  final _clientId = 'disp-${randomId(10)}'; // fixed for this form: double tap / retry = one complaint

  String _iso(DateTime d) => '${d.year.toString().padLeft(4, '0')}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';

  Future<void> _send() async {
    final sv = AppScope.of(context);
    final msg = _text.text.trim();
    if (msg.length < 3 || _busy) return;
    setState(() => _busy = true);
    try {
      final r = await sv.outbox.sendOrQueue(OutboxItem(id: null, kind: 'json', path: '/me/disputes', idempotencyKey: _clientId, body: {
        'category': widget.category, 'business_date': _iso(_date), 'shift_kind': _shift, 'message': msg, 'client_submission_id': _clientId,
      }));
      if (!mounted) return;
      toast(context, r == null ? sv.s.t('queued') : sv.s.t('disputeSent'));
      Navigator.pop(context, true);
    } catch (e) {
      if (mounted) { toast(context, errText(context, e)); setState(() => _busy = false); }
    }
  }

  @override
  Widget build(BuildContext context) {
    final s = AppScope.of(context).s;
    final quick = widget.category == 'ATTENDANCE' ? ['quickPresentNoAtt', 'quickHalfWrong'] : ['quickLessMoney', 'quickAdvanceWrong'];
    return Scaffold(
      appBar: AppBar(title: Text(widget.category == 'ATTENDANCE' ? s.t('wrongAttendance') : s.t('wrongMoney'))),
      body: SafeArea(child: ListView(padding: const EdgeInsets.all(16), children: [
        Text(s.t('whatHappened'), style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w800)),
        const SizedBox(height: 8),
        for (final k in quick) Padding(padding: const EdgeInsets.only(bottom: 8), child: OutlinedButton(
            key: Key('quick-$k'),
            style: OutlinedButton.styleFrom(minimumSize: const Size(48, 52), alignment: Alignment.centerLeft),
            onPressed: () => setState(() => _text.text = s.t(k)),
            child: Text(s.t(k), style: const TextStyle(fontSize: 17)))),
        TextField(key: const Key('dispText'), controller: _text, maxLines: 3, maxLength: 1000, style: const TextStyle(fontSize: 17), onChanged: (_) => setState(() {})),
        const SizedBox(height: 8),
        Row(children: [
          Expanded(child: OutlinedButton.icon(
            style: OutlinedButton.styleFrom(minimumSize: const Size(48, 52)),
            icon: const Icon(Icons.event),
            label: Text('${s.t('date')}: ${_iso(_date)}'),
            onPressed: () async {
              final now = DateTime.now();
              final d = await showDatePicker(context: context, initialDate: _date, firstDate: now.subtract(const Duration(days: 90)), lastDate: now);
              if (d != null) setState(() => _date = d);
            },
          )),
        ]),
        const SizedBox(height: 8),
        SegmentedButton<String>(
          segments: [ButtonSegment(value: 'DAY', label: Text(s.t('dayShift'))), ButtonSegment(value: 'NIGHT', label: Text(s.t('nightShift')))],
          selected: {_shift},
          onSelectionChanged: (v) => setState(() => _shift = v.first),
        ),
        const SizedBox(height: 16),
        FilledButton(key: const Key('dispSend'), onPressed: _busy || _text.text.trim().length < 3 ? null : _send, child: Text(s.t('send'))),
      ])),
    );
  }
}

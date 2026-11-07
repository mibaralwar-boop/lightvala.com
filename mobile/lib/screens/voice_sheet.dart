import 'package:flutter/material.dart';

import '../core/app_scope.dart';
import '../core/ids.dart';
import '../core/outbox.dart';
import '../widgets/common.dart';

/// BOLO: one tap → speak → the server turns it into a SUGGESTION (never a payment or stock movement).
/// Confirmation questions get big हाँ / नहीं buttons. Offline → transcript queued with a fixed submission id.
class VoiceSheet extends StatefulWidget {
  const VoiceSheet({super.key});
  @override
  State<VoiceSheet> createState() => _VoiceSheetState();
}

class _VoiceSheetState extends State<VoiceSheet> {
  String _status = '';
  String? _heard;
  Map<String, dynamic>? _confirm;
  bool _busy = false;
  final _typed = TextEditingController();

  Future<void> _send(String text) async {
    final sv = AppScope.of(context);
    setState(() { _busy = true; _heard = text; _confirm = null; });
    final sub = 'v-${randomId(10)}';
    final res = await sv.outbox.sendOrQueue(OutboxItem(id: null, kind: 'json', path: '/voice/reports', body: {'client_submission_id': sub, 'transcript': text, 'asr_provider': 'device', 'captured_at': DateTime.now().toUtc().toIso8601String()}, idempotencyKey: 'voice-$sub'));
    if (!mounted) return;
    if (res == null) {
      setState(() { _status = sv.s.t('queued'); _busy = false; });
      return;
    }
    final speak = (res['speak_hi'] as String?) ?? '';
    final results = ((res['results'] as List?) ?? const []).cast<Map>();
    final needs = results.where((r) => r['status'] == 'NEEDS_CONFIRMATION').toList();
    setState(() { _status = speak; _busy = false; _confirm = needs.isEmpty ? null : needs.first.cast<String, dynamic>(); });
    await sv.voice.say(speak);
  }

  Future<void> _listen() async {
    final sv = AppScope.of(context);
    setState(() => _status = sv.s.t('listening'));
    final t = await sv.voice.listen();
    if (!mounted) return;
    if (t == null) { setState(() => _status = sv.s.t('micDenied')); return; }
    await _send(t);
  }

  Future<void> _answer(String a) async {
    final sv = AppScope.of(context);
    try {
      final r = await sv.api.post('/voice/confirm', {'report_id': _confirm!['report_id'], 'answer': a});
      final speak = (r['speak_hi'] as String?) ?? sv.s.t('sent');
      setState(() { _status = speak; _confirm = null; });
      await sv.voice.say(speak);
    } catch (e) { if (mounted) setState(() => _status = errText(context, e)); }
  }

  @override
  Widget build(BuildContext context) {
    final s = AppScope.of(context).s;
    return SafeArea(child: Padding(padding: EdgeInsets.fromLTRB(20, 20, 20, 20 + MediaQuery.of(context).viewInsets.bottom), child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      Text(s.t('tapToSpeak'), style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w700), textAlign: TextAlign.center),
      const SizedBox(height: 16),
      Center(child: Semantics(button: true, label: s.t('speak'), child: InkWell(
        key: const Key('micBtn'),
        customBorder: const CircleBorder(),
        onTap: _busy ? null : _listen,
        child: Container(width: 120, height: 120, decoration: const BoxDecoration(color: green, shape: BoxShape.circle), child: const Icon(Icons.mic, color: Colors.white, size: 64)),
      ))),
      const SizedBox(height: 12),
      if (_heard != null) Text('“$_heard”', textAlign: TextAlign.center, style: const TextStyle(fontSize: 18, fontStyle: FontStyle.italic)),
      if (_status.isNotEmpty) Padding(padding: const EdgeInsets.only(top: 8), child: Text(_status, key: const Key('voiceStatus'), textAlign: TextAlign.center, style: const TextStyle(fontSize: 18))),
      if (_confirm != null) Padding(padding: const EdgeInsets.only(top: 12), child: Row(children: [
        Expanded(child: FilledButton(key: const Key('voiceYes'), onPressed: () => _answer('yes'), child: Text(s.t('yes')))),
        const SizedBox(width: 12),
        Expanded(child: OutlinedButton(onPressed: () => _answer('no'), child: Text(s.t('no')))),
      ])),
      ExpansionTile(title: Text(s.t('typeInstead')), children: [
        TextField(controller: _typed, key: const Key('voiceTyped'), decoration: const InputDecoration(hintText: 'बीस PAR लाइट लग गई')),
        Align(alignment: Alignment.centerRight, child: TextButton(onPressed: () { if (_typed.text.trim().isNotEmpty) _send(_typed.text.trim()); }, child: Text(s.t('sent')))),
      ]),
    ])));
  }
}

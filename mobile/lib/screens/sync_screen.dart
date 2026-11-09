import 'package:flutter/material.dart';

import '../core/app_scope.dart';
import '../core/outbox.dart';
import '../widgets/common.dart';

/// "भेजना बाकी": the worker's own queued requests (never their encrypted contents), with Retry and — only for safe
/// drafts such as an unsent photo or voice report — Discard with a confirmation. Duty stop, attendance and money
/// requests can never be discarded here.
class SyncScreen extends StatefulWidget {
  const SyncScreen({super.key});
  @override
  State<SyncScreen> createState() => _SyncScreenState();
}

class _SyncScreenState extends State<SyncScreen> {
  List<QueuedView>? _items;
  bool _busy = false;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (_items == null) _load();
  }

  Future<void> _load() async {
    if (!mounted) return;
    final items = await AppScope.of(context).outbox.items();
    if (mounted) setState(() => _items = items);
  }

  Future<void> _retry() async {
    if (_busy) return;
    setState(() => _busy = true);
    try { await AppScope.of(context).outbox.flush(); } catch (_) {}
    await _load();
    if (mounted) setState(() => _busy = false);
  }

  String _label(String path) {
    final s = AppScope.of(context).s;
    if (path == '/duty/stop') return s.t('endDuty');
    if (path.startsWith('/duty/')) return s.t('onDuty');
    if (path == '/media/photos') return s.t('takePhoto');
    if (path == '/voice/reports') return s.t('speak');
    if (path == '/me/meals') return s.t('tiffinToday');
    if (path == '/me/disputes') return s.t('corrections');
    if (path == '/me/work-updates') return s.t('myUpdates');
    if (path == '/me/advances') return s.t('requestAdvance');
    return path;
  }

  Future<void> _discard(QueuedView v) async {
    final s = AppScope.of(context).s;
    final ok = await showDialog<bool>(context: context, builder: (c) => AlertDialog(
          content: Text(s.t('discardConfirm'), style: const TextStyle(fontSize: 17)),
          actions: [
            FilledButton(autofocus: true, onPressed: () => Navigator.pop(c, false), child: Text(s.t('cancel'))),
            TextButton(key: const Key('discardYes'), onPressed: () => Navigator.pop(c, true), child: Text(s.t('discard'))),
          ],
        ));
    if (ok != true || !mounted) return;
    await AppScope.of(context).outbox.discard(v.id);
    await _load();
  }

  @override
  Widget build(BuildContext context) {
    final s = AppScope.of(context).s;
    final items = _items;
    return Scaffold(
      appBar: AppBar(title: Text(s.t('queuedItems'))),
      body: items == null
          ? const Center(child: CircularProgressIndicator())
          : items.isEmpty
              ? Center(child: Text(s.t('nothingQueued'), key: const Key('nothingQueued'), style: const TextStyle(fontSize: 20)))
              : ListView(padding: const EdgeInsets.all(12), children: [
                  FilledButton.icon(key: const Key('syncRetry'), onPressed: _busy ? null : _retry, icon: const Icon(Icons.sync), label: Text(s.t('retry'))),
                  const SizedBox(height: 8),
                  for (final v in items)
                    Card(child: ListTile(
                      leading: Icon(v.needsReview ? Icons.error_outline : Icons.schedule, color: orange),
                      title: Text(_label(v.path), style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w700)),
                      subtitle: Text([
                        if (v.needsReview) s.t('needsReview') else s.t('pendingSync'),
                        '${s.t('attempts')}: ${v.attempts}',
                        if (v.lastError != null) v.lastError!,
                      ].join(' · ')),
                      trailing: v.canDiscard && !_busy
                          ? IconButton(key: Key('discard-${v.id}'), tooltip: s.t('discard'), icon: const Icon(Icons.delete_outline), onPressed: () => _discard(v))
                          : null,
                    )),
                ]),
    );
  }
}

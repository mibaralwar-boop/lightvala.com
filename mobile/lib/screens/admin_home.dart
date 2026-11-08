import 'package:flutter/material.dart';

import '../core/app_scope.dart';
import '../core/money.dart';
import '../widgets/common.dart';
import 'approvals_screen.dart';
import 'settings_screen.dart';
import 'staff_create_screen.dart';
import 'admin_reports_screen.dart';

/// Own-firm overview. Every request is also authorized and tenant-scoped by PHP.
class AdminHome extends StatelessWidget {
  const AdminHome({super.key});
  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    if (sv.session.role != 'ADMIN') return const Scaffold(body: Center(child: Text('अनुमति नहीं है।')));
    return Scaffold(
      appBar: AppBar(title: const Text('फर्म डैशबोर्ड'), actions: [
        IconButton(tooltip: sv.s.t('settings'), icon: const Icon(Icons.settings), onPressed: () => Navigator.push(context, MaterialPageRoute(builder: (_) => const SettingsScreen()))),
      ]),
      body: Loader<Map<String, dynamic>>(
        load: () => sv.api.get('/admin/overview'),
        builder: (c, d, reload) {
          final duty = (d['on_duty'] as Map?) ?? {};
          final money = (d['money'] as Map?) ?? {};
          return ListView(padding: const EdgeInsets.all(16), children: [
            Text('${d['date'] ?? ''}', style: Theme.of(c).textTheme.titleLarge),
            Text('ड्यूटी: ${duty['workers'] ?? 0} कर्मचारी · ${duty['drivers'] ?? 0} ड्राइवर'),
            for (final pair in [('cash_paise', 'नकद'), ('bank_paise', 'बैंक'), ('upi_paise', 'UPI'), ('wages_payable_paise', 'देय मजदूरी')])
              if (money[pair.$1] != null) ListTile(title: Text(pair.$2), trailing: Text(inr((money[pair.$1] as num).toInt()))),
            OutlinedButton.icon(onPressed: reload, icon: const Icon(Icons.refresh), label: const Text('ताज़ा करें')),
            for (final pair in [('staff', 'कर्मचारी'), ('devices', 'नए फ़ोन की मंज़ूरी'), ('approvals', 'काम की मंज़ूरी')])
              Card(child: ListTile(title: Text(pair.$2), trailing: const Icon(Icons.chevron_right), onTap: () => Navigator.push(c, MaterialPageRoute(builder: (_) => pair.$1 == 'approvals'
                  ? Scaffold(appBar: AppBar(title: const Text('काम की मंज़ूरी')), body: const SafeArea(child: ApprovalsScreen())) : AdminListScreen(kind: pair.$1))))),
            for (final stock in [true, false]) Card(child: ListTile(title: Text(stock ? 'स्टॉक शेष' : 'नकद / बैंक बही'), trailing: const Icon(Icons.chevron_right),
              onTap: () => Navigator.push(c, MaterialPageRoute(builder: (_) => AdminReportsScreen(stock: stock))))),
            for (final site in ((d['sites'] as List?) ?? const []).cast<Map>())
              Card(child: ListTile(title: Text('${site['venue_hi'] ?? site['code']}'), subtitle: Text('${site['event'] ?? ''} · ${site['status'] ?? ''}'))),
          ]);
        },
      ),
    );
  }
}

class AdminListScreen extends StatefulWidget {
  const AdminListScreen({super.key, required this.kind});
  final String kind;
  @override
  State<AdminListScreen> createState() => _AdminListScreenState();
}

class _AdminListScreenState extends State<AdminListScreen> {
  final _busy = <String>{};
  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    if (sv.session.role != 'ADMIN') return const Scaffold(body: Center(child: Text('अनुमति नहीं है।')));
    final devices = widget.kind == 'devices';
    return Scaffold(appBar: AppBar(title: Text(devices ? 'नए फ़ोन की मंज़ूरी' : 'कर्मचारी')), body: Loader<Map<String, dynamic>>(
      load: () => sv.api.get(devices ? '/admin/devices' : '/staff'),
      builder: (c, d, reload) {
        final rows = ((d[devices ? 'requests' : 'staff'] as List?) ?? const []).cast<Map>();
        return ListView(padding: const EdgeInsets.all(16), children: [
          OutlinedButton.icon(onPressed: reload, icon: const Icon(Icons.refresh), label: const Text('ताज़ा करें')),
          if (!devices) FilledButton.icon(onPressed: () async {
            final saved = await Navigator.push<bool>(c, MaterialPageRoute(builder: (_) => const StaffCreateScreen()));
            if (saved == true && c.mounted) reload();
          }, icon: const Icon(Icons.person_add), label: const Text('कर्मचारी जोड़ें')),
          if (rows.isEmpty) const Padding(padding: EdgeInsets.all(24), child: Text('कोई रिकॉर्ड नहीं है।')),
          for (final row in rows) Card(child: Padding(padding: const EdgeInsets.all(12), child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text('${row['name_hi'] ?? row['name'] ?? row['code']}', style: Theme.of(c).textTheme.titleLarge),
            if (!devices) Text('${row['code'] ?? ''} · ${row['status'] ?? ''} · ${row['today'] ?? ''}'),
            if (devices) ...[
              Text('मौजूदा फ़ोन: ${row['current_device'] ?? '—'}\nनया फ़ोन: ${row['device_label'] ?? '—'}'),
              Text('अनुरोध: ${row['requested_at'] ?? ''}'),
              Wrap(spacing: 12, children: [for (final approve in [true, false]) OutlinedButton(
                onPressed: _busy.contains(row['id']) ? null : () => _decide(row, approve, reload),
                child: Text(approve ? 'मंज़ूर करें' : 'अस्वीकार करें'),
              )]),
            ],
          ]))),
        ]);
      },
    ));
  }

  Future<void> _decide(Map row, bool approve, VoidCallback reload) async {
    final sv = AppScope.of(context);
    final ok = await showDialog<bool>(context: context, builder: (c) => AlertDialog(
      title: Text(approve ? 'फ़ोन बदलने की मंज़ूरी?' : 'अनुरोध अस्वीकार करें?'),
      content: const Text('कर्मचारी से पहचान की पुष्टि करें। मंज़ूरी से पुराने फ़ोन का प्रवेश बंद हो सकता है।'),
      actions: [TextButton(onPressed: () => Navigator.pop(c, false), child: const Text('रद्द करें')), FilledButton(onPressed: () => Navigator.pop(c, true), child: const Text('पुष्टि करें'))],
    ));
    if (ok != true || !mounted) return;
    final id = row['id'] as String;
    setState(() => _busy.add(id));
    try {
      await sv.api.post('/admin/devices/$id/decide', {'decision': approve ? 'approve' : 'reject', 'reason': 'Admin confirmed in mobile app'});
      if (mounted) reload();
    } catch (e) { if (mounted) toast(context, errText(context, e)); }
    finally { if (mounted) setState(() => _busy.remove(id)); }
  }
}

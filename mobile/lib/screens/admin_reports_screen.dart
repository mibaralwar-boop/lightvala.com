import 'package:flutter/material.dart';
import '../core/app_scope.dart';
import '../core/money.dart';
import '../widgets/common.dart';

/// Read-only accounting/stock views. Balances are returned by the central ledger, never recomputed as floating point.
class AdminReportsScreen extends StatefulWidget {
  const AdminReportsScreen({super.key, required this.stock});
  final bool stock;
  @override
  State<AdminReportsScreen> createState() => _AdminReportsScreenState();
}
class _AdminReportsScreenState extends State<AdminReportsScreen> {
  String _account = 'CASH';
  late DateTimeRange _range;
  @override
  void initState() {
    super.initState();
    final ist = DateTime.now().toUtc().add(const Duration(hours: 5, minutes: 30));
    _range = DateTimeRange(start: DateTime(ist.year, ist.month, 1), end: DateTime(ist.year, ist.month, ist.day));
  }
  String _date(DateTime d) => '${d.year}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';
  String _money(Object? value) {
    final paise = value is num ? value.toInt() : int.tryParse('$value');
    return paise == null ? 'अनुपलब्ध' : inr(paise);
  }
  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    if (sv.session.role != 'ADMIN') return const Scaffold(body: Center(child: Text('अनुमति नहीं है।')));
    return Scaffold(appBar: AppBar(title: Text(widget.stock ? 'स्टॉक शेष' : 'नकद / बैंक बही')), body: Column(children: [
      if (!widget.stock) Padding(padding: const EdgeInsets.all(12), child: Column(children: [
        DropdownButtonFormField<String>(initialValue: _account, decoration: const InputDecoration(labelText: 'खाता'), items: [for (final a in ['CASH', 'BANK', 'UPI', 'CARD']) DropdownMenuItem(value: a, child: Text(a))], onChanged: (v) => setState(() => _account = v!)),
        OutlinedButton(onPressed: () async {
          final range = await showDateRangePicker(context: context, firstDate: DateTime(2000), lastDate: DateTime(2100), initialDateRange: _range);
          if (range != null && mounted) setState(() => _range = range);
        }, child: Text('${_date(_range.start)} — ${_date(_range.end)}')),
      ])),
      Expanded(child: Loader<Map<String, dynamic>>(
        key: ValueKey('${widget.stock}:$_account:${_date(_range.start)}:${_date(_range.end)}'),
        load: () => widget.stock ? sv.api.get('/stock/balances') : sv.api.get('/finance/cashbook', query: {'account': _account, 'from': _date(_range.start), 'to': _date(_range.end)}),
        builder: (c, d, reload) {
          final rows = ((d[widget.stock ? 'balances' : 'rows'] as List?) ?? const []).cast<Map>();
          return ListView(padding: const EdgeInsets.all(16), children: [
            OutlinedButton.icon(onPressed: reload, icon: const Icon(Icons.refresh), label: const Text('ताज़ा करें')),
            if (!widget.stock) ...[
              Text('शुरुआती शेष: ${_money(d['opening_paise'])}'),
              Text('अंतिम शेष: ${_money(d['closing_paise'])}', style: Theme.of(c).textTheme.titleLarge),
            ],
            if (rows.isEmpty) const Text('चुने हुए खाते / अवधि में कोई रिकॉर्ड नहीं है।'),
            for (final row in rows) Card(child: ListTile(
              title: Text(widget.stock ? '${row['name_hi']} (${row['sku']})' : '${row['date']} · ${row['kind']}'),
              subtitle: Text(widget.stock ? '${row['location_name']} · ${row['site_code'] ?? row['reg_no'] ?? row['kind']}' : '${row['memo'] ?? ''}\nआया ${_money(row['in_paise'])} · गया ${_money(row['out_paise'])}'),
              trailing: Text(widget.stock ? '${row['qty']}' : _money(row['balance_paise'])),
            )),
          ]);
        },
      )),
    ]));
  }
}

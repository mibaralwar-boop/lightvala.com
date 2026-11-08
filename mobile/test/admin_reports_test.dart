import 'package:flutter_test/flutter_test.dart';
import 'package:lighthouse/screens/admin_reports_screen.dart';
import 'fakes.dart';
void main() {
  testWidgets('cashbook displays server opening, running and closing balances', (t) async {
    phoneSize(t);
    final (sv, server, _, _) = await makeServices(user: {...labourUser, 'role': 'ADMIN'});
    server.routes['GET /finance/cashbook'] = (200, {'opening_paise': 10000, 'closing_paise': 15000, 'rows': [{'date': '2026-11-08', 'kind': 'CLIENT_RECEIPT', 'in_paise': 5000, 'out_paise': 0, 'balance_paise': 15000}]});
    await t.pumpWidget(wrap(sv, const AdminReportsScreen(stock: false)));
    await settle(t);
    expect(find.text('शुरुआती शेष: ₹100'), findsOneWidget);
    expect(find.text('अंतिम शेष: ₹150'), findsOneWidget);
    expect(server.calls.single.url.queryParameters['account'], 'CASH');
  });
  testWidgets('stock view uses central balances, not fabricated totals', (t) async {
    final (sv, server, _, _) = await makeServices(user: {...labourUser, 'role': 'ADMIN'});
    server.routes['GET /stock/balances'] = (200, {'balances': [{'name_hi': 'पार लाइट', 'sku': 'PAR', 'location_name': 'गोदाम', 'kind': 'WAREHOUSE', 'qty': 12}]});
    await t.pumpWidget(wrap(sv, const AdminReportsScreen(stock: true)));
    await settle(t);
    expect(find.text('पार लाइट (PAR)'), findsOneWidget);
    expect(find.text('12'), findsOneWidget);
  });
}

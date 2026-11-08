import 'package:flutter_test/flutter_test.dart';
import 'package:lighthouse/screens/admin_home.dart';
import 'fakes.dart';

void main() {
  testWidgets('Admin displays own-firm server balances and opens staff', (t) async {
    phoneSize(t);
    final (sv, server, _, _) = await makeServices(user: {...labourUser, 'role': 'ADMIN'});
    server.routes['GET /admin/overview'] = (200, {'date': '2026-11-08', 'on_duty': {'workers': 2, 'drivers': 1}, 'money': {'cash_paise': 123450}, 'sites': []});
    server.routes['GET /staff'] = (200, {'staff': [{'name_hi': 'परीक्षण कर्मचारी', 'code': 'SYNTH-1', 'status': 'ACTIVE'}]});
    await t.pumpWidget(wrap(sv, const AdminHome()));
    await settle(t);
    expect(find.text('₹1,234.50'), findsOneWidget);
    await t.tap(find.text('कर्मचारी'));
    await settle(t);
    expect(find.text('परीक्षण कर्मचारी'), findsOneWidget);
    expect(server.paths, contains('GET /staff'));
  });
  testWidgets('Labour cannot open Admin screen or fetch its data', (t) async {
    final (sv, server, _, _) = await makeServices(user: labourUser);
    await t.pumpWidget(wrap(sv, const AdminHome()));
    await settle(t);
    expect(find.text('अनुमति नहीं है।'), findsOneWidget);
    expect(server.calls, isEmpty);
  });
}

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:lighthouse/screens/staff_create_screen.dart';
import 'fakes.dart';

void main() {
  testWidgets('no-phone employee uses exact paise and explicit confirmation', (t) async {
    phoneSize(t);
    final (sv, server, _, _) = await makeServices(user: {...labourUser, 'role': 'ADMIN'});
    server.routes['POST /staff/onboard'] = (200, {'worker': {'id': 'synthetic-worker'}});
    await t.pumpWidget(wrap(sv, const StaffCreateScreen()));
    await t.enterText(find.byKey(const Key('staffName')), 'परीक्षण कर्मचारी');
    await t.enterText(find.byKey(const Key('staffRate')), '800');
    await t.tap(find.byKey(const Key('saveStaff')));
    await settle(t);
    expect(server.calls, isEmpty);
    await t.tap(find.text('पुष्टि करें'));
    await settle(t);
    final body = server.bodyOf('POST /staff/onboard');
    expect(body['rate_paise'], 80000);
    expect(body['phone_type'], 'NONE');
    expect((body['login'] as Map)['enabled'], isFalse);
    expect(server.calls.single.headers['Idempotency-Key'], startsWith('staff-'));
  });
  testWidgets('empty employee form does not issue a POST', (t) async {
    final (sv, server, _, _) = await makeServices(user: {...labourUser, 'role': 'ADMIN'});
    await t.pumpWidget(wrap(sv, const StaffCreateScreen()));
    await t.tap(find.byKey(const Key('saveStaff')));
    await settle(t);
    expect(server.calls, isEmpty);
    expect(find.text('नाम, मोबाइल और मजदूरी / PIN जाँचें।'), findsOneWidget);
  });
}

import 'dart:async';
import 'package:flutter_test/flutter_test.dart';
import 'package:lighthouse/screens/driver_home.dart';
import 'fakes.dart';
void main() {
  testWidgets('Driver restores own duty, vehicle and active trip without creating a new trip', (t) async {
    phoneSize(t);
    final (sv, server, _, _) = await makeServices(user: {...labourUser, 'role': 'MANAGER', 'capabilities': ['driver', 'transport', 'pickup']});
    server.routes['GET /lookups'] = (200, {'vehicles': [{'id': 'v1', 'reg_no': 'SYNTH-01'}]});
    server.routes['GET /duty/state'] = (200, {'duty': {'id': 'd1', 'status': 'ON_DUTY', 'vehicle_id': 'v1'}, 'trip': {'id': 'trip-12345678', 'vehicle_id': 'v1'}});
    server.routes['GET /trips/trip-12345678/manifest'] = (200, {'assigned_today': [], 'passengers': []});
    await t.pumpWidget(wrap(sv, const DriverHome()));
    await settle(t);
    expect(sv.tracker.active, isTrue);
    expect(find.textContaining('trip-123'), findsOneWidget);
    expect(server.paths.where((p) => p == 'POST /trips'), isEmpty);
    unawaited(sv.tracker.stop(flush: false));
    await settle(t);
    await t.pump(const Duration(seconds: 30));
  });
}

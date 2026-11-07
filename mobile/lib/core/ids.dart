import 'dart:math';

final _rng = Random.secure();

/// Random hex id (client_submission_id, Idempotency-Key, install id). Never derived from device identifiers.
String randomId([int bytes = 16]) => List.generate(bytes, (_) => _rng.nextInt(256).toRadixString(16).padLeft(2, '0')).join();

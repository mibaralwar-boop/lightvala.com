import 'dart:convert';

import 'package:cryptography/cryptography.dart';

import 'kv.dart';

/// AES-256-GCM for data at rest in the app sandbox (offline outbox). The 256-bit key is generated once and kept
/// in Android Keystore-backed secure storage; the SQLite file therefore never holds readable payloads.
class CryptoBox {
  CryptoBox._(this._key);
  final SecretKey _key;
  static final _algo = AesGcm.with256bits();

  static Future<CryptoBox> open(SecureKV kv) async {
    var k = await kv.read('outbox_key');
    if (k == null) {
      final key = await _algo.newSecretKey();
      k = base64Encode(await key.extractBytes());
      await kv.write('outbox_key', k);
    }
    return CryptoBox._(SecretKey(base64Decode(k)));
  }

  Future<String> seal(String plain) async {
    final box = await _algo.encrypt(utf8.encode(plain), secretKey: _key);
    return base64Encode(box.concatenation());
  }

  /// Throws on tampering or a wrong key (GCM authentication).
  Future<String> unseal(String sealed) async {
    final box = SecretBox.fromConcatenation(base64Decode(sealed), nonceLength: _algo.nonceLength, macLength: _algo.macAlgorithm.macLength);
    return utf8.decode(await _algo.decrypt(box, secretKey: _key));
  }
}

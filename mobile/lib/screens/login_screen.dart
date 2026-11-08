import 'dart:async';
import 'dart:io';

import 'package:flutter/material.dart';

import '../config.dart';
import '../core/api.dart';
import '../core/app_scope.dart';
import '../widgets/common.dart';

/// PIN (labour) / password (staff) login — no OTP. A new phone gets "waiting for Admin approval", never a session.
class LoginScreen extends StatefulWidget {
  const LoginScreen({super.key});
  @override
  State<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends State<LoginScreen> {
  final _phone = TextEditingController();
  final _pin = TextEditingController();
  String? _msg;
  bool _busy = false;
  bool _show = false;
  bool _checkingServer = false;
  String? _serverMessage;
  /// Only when the same mobile + PIN/password opens accounts in several firms (server: 409 choose_firm).
  List<Map<String, dynamic>> _firms = const [];

  /// One login for everybody: mobile + PIN/password. Firm, role and permissions come from the account (lightvala.com).
  Future<void> _login([String? firm]) async {
    if (_busy) return; // Avoid duplicate authentication attempts and lockout increments.
    var phone = _phone.text.trim().replaceAll(RegExp(r'[\s()\-]'), '');
    if (phone.startsWith('+91') && phone.length == 13) phone = phone.substring(3);
    if (!RegExp(r'^[6-9][0-9]{9}$').hasMatch(phone) || _pin.text.isEmpty) {
      setState(() => _msg = '10 अंकों का मोबाइल नंबर और PIN / पासवर्ड भरें।');
      return;
    }
    FocusManager.instance.primaryFocus?.unfocus();
    final sv = AppScope.of(context);
    setState(() { _busy = true; _msg = null; });
    try {
      final loginBody = <String, dynamic>{
        'firm': ?firm,
        'phone': phone, 'secret': _pin.text, 'client': 'mobile',
        'install_id': sv.session.installId, 'device_label': 'Android',
      };
      Map<String, dynamic> d;
      try {
        d = await sv.api.post('/auth/login', loginBody);
      } on ApiError catch (e) {
        // The currently deployed web release (rc2) requires "firm". Newer
        // backends select a firm automatically and never enter this fallback.
        // Retry ONLY the explicit validation error from our known live host.
        // Do not retry incorrect secrets, lockouts or device-approval errors.
        if (firm != null ||
            sv.api.baseUrl != AppConfig.productionApi ||
            e.status != 422 || e.code != 'missing_field' ||
            e.extra['field'] != 'firm') {
          rethrow;
        }
        d = await sv.api.post('/auth/login', {
          ...loginBody, 'firm': AppConfig.legacyLiveFirm,
        });
      }
      final user = (d['user'] as Map).cast<String, dynamic>();
      await sv.session.save(d['token'] as String, user, ((user['firm'] as Map?)?['slug'] as String?) ?? firm ?? '');
      sv.lang.value = (user['lang'] as String?) ?? 'hi';
      sv.authChanged.changed();
    } on ApiError catch (e) {
      if (!mounted) return;
      setState(() {
        if (e.code == 'choose_firm') {
          _firms = ((e.extra['firms'] as List?) ?? const []).map((f) => (f as Map).cast<String, dynamic>()).toList();
          _msg = null;
        } else {
          _firms = const [];
          _msg = e.code == 'device_change_pending' ? sv.s.t('devicePending') : '${e.message(sv.lang.value)} (कोड: ${e.code})';
        }
      });
      // The form is scrollable; show errors on-screen even when the keyboard
      // covers the bottom of the form. Never display a PIN or bearer token.
      if (_msg != null) _showLoginError(_msg!);
    } on OfflineError catch (e) {
      if (mounted) {
        setState(() => _msg = _connectionError(e));
        _showLoginError(_msg!);
      }
    } catch (_) {
      if (mounted) {
        setState(() => _msg = 'लॉगिन पूरा नहीं हो सका। नीचे सर्वर कनेक्शन जाँचें दबाएँ।');
        _showLoginError(_msg!);
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  void _showLoginError(String message) {
    if (!mounted) return;
    ScaffoldMessenger.of(context).hideCurrentSnackBar();
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(content: Text(message), duration: const Duration(seconds: 6)),
    );
  }

  String _connectionError(OfflineError e) {
    if (e.cause is HandshakeException) return 'सुरक्षित HTTPS कनेक्शन नहीं बना (TLS)। फ़ोन की तारीख/समय जाँचें; सुरक्षा बंद न करें।';
    if (e.cause is TimeoutException) return 'सर्वर ने समय पर जवाब नहीं दिया (timeout)। इंटरनेट जाँचें और फिर कोशिश करें।';
    return 'सर्वर से संपर्क नहीं हो पाया। इंटरनेट जाँचें और नीचे सर्वर कनेक्शन जाँचें दबाएँ।';
  }

  @override
  void dispose() {
    _phone.dispose();
    _pin.dispose();
    super.dispose();
  }

  Future<void> _checkServer() async {
    if (_checkingServer || _busy) return;
    final sv = AppScope.of(context);
    setState(() { _checkingServer = true; _serverMessage = null; });
    try {
      await sv.api.get('/health');
      if (mounted) setState(() => _serverMessage = '✓ सर्वर से कनेक्शन सही है। अगर लॉगिन नहीं हो रहा तो PIN, अकाउंट या फ़ोन की मंजूरी जाँचें।');
    } on ApiError catch (e) {
      if (mounted) setState(() => _serverMessage = 'सर्वर से जवाब आया, लेकिन जाँच सफल नहीं हुई (HTTP ${e.status}, ${e.code})।');
    } on OfflineError catch (e) {
      if (mounted) setState(() => _serverMessage = _connectionError(e));
    } catch (_) {
      if (mounted) setState(() => _serverMessage = 'सर्वर जाँच पूरी नहीं हुई। नेटवर्क या ऐप की सेटिंग जाँचें।');
    } finally {
      if (mounted) setState(() => _checkingServer = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    final s = sv.s;
    final hi = sv.lang.value == 'hi';
    return Scaffold(
      body: SafeArea(child: ListView(padding: const EdgeInsets.all(20), children: [
        const SizedBox(height: 24),
        Row(children: [
          Container(width: 52, height: 52, decoration: BoxDecoration(color: green, borderRadius: BorderRadius.circular(14)), alignment: Alignment.center,
              child: const Text('L', style: TextStyle(color: Colors.white, fontSize: 28, fontWeight: FontWeight.w900))),
          const SizedBox(width: 12),
          Expanded(child: Text(s.t('appName'), style: const TextStyle(fontSize: 30, fontWeight: FontWeight.w800))),
        ]),
        const SizedBox(height: 28),
        TextField(controller: _phone, decoration: InputDecoration(labelText: s.t('phone')), keyboardType: TextInputType.phone, key: const Key('phone'),
            readOnly: _busy, onChanged: (_) { if (_firms.isNotEmpty) setState(() => _firms = const []); }),
        TextField(controller: _pin, readOnly: _busy, onChanged: (_) { if (_firms.isNotEmpty) setState(() => _firms = const []); }, obscureText: !_show, autocorrect: false, enableSuggestions: false, keyboardType: TextInputType.visiblePassword, key: const Key('pin'),
            decoration: InputDecoration(labelText: s.t('pin'), suffixIcon: IconButton(key: const Key('showPin'), tooltip: s.t(_show ? 'hide' : 'show'),
                icon: Icon(_show ? Icons.visibility_off : Icons.visibility), onPressed: () => setState(() => _show = !_show))),
            onSubmitted: (_) => _login()),
        const SizedBox(height: 20),
        FilledButton(
          onPressed: _busy ? null : () => _login(),
          key: const Key('loginBtn'),
          child: _busy
              ? const Row(mainAxisAlignment: MainAxisAlignment.center, mainAxisSize: MainAxisSize.min, children: [
                  SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white)),
                  SizedBox(width: 12),
                  Text('लॉगिन जाँच रहे हैं…'),
                ])
              : Text(s.t('login')),
        ),
        const SizedBox(height: 12),
        OutlinedButton(
          key: const Key('serverCheckBtn'),
          onPressed: (_checkingServer || _busy) ? null : _checkServer,
          child: Text(_checkingServer ? 'सर्वर जाँच रहे हैं…' : 'सर्वर कनेक्शन जाँचें'),
        ),
        if (_serverMessage != null)
          Padding(padding: const EdgeInsets.only(top: 8), child: Text(_serverMessage!, key: const Key('serverCheckResult'), textAlign: TextAlign.center)),
        Padding(
          padding: const EdgeInsets.only(top: 8),
          child: Text('सर्वर: ${Uri.parse(sv.api.baseUrl).host}', key: const Key('apiHost'), textAlign: TextAlign.center, style: const TextStyle(color: Colors.black54, fontSize: 13)),
        ),
        if (_firms.isNotEmpty) ...[
          Padding(padding: const EdgeInsets.only(top: 18, bottom: 6), child: Text(s.t('chooseFirm'), key: const Key('chooseFirmMsg'), style: const TextStyle(fontSize: 17))),
          for (final f in _firms)
            Padding(padding: const EdgeInsets.only(top: 8), child: OutlinedButton(key: Key('firm_${f['slug']}'), onPressed: _busy ? null : () => _login(f['slug'] as String),
                child: Text(((hi ? f['name_hi'] : f['name_en']) ?? f['slug']).toString(), style: const TextStyle(fontSize: 18)))),
        ],
        if (_msg != null) Padding(padding: const EdgeInsets.only(top: 16), child: Text(_msg!, key: const Key('loginMsg'), style: const TextStyle(color: Colors.red, fontSize: 17))),
      ])),
    );
  }
}

/// Forced first change (Admin-set PIN/password) and voluntary change.
class ChangeSecretScreen extends StatefulWidget {
  const ChangeSecretScreen({super.key});
  @override
  State<ChangeSecretScreen> createState() => _ChangeSecretScreenState();
}

class _ChangeSecretScreenState extends State<ChangeSecretScreen> {
  final _cur = TextEditingController();
  final _new = TextEditingController();
  String? _msg;
  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    final s = sv.s;
    return Scaffold(
      appBar: AppBar(title: Text(s.t('changePin'))),
      body: ListView(padding: const EdgeInsets.all(20), children: [
        TextField(controller: _cur, obscureText: true, decoration: InputDecoration(labelText: s.t('current'))),
        TextField(controller: _new, obscureText: true, decoration: InputDecoration(labelText: s.t('newSecret'))),
        const SizedBox(height: 16),
        FilledButton(onPressed: () async {
          try {
            await sv.api.post('/auth/secret/change', {'current': _cur.text, 'new': _new.text});
            final me = await sv.api.get('/me');
            await sv.session.updateUser((me['user'] as Map).cast<String, dynamic>());
            sv.authChanged.changed();
          } catch (e) { setState(() => _msg = errText(context, e)); }
        }, child: Text(s.t('save'))),
        if (_msg != null) Padding(padding: const EdgeInsets.only(top: 12), child: Text(_msg!, style: const TextStyle(color: Colors.red))),
      ]),
    );
  }
}

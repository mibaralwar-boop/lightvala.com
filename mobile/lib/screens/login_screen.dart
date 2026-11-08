import 'dart:async';
import 'dart:io';

import 'package:flutter/material.dart';

import '../core/api.dart';
import '../core/app_scope.dart';
import '../core/phone.dart';
import '../core/session.dart';
import '../widgets/common.dart';

/// PIN (labour) / password (staff) login — no OTP. A new phone gets "waiting for Admin approval", never a session.
///
/// v0.7.0 (P0 login audit):
///  * mobile number normalised exactly like the server (+91 / 91 / 0 / spaces / hyphens);
///  * a PIN typed with Hindi (Devanagari) digits is sent as ASCII digits;
///  * no hard-coded firm: if an older server insists on a firm code, a firm-code field is shown instead;
///  * every outcome is shown on screen (device approval, lock, rate limit, suspended firm, storage, TLS, timeout);
///  * one request at a time — a double tap can never count two failed attempts.
class LoginScreen extends StatefulWidget {
  const LoginScreen({super.key});
  @override
  State<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends State<LoginScreen> {
  final _phone = TextEditingController();
  final _pin = TextEditingController();
  final _firmCode = TextEditingController();
  String? _msg;
  bool _msgIsInfo = false;
  bool _busy = false;
  bool _show = false;
  bool _checkingServer = false;
  bool _needFirmCode = false;
  String? _serverMessage;
  /// Only when the same mobile + PIN/password opens accounts in several firms (server: 409 choose_firm).
  List<Map<String, dynamic>> _firms = const [];

  void _setMsg(String? m, {bool info = false}) {
    _msg = m;
    _msgIsInfo = info;
  }

  /// One login for everybody: mobile + PIN/password. Firm, role and permissions come from the account (lightvala.com).
  Future<void> _login([String? firm]) async {
    if (_busy) return; // Avoid duplicate authentication attempts and lockout increments.
    final phone = normalizeIndianMobile(_phone.text);
    final secret = canonicalSecret(_pin.text);
    if (phone == null || secret.trim().isEmpty) {
      setState(() => _setMsg('10 अंकों का मोबाइल नंबर और PIN / पासवर्ड भरें।'));
      return;
    }
    final typedFirm = _firmCode.text.trim().toLowerCase();
    if (_needFirmCode && firm == null && typedFirm.isEmpty) {
      setState(() => _setMsg('फर्म कोड भरें (एडमिन से पूछें)।'));
      return;
    }
    firm ??= _needFirmCode ? typedFirm : null;
    FocusManager.instance.primaryFocus?.unfocus();
    final sv = AppScope.of(context);
    setState(() { _busy = true; _setMsg(null); });
    try {
      final d = await sv.api.post('/auth/login', <String, dynamic>{
        'firm': ?firm,
        'phone': phone, 'secret': secret, 'client': 'mobile',
        'install_id': sv.session.installId, 'device_label': 'Android',
      });
      final rawUser = d['user'];
      final token = d['token'];
      if (rawUser is! Map || token is! String) throw const FormatException('login response');
      final user = rawUser.cast<String, dynamic>();
      await sv.session.save(token, user, ((user['firm'] as Map?)?['slug'] as String?) ?? firm ?? '');
      sv.lang.value = (user['lang'] as String?) ?? 'hi';
      await sv.updates.applyLoginResponse(d['mobile_update']); // first update check uses the login response (v0.7.3)
      sv.authChanged.changed();
    } on ApiError catch (e) {
      if (!mounted) return;
      setState(() {
        _firms = const [];
        if (e.code == 'choose_firm') {
          _firms = ((e.extra['firms'] as List?) ?? const []).whereType<Map>().map((f) => f.cast<String, dynamic>()).toList();
          _setMsg(null);
        } else if (e.status == 422 && e.code == 'missing_field' && e.extra['field'] == 'firm') {
          // Older server that still needs the firm code: ask the person instead of guessing a firm.
          _needFirmCode = true;
          _setMsg('इस सर्वर पर फर्म कोड ज़रूरी है। फर्म कोड भरकर फिर लॉगिन दबाएँ।', info: true);
        } else {
          _setMsg(_apiErrorText(sv, e));
        }
      });
      if (_msg != null) _showLoginError(_msg!);
    } on OfflineError catch (e) {
      if (mounted) {
        setState(() => _setMsg(_connectionError(e)));
        _showLoginError(_msg!);
      }
    } on SessionStoreError {
      if (mounted) {
        setState(() => _setMsg('लॉगिन सही था, पर फ़ोन में सुरक्षित सेव नहीं हो पाया। ऐप बंद करके फिर खोलें; फिर भी न हो तो फ़ोन की स्टोरेज/स्क्रीन-लॉक जाँचें। (कोड: secure_storage)'));
        _showLoginError(_msg!);
      }
    } catch (_) {
      if (mounted) {
        setState(() => _setMsg('लॉगिन पूरा नहीं हो सका (सर्वर का जवाब समझ नहीं आया)। नीचे सर्वर कनेक्शन जाँचें दबाएँ।'));
        _showLoginError(_msg!);
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  /// Specific, actionable Hindi text for each server outcome. Never includes the PIN/password or token.
  String _apiErrorText(Services sv, ApiError e) {
    final hi = sv.lang.value == 'hi';
    switch (e.code) {
      case 'device_change_pending':
        final id = (e.extra['request_id'] as String?) ?? '';
        final ref = id.length >= 8 ? ' (अनुरोध: ${id.substring(0, 8)})' : '';
        return '${sv.s.t('devicePending')} एडमिन lightvala.com पर “फ़ोन मंज़ूरी / Devices” में यह अनुरोध मंज़ूर करें, फिर यहीं दोबारा लॉगिन करें।$ref';
      case 'login_failed':
        return '${e.message(sv.lang.value)} (कोड: login_failed)';
      case 'account_locked':
      case 'rate_limited':
      case 'firm_suspended':
      case 'subscription_expired':
        return '${e.message(sv.lang.value)} (कोड: ${e.code})';
      case 'bad_response':
        return 'सर्वर से गलत जवाब आया (HTTP ${e.status})। इंटरनेट/वाई-फ़ाई का लॉगिन पेज या फ़ायरवॉल तो नहीं? नीचे सर्वर कनेक्शन जाँचें।';
      default:
        if (e.status >= 500) return 'सर्वर में दिक्कत है (HTTP ${e.status})। थोड़ी देर बाद फिर करें। (कोड: ${e.code})';
        return '${hi ? e.messageHi : e.messageEn} (कोड: ${e.code})';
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
    _firmCode.dispose();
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

  void _resetChoices() {
    if (_firms.isNotEmpty) setState(() => _firms = const []);
  }

  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    final s = sv.s;
    final hi = sv.lang.value == 'hi';
    return Scaffold(
      body: SafeArea(child: ListView(padding: const EdgeInsets.all(20), children: [
        const SizedBox(height: 16),
        Row(children: [
          Container(width: 52, height: 52, decoration: BoxDecoration(color: green, borderRadius: BorderRadius.circular(14)), alignment: Alignment.center,
              child: const Text('L', style: TextStyle(color: Colors.white, fontSize: 28, fontWeight: FontWeight.w900))),
          const SizedBox(width: 12),
          Expanded(child: Text(s.t('appName'), style: const TextStyle(fontSize: 30, fontWeight: FontWeight.w800))),
        ]),
        if (sv.session.storageWasReset)
          const Padding(padding: EdgeInsets.only(top: 12), child: Text('फ़ोन की सुरक्षित स्टोरेज रीसेट हुई — कृपया फिर से लॉगिन करें।', key: Key('storageResetMsg'), style: TextStyle(fontSize: 15))),
        const SizedBox(height: 24),
        TextField(controller: _phone, decoration: InputDecoration(labelText: s.t('phone'), hintText: '98765 43210'), keyboardType: TextInputType.phone, key: const Key('phone'),
            autofillHints: const [AutofillHints.telephoneNumber], textInputAction: TextInputAction.next, readOnly: _busy, style: const TextStyle(fontSize: 20),
            onChanged: (_) => _resetChoices()),
        const SizedBox(height: 8),
        TextField(controller: _pin, readOnly: _busy, onChanged: (_) => _resetChoices(), obscureText: !_show, autocorrect: false, enableSuggestions: false,
            keyboardType: TextInputType.visiblePassword, key: const Key('pin'), style: const TextStyle(fontSize: 20),
            autofillHints: const [AutofillHints.password], textInputAction: _needFirmCode ? TextInputAction.next : TextInputAction.done,
            decoration: InputDecoration(labelText: s.t('pin'), suffixIcon: IconButton(key: const Key('showPin'), tooltip: s.t(_show ? 'hide' : 'show'),
                icon: Icon(_show ? Icons.visibility_off : Icons.visibility), onPressed: () => setState(() => _show = !_show))),
            onSubmitted: (_) { if (!_needFirmCode) _login(); }),
        if (_needFirmCode) ...[
          const SizedBox(height: 8),
          TextField(controller: _firmCode, key: const Key('firmCode'), readOnly: _busy, autocorrect: false, enableSuggestions: false, style: const TextStyle(fontSize: 20),
              decoration: InputDecoration(labelText: s.t('firm')), onSubmitted: (_) => _login()),
        ],
        const SizedBox(height: 20),
        SizedBox(height: 56, child: FilledButton(
          onPressed: _busy ? null : () => _login(),
          key: const Key('loginBtn'),
          child: _busy
              ? const Row(mainAxisAlignment: MainAxisAlignment.center, mainAxisSize: MainAxisSize.min, children: [
                  SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white)),
                  SizedBox(width: 12),
                  Text('लॉगिन जाँच रहे हैं…'),
                ])
              : Text(s.t('login'), style: const TextStyle(fontSize: 19)),
        )),
        // The result sits directly under the button so it is visible above the keyboard (not at the page bottom).
        if (_msg != null)
          Semantics(liveRegion: true, child: Container(
            margin: const EdgeInsets.only(top: 14),
            padding: const EdgeInsets.all(12),
            decoration: BoxDecoration(color: _msgIsInfo ? const Color(0xFFFFF7E0) : const Color(0xFFFDECEC), borderRadius: BorderRadius.circular(10)),
            child: Text(_msg!, key: const Key('loginMsg'), style: TextStyle(color: _msgIsInfo ? Colors.black87 : const Color(0xFFB00020), fontSize: 17)),
          )),
        if (_firms.isNotEmpty) ...[
          Padding(padding: const EdgeInsets.only(top: 18, bottom: 6), child: Text(s.t('chooseFirm'), key: const Key('chooseFirmMsg'), style: const TextStyle(fontSize: 17))),
          for (final f in _firms)
            Padding(padding: const EdgeInsets.only(top: 8), child: SizedBox(height: 52, child: OutlinedButton(key: Key('firm_${f['slug']}'), onPressed: _busy ? null : () => _login(f['slug'] as String?),
                child: Text(((hi ? f['name_hi'] : f['name_en']) ?? f['slug']).toString(), style: const TextStyle(fontSize: 18))))),
        ],
        const SizedBox(height: 16),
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
      ])),
    );
  }
}

/// Forced first change (Admin-set PIN/password) and voluntary change.
/// v0.7.0: busy state (no double submit), visible rules, a way out (log out) and safe error text.
class ChangeSecretScreen extends StatefulWidget {
  const ChangeSecretScreen({super.key});
  @override
  State<ChangeSecretScreen> createState() => _ChangeSecretScreenState();
}

class _ChangeSecretScreenState extends State<ChangeSecretScreen> {
  final _cur = TextEditingController();
  final _new = TextEditingController();
  final _again = TextEditingController();
  String? _msg;
  bool _busy = false;

  @override
  void dispose() {
    _cur.dispose();
    _new.dispose();
    _again.dispose();
    super.dispose();
  }

  Future<void> _save() async {
    if (_busy) return;
    final sv = AppScope.of(context);
    final labour = sv.session.isLabour;
    final cur = canonicalSecret(_cur.text);
    final nw = canonicalSecret(_new.text);
    String? problem;
    if (cur.isEmpty || nw.isEmpty) {
      problem = 'पुराना और नया दोनों भरें।';
    } else if (nw != canonicalSecret(_again.text)) {
      problem = 'नया दोबारा एक जैसा नहीं लिखा।';
    } else if (nw == cur) {
      problem = 'नया पुराने से अलग रखें।';
    } else if (labour && !RegExp(r'^\d{6,8}$').hasMatch(nw)) {
      problem = 'PIN 6 से 8 अंकों का होना चाहिए।';
    }
    if (problem != null) { setState(() => _msg = problem); return; }
    setState(() { _busy = true; _msg = null; });
    try {
      await sv.api.post('/auth/secret/change', {'current': cur, 'new': nw});
      final me = await sv.api.get('/me');
      await sv.session.updateUser((me['user'] as Map).cast<String, dynamic>());
      sv.authChanged.changed();
    } catch (e) {
      if (mounted) setState(() => _msg = e is ApiError ? '${e.message(sv.lang.value)} (कोड: ${e.code})' : errText(context, e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _logout() async {
    final sv = AppScope.of(context);
    try { await sv.api.post('/auth/logout', {}); } catch (_) {}
    await sv.session.clear();
    sv.authChanged.changed();
  }

  @override
  Widget build(BuildContext context) {
    final sv = AppScope.of(context);
    final s = sv.s;
    final labour = sv.session.isLabour;
    final kb = labour ? TextInputType.number : TextInputType.visiblePassword;
    return Scaffold(
      appBar: AppBar(title: Text(s.t('changePin')), actions: [
        TextButton(key: const Key('changeSecretLogout'), onPressed: _busy ? null : _logout, child: Text(s.t('logout'))),
      ]),
      body: ListView(padding: const EdgeInsets.all(20), children: [
        Text(labour ? 'नया PIN 6 से 8 अंकों का रखें (जैसे जन्मतिथि न रखें)।' : 'नया पासवर्ड कम से कम 10 अक्षर का, अक्षर और अंक दोनों के साथ।', style: const TextStyle(fontSize: 16)),
        const SizedBox(height: 8),
        TextField(controller: _cur, key: const Key('curSecret'), obscureText: true, keyboardType: kb, readOnly: _busy, decoration: InputDecoration(labelText: s.t('current'))),
        TextField(controller: _new, key: const Key('newSecret'), obscureText: true, keyboardType: kb, readOnly: _busy, decoration: InputDecoration(labelText: s.t('newSecret'))),
        TextField(controller: _again, key: const Key('newSecretAgain'), obscureText: true, keyboardType: kb, readOnly: _busy, decoration: const InputDecoration(labelText: 'नया दोबारा')),
        const SizedBox(height: 16),
        SizedBox(height: 52, child: FilledButton(key: const Key('saveSecret'), onPressed: _busy ? null : _save,
            child: _busy ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white)) : Text(s.t('save')))),
        if (_msg != null) Padding(padding: const EdgeInsets.only(top: 12), child: Text(_msg!, key: const Key('changeSecretMsg'), style: const TextStyle(color: Color(0xFFB00020), fontSize: 16))),
      ]),
    );
  }
}

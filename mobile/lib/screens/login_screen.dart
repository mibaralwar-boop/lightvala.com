import 'package:flutter/material.dart';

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
  /// Only when the same mobile + PIN/password opens accounts in several firms (server: 409 choose_firm).
  List<Map<String, dynamic>> _firms = const [];

  /// One login for everybody: mobile + PIN/password. Firm, role and permissions come from the account (lightvala.com).
  Future<void> _login([String? firm]) async {
    final sv = AppScope.of(context);
    setState(() { _busy = true; _msg = null; });
    try {
      final d = await sv.api.post('/auth/login', {
        'firm': ?firm,
        'phone': _phone.text.trim(), 'secret': _pin.text, 'client': 'mobile',
        'install_id': sv.session.installId, 'device_label': 'Android',
      });
      final user = (d['user'] as Map).cast<String, dynamic>();
      await sv.session.save(d['token'] as String, user, ((user['firm'] as Map?)?['slug'] as String?) ?? firm ?? '');
      sv.lang.value = (user['lang'] as String?) ?? 'hi';
      sv.authChanged.changed();
    } on ApiError catch (e) {
      setState(() {
        if (e.code == 'choose_firm') {
          _firms = ((e.extra['firms'] as List?) ?? const []).map((f) => (f as Map).cast<String, dynamic>()).toList();
          _msg = null;
        } else {
          _firms = const [];
          _msg = e.code == 'device_change_pending' ? sv.s.t('devicePending') : e.message(sv.lang.value);
        }
      });
    } catch (e) {
      setState(() => _msg = errText(context, e));
    } finally {
      if (mounted) setState(() => _busy = false);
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
          Text(s.t('appName'), style: const TextStyle(fontSize: 30, fontWeight: FontWeight.w800)),
        ]),
        const SizedBox(height: 28),
        TextField(controller: _phone, decoration: InputDecoration(labelText: s.t('phone')), keyboardType: TextInputType.phone, key: const Key('phone'),
            onChanged: (_) { if (_firms.isNotEmpty) setState(() => _firms = const []); }),
        TextField(controller: _pin, obscureText: !_show, autocorrect: false, enableSuggestions: false, keyboardType: TextInputType.visiblePassword, key: const Key('pin'),
            decoration: InputDecoration(labelText: s.t('pin'), suffixIcon: IconButton(key: const Key('showPin'), tooltip: s.t(_show ? 'hide' : 'show'),
                icon: Icon(_show ? Icons.visibility_off : Icons.visibility), onPressed: () => setState(() => _show = !_show))),
            onSubmitted: (_) => _login()),
        const SizedBox(height: 20),
        FilledButton(onPressed: _busy ? null : () => _login(), key: const Key('loginBtn'), child: Text(s.t('login'))),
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

import 'dart:convert';
import 'package:flutter/material.dart';
import '../core/app_scope.dart';
import '../core/api.dart';
import '../core/ids.dart';
import '../core/money.dart';

class StaffCreateScreen extends StatefulWidget {
  const StaffCreateScreen({super.key});
  @override
  State<StaffCreateScreen> createState() => _StaffCreateScreenState();
}

class _StaffCreateScreenState extends State<StaffCreateScreen> {
  final _name = TextEditingController(), _phone = TextEditingController(), _rate = TextEditingController(), _secret = TextEditingController();
  String _phoneType = 'NONE', _role = 'LABOUR';
  bool _login = false, _busy = false, _driver = false;
  String? _error, _lastBody, _key;
  @override
  void dispose() { _name.dispose(); _phone.dispose(); _rate.dispose(); _secret.dispose(); super.dispose(); }
  @override
  Widget build(BuildContext context) {
    if (AppScope.of(context).session.role != 'ADMIN') return const Scaffold(body: Center(child: Text('अनुमति नहीं है।')));
    return Scaffold(appBar: AppBar(title: const Text('कर्मचारी जोड़ें')), body: ListView(padding: const EdgeInsets.all(16), children: [
      TextField(key: const Key('staffName'), controller: _name, readOnly: _busy, decoration: const InputDecoration(labelText: 'नाम *')),
      DropdownButtonFormField<String>(initialValue: _phoneType, decoration: const InputDecoration(labelText: 'फ़ोन'), items: const [DropdownMenuItem(value: 'NONE', child: Text('फ़ोन नहीं')), DropdownMenuItem(value: 'FEATURE', child: Text('साधारण फ़ोन')), DropdownMenuItem(value: 'SMARTPHONE', child: Text('स्मार्टफ़ोन'))], onChanged: _busy ? null : (v) => setState(() { _phoneType = v!; if (v == 'NONE') _login = false; })),
      if (_phoneType != 'NONE') TextField(controller: _phone, keyboardType: TextInputType.phone, readOnly: _busy, decoration: const InputDecoration(labelText: 'मोबाइल नंबर')),
      TextField(key: const Key('staffRate'), controller: _rate, readOnly: _busy, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: const InputDecoration(labelText: 'प्रति शिफ्ट मजदूरी ₹ (वैकल्पिक)', helperText: 'दिन और रात की अलग हाज़िरी; एक ही प्रति शिफ्ट दर।')),
      SwitchListTile(title: const Text('ऐप / वेबसाइट लॉगिन बनाएँ'), value: _login, onChanged: _busy || _phoneType == 'NONE' ? null : (v) => setState(() => _login = v)),
      if (_login) ...[
        DropdownButtonFormField<String>(initialValue: _role, decoration: const InputDecoration(labelText: 'लॉगिन अनुमति'), items: const [DropdownMenuItem(value: 'LABOUR', child: Text('लेबर')), DropdownMenuItem(value: 'MANAGER', child: Text('मैनेजर (सीमित)')), DropdownMenuItem(value: 'ADMIN', child: Text('Admin (पूरी फर्म)'))], onChanged: _busy ? null : (v) => setState(() => _role = v!)),
        if (_role == 'MANAGER') SwitchListTile(title: const Text('केवल ड्राइवर की अनुमति'), subtitle: const Text('Driver एक सीमित Manager टेम्पलेट है।'), value: _driver, onChanged: _busy ? null : (v) => setState(() => _driver = v)),
        TextField(controller: _secret, obscureText: true, autocorrect: false, enableSuggestions: false, readOnly: _busy, decoration: const InputDecoration(labelText: 'अस्थायी PIN / पासवर्ड', helperText: 'पहले लॉगिन पर बदलना ज़रूरी होगा।')),
      ],
      if (_error != null) Text(_error!, style: const TextStyle(color: Colors.red)),
      const SizedBox(height: 20),
      FilledButton(key: const Key('saveStaff'), onPressed: _busy ? null : _save, child: Text(_busy ? 'सेव कर रहे हैं…' : 'जाँचकर सेव करें')),
    ]));
  }

  Future<void> _save() async {
    final sv = AppScope.of(context);
    final rate = _rate.text.trim().isEmpty ? null : rupeesToPaise(_rate.text);
    final phone = _phone.text.replaceAll(RegExp(r'[\s()\-]'), '').replaceFirst(RegExp(r'^\+91'), '');
    if (_name.text.trim().isEmpty || (_rate.text.trim().isNotEmpty && (rate == null || rate < 100)) || (_phoneType != 'NONE' && !RegExp(r'^[6-9]\d{9}$').hasMatch(phone)) || (_login && _secret.text.isEmpty)) {
      setState(() => _error = 'नाम, मोबाइल और मजदूरी / PIN जाँचें।'); return;
    }
    final body = <String, dynamic>{'name_hi': _name.text.trim(), 'phone_type': _phoneType, if (_phoneType != 'NONE') 'phone': phone, 'rate_paise': ?rate, 'login': {'enabled': _login, if (_login) 'role': _role, if (_login) 'secret': _secret.text, if (_login && _role == 'MANAGER' && _driver) 'template': 'driver'}};
    final ok = await showDialog<bool>(context: context, builder: (c) => AlertDialog(title: const Text('कर्मचारी सेव करें?'), content: Text('${_name.text.trim()}${rate == null ? '' : '\n${inr(rate)} प्रति शिफ्ट'}\n${_login ? _role : 'बिना लॉगिन'}'), actions: [TextButton(onPressed: () => Navigator.pop(c, false), child: const Text('रद्द करें')), FilledButton(onPressed: () => Navigator.pop(c, true), child: const Text('पुष्टि करें'))]));
    if (ok != true || !mounted) return;
    final encoded = jsonEncode(body);
    if (_lastBody != encoded) { _key = 'staff-${randomId(12)}'; _lastBody = encoded; }
    setState(() { _busy = true; _error = null; });
    try {
      final d = await sv.api.post('/staff/onboard', body, idempotencyKey: _key);
      if (!mounted) return;
      if (d['needs_decision'] == true) {
        setState(() => _error = 'इस नाम/नंबर का कर्मचारी पहले से है। कर्मचारी सूची में उसकी प्रोफ़ाइल जाँचें।');
      } else if (d['worker'] is Map) { Navigator.pop(context, true); }
      else { setState(() => _error = 'सर्वर से कर्मचारी की पुष्टि नहीं मिली। फिर जाँचें।'); }
    } catch (e) { if (mounted) setState(() => _error = e is Exception ? _failure(e) : 'सेव नहीं हुआ।'); }
    finally { if (mounted) setState(() => _busy = false); }
  }

  String _failure(Object e) {
    // This form creates login credentials; it is never silently queued offline.
    if (e is ApiError) return '${e.message(AppScope.of(context).lang.value)} (${e.code})';
    return 'कर्मचारी सेव होने की पुष्टि नहीं हुई। नेटवर्क जाँचें और फिर कोशिश करें।';
  }
}

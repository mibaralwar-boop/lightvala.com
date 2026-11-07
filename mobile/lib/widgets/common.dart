import 'package:flutter/material.dart';

import '../core/api.dart';
import '../core/app_scope.dart';

const green = Color(0xFF0F967D);
const greenDark = Color(0xFF087C67);
const ink = Color(0xFF173244);
const orange = Color(0xFFBB7526);
const purple = Color(0xFF6657AD);
const bg = Color(0xFFF4F7F8);

ThemeData lighthouseTheme() => ThemeData(
      colorScheme: ColorScheme.fromSeed(seedColor: green, primary: green, surface: Colors.white),
      scaffoldBackgroundColor: bg,
      fontFamily: 'sans-serif',
      textTheme: const TextTheme(bodyLarge: TextStyle(fontSize: 18, color: ink), bodyMedium: TextStyle(fontSize: 16, color: ink)),
      useMaterial3: true,
      filledButtonTheme: FilledButtonThemeData(style: FilledButton.styleFrom(minimumSize: const Size(64, 56), textStyle: const TextStyle(fontSize: 18, fontWeight: FontWeight.w700))),
    );

/// Large, icon-first action tile for low-literacy use (min 88 dp tall, label + icon + spoken hint).
class BigAction extends StatelessWidget {
  const BigAction({super.key, required this.icon, required this.label, required this.onTap, this.color = green, this.big = false, this.semantics});
  final IconData icon;
  final String label;
  final VoidCallback onTap;
  final Color color;
  final bool big;
  final String? semantics;
  @override
  Widget build(BuildContext context) => Semantics(
        button: true,
        label: semantics ?? label,
        child: Material(
          color: color,
          borderRadius: BorderRadius.circular(22),
          child: InkWell(
            borderRadius: BorderRadius.circular(22),
            onTap: onTap,
            child: Container(
              constraints: BoxConstraints(minHeight: big ? 120 : 96),
              padding: const EdgeInsets.all(16),
              child: Row(children: [
                Icon(icon, color: Colors.white, size: big ? 52 : 40),
                const SizedBox(width: 16),
                Expanded(child: Text(label, style: TextStyle(color: Colors.white, fontSize: big ? 26 : 21, fontWeight: FontWeight.w800))),
              ]),
            ),
          ),
        ),
      );
}

void toast(BuildContext context, String msg) => ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(msg, style: const TextStyle(fontSize: 17))));

String errText(BuildContext context, Object e) {
  final s = AppScope.of(context).s;
  if (e is ApiError) return e.message(s.lang);
  if (e is OfflineError) return s.t('queued');
  return s.t('error');
}

/// Loads a server resource and shows loading / error+retry states.
class Loader<T> extends StatefulWidget {
  const Loader({super.key, required this.load, required this.builder});
  final Future<T> Function() load;
  final Widget Function(BuildContext, T, VoidCallback reload) builder;
  @override
  State<Loader<T>> createState() => _LoaderState<T>();
}

class _LoaderState<T> extends State<Loader<T>> {
  late Future<T> _f = widget.load();
  void _reload() => setState(() { _f = widget.load(); });
  @override
  Widget build(BuildContext context) => FutureBuilder<T>(
        future: _f,
        builder: (c, snap) {
          if (snap.connectionState != ConnectionState.done) return const Center(child: CircularProgressIndicator());
          if (snap.hasError) {
            return Center(child: Padding(padding: const EdgeInsets.all(24), child: Column(mainAxisSize: MainAxisSize.min, children: [
              Text(errText(c, snap.error!), textAlign: TextAlign.center),
              const SizedBox(height: 12),
              FilledButton(onPressed: _reload, child: Text(AppScope.of(c).s.t('retry'))),
            ])));
          }
          return widget.builder(c, snap.data as T, _reload);
        },
      );
}

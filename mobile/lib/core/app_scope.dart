import 'package:flutter/widgets.dart';

import '../services/duty_tracker.dart';
import '../services/voice.dart';
import 'api.dart';
import 'outbox.dart';
import 'session.dart';
import 'strings.dart';

/// Everything the screens need, injected once (tests inject fakes).
class Services {
  Services({required this.session, required this.api, required this.outbox, required this.tracker, required this.voice, this.photoPicker});
  final Session session;
  final ApiClient api;
  final Outbox outbox;
  final DutyTracker tracker;
  final Voice voice;
  final Future<String?> Function()? photoPicker; // returns a local file path
  final lang = ValueNotifier<String>('hi');
  final authChanged = AuthEvents();
  S get s => S(lang.value);
}

/// Fired on login / logout / revoked device so the role router rebuilds.
class AuthEvents extends ChangeNotifier {
  void changed() => notifyListeners();
}

class AppScope extends InheritedWidget {
  const AppScope({super.key, required this.services, required super.child});
  final Services services;
  static Services of(BuildContext c) => c.dependOnInheritedWidgetOfExactType<AppScope>()!.services;
  @override
  bool updateShouldNotify(AppScope old) => old.services != services;
}

import 'package:flutter_tts/flutter_tts.dart';
import 'package:speech_to_text/speech_to_text.dart';

/// On-device Hindi speech: speech_to_text (Android recogniser, hi-IN) + spoken replies (TTS).
/// Audio is not uploaded by this path; only the transcript goes to POST /voice/reports.
abstract class Voice {
  Future<bool> init();
  Future<String?> listen({Duration max});
  Future<void> say(String text);
  Future<void> stop();
}

class DeviceVoice implements Voice {
  final _stt = SpeechToText();
  final _tts = FlutterTts();
  bool _ready = false;

  @override
  Future<bool> init() async {
    _ready = await _stt.initialize(onError: (_) {}, onStatus: (_) {});
    await _tts.setLanguage('hi-IN');
    await _tts.setSpeechRate(0.45);
    return _ready;
  }

  @override
  Future<String?> listen({Duration max = const Duration(seconds: 12)}) async {
    if (!_ready && !await init()) return null;
    String? finalText;
    await _stt.listen(
      listenOptions: SpeechListenOptions(localeId: 'hi_IN', listenFor: max, pauseFor: const Duration(seconds: 3), partialResults: false, cancelOnError: true),
      onResult: (r) { if (r.finalResult) finalText = r.recognizedWords; },
    );
    final until = DateTime.now().add(max + const Duration(seconds: 2));
    while (_stt.isListening && DateTime.now().isBefore(until)) {
      await Future<void>.delayed(const Duration(milliseconds: 200));
    }
    await _stt.stop();
    final t = finalText?.trim();
    return (t == null || t.isEmpty) ? null : t;
  }

  @override
  Future<void> say(String text) async { if (text.isNotEmpty) await _tts.speak(text); }
  @override
  Future<void> stop() async { await _stt.stop(); await _tts.stop(); }
}

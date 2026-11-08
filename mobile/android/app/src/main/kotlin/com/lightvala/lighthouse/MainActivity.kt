package com.lightvala.lighthouse

import android.content.Intent
import android.net.Uri
import android.os.Build
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel

/**
 * v0.7.3: tiny dependency-free channel for the Admin-managed update policy.
 *  - buildNumber: the installed versionCode (monotonic, from pubspec "x.y.z+BUILD").
 *  - openTrustedUrl: opens ONLY https://lightvala.com/... or https://play.google.com/... in the system browser /
 *    Play Store. The app never downloads or loads code itself.
 */
class MainActivity : FlutterActivity() {
    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "lightvala/app_info").setMethodCallHandler { call, result ->
            when (call.method) {
                "buildNumber" -> {
                    try {
                        val info = packageManager.getPackageInfo(packageName, 0)
                        val code: Long = if (Build.VERSION.SDK_INT >= 28) info.longVersionCode else {
                            @Suppress("DEPRECATION")
                            info.versionCode.toLong()
                        }
                        result.success(code)
                    } catch (e: Exception) {
                        result.error("unavailable", e.javaClass.simpleName, null)
                    }
                }
                "openTrustedUrl" -> {
                    val uri = Uri.parse(call.argument<String>("url") ?: "")
                    val host = (uri.host ?: "").lowercase()
                    val trusted = uri.scheme == "https" && (host == "lightvala.com" || host == "play.google.com") &&
                        uri.userInfo == null && uri.port == -1
                    if (!trusted) {
                        result.success(false)
                    } else {
                        try {
                            startActivity(Intent(Intent.ACTION_VIEW, uri))
                            result.success(true)
                        } catch (e: Exception) {
                            result.success(false)
                        }
                    }
                }
                else -> result.notImplemented()
            }
        }
    }
}

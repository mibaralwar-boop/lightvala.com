import java.util.Properties
import java.io.FileInputStream

plugins {
    id("com.android.application")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
}

// Release signing: android/key.properties (NOT committed; see mobile/README_BUILD.md). Never commit the keystore.
// Explicit internal-test switch supplied only by the Android CI job. It does not affect release builds.
// The production-connected internal debug APK uses its own package ID (v0.7.0: ".v070test") so it installs next to
// older CI test builds, which were signed with different throw-away debug keys, without a signature conflict.
val liveInternalTest = providers.gradleProperty("lightvalaInternal").orNull == "true"
val keystoreProperties = Properties()
val keystorePropertiesFile = rootProject.file("key.properties")
if (keystorePropertiesFile.exists()) keystoreProperties.load(FileInputStream(keystorePropertiesFile))

android {
    namespace = "com.lightvala.lighthouse"
    compileSdk = flutter.compileSdkVersion
    ndkVersion = flutter.ndkVersion

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    defaultConfig {
        applicationId = "com.lightvala.lighthouse"
        // flutter_secure_storage (Android Keystore) needs API 23+
        minSdk = maxOf(23, flutter.minSdkVersion)
        targetSdk = flutter.targetSdkVersion
        versionCode = flutter.versionCode
        versionName = flutter.versionName
    }

    signingConfigs {
        create("release") {
            if (keystorePropertiesFile.exists()) {
                keyAlias = keystoreProperties["keyAlias"] as String
                keyPassword = keystoreProperties["keyPassword"] as String
                storeFile = file(keystoreProperties["storeFile"] as String)
                storePassword = keystoreProperties["storePassword"] as String
            }
        }
    }

    buildTypes {
        getByName("debug") {
            if (liveInternalTest) {
                applicationIdSuffix = ".v070test"
                manifestPlaceholders["lightvalaLabel"] = "लाइटहाउस (लाइव टेस्ट 0.7)"
            } else {
                manifestPlaceholders["lightvalaLabel"] = "लाइटहाउस"
            }
        }
        release {
            manifestPlaceholders["lightvalaLabel"] = "लाइटहाउस"
            // A release build without key.properties fails instead of silently using the debug key.
            signingConfig = if (keystorePropertiesFile.exists()) signingConfigs.getByName("release") else null
            isMinifyEnabled = false
            isShrinkResources = false // must match minify (AGP refuses shrinkResources without code shrinking)
        }
    }
}

// No silent unsigned or debug-signed release: release APK/AAB tasks stop here unless android/key.properties exists.
tasks.configureEach {
    if (name.contains("Release") && (name.startsWith("assemble") || name.startsWith("bundle") || name.startsWith("package"))) {
        doFirst {
            if (!keystorePropertiesFile.exists()) {
                throw GradleException("Release signing missing: create android/key.properties (see mobile/README_BUILD.md D2). Refusing to build an unsigned/debug-signed release.")
            }
        }
    }
}

kotlin {
    compilerOptions {
        jvmTarget = org.jetbrains.kotlin.gradle.dsl.JvmTarget.JVM_17
    }
}

flutter {
    source = "../.."
}

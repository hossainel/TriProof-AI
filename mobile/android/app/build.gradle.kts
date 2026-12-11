plugins {
    id("com.android.application")
    id("kotlin-android")
    id("dev.flutter.flutter-gradle-plugin")
}

android {
    namespace = "com.triproof.scanner"
    compileSdk = 37
    ndkVersion = flutter.ndkVersion

    compileOptions {
        // Required for flutter_local_notifications & modern Android plugins
        isCoreLibraryDesugaringEnabled = true
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    defaultConfig {
        applicationId = "com.triproof.scanner"
        // Minimum API 23 required by flutter_secure_storage v10+ Keystore ciphers and ML Kit
        minSdk = maxOf(23, flutter.minSdkVersion)
        targetSdk = flutter.targetSdkVersion
        versionCode = flutter.versionCode
        versionName = flutter.versionName
        manifestPlaceholders["appLabel"] = "TriProof Customer"
    }

    flavorDimensions += "product"
    productFlavors {
        create("customer") {
            dimension = "product"
            applicationId = "com.triproof.customer"
            manifestPlaceholders["appLabel"] = "TriProof Customer"
        }
        create("factory") {
            dimension = "product"
            applicationId = "com.triproof.factory"
            manifestPlaceholders["appLabel"] = "TriProof Factory"
        }
    }

    buildTypes {
        release {
            isMinifyEnabled = true
            isShrinkResources = true
            proguardFiles(
                getDefaultProguardFile("proguard-android-optimize.txt"),
                "proguard-rules.pro"
            )
            signingConfig = signingConfigs.getByName("debug")
        }
    }
}

kotlin {
    compilerOptions {
        jvmTarget = org.jetbrains.kotlin.gradle.dsl.JvmTarget.JVM_17
    }
}

dependencies {
    coreLibraryDesugaring("com.android.tools:desugar_jdk_libs:2.1.4")
}

flutter {
    source = "../.."
}

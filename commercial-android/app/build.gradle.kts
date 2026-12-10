import java.util.Properties

plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
}

// Clé de signature de production SYDRACI (propre à cette application) : hors du dépôt git.
// Chemin modifiable avec la variable d'environnement SYDRACI_KEYSTORE_PROPERTIES.
val fichierCle = file(
    System.getenv("SYDRACI_KEYSTORE_PROPERTIES")
        ?: "C:/Users/MAI/Documents/MesProjets/cles-android/sydraci-keystore.properties"
)
val proprietesCle = Properties().apply { if (fichierCle.exists()) fichierCle.inputStream().use { load(it) } }

android {
    namespace = "ml.mconsulting.sydraci"
    compileSdk = 34

    defaultConfig {
        applicationId = "ml.mconsulting.sydraci"
        minSdk = 23
        targetSdk = 34
        versionCode = 6
        versionName = "1.3.2"
    }

    signingConfigs {
        if (fichierCle.exists()) {
            create("production") {
                storeFile = file(proprietesCle.getProperty("storeFile"))
                storePassword = proprietesCle.getProperty("storePassword")
                keyAlias = proprietesCle.getProperty("keyAlias")
                keyPassword = proprietesCle.getProperty("keyPassword")
            }
        }
    }

    buildTypes {
        release {
            isMinifyEnabled = false
            signingConfig = signingConfigs.findByName("production")
        }
    }
    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }
    kotlinOptions {
        jvmTarget = "17"
    }
}

// Aucune dépendance : uniquement le SDK Android (org.json, HttpURLConnection, JobScheduler…).
dependencies {
}

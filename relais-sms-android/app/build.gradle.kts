import java.util.Properties

plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
}

// Clé de signature de production : hors du dépôt git. Chemin du fichier de propriétés modifiable
// avec la variable d'environnement RELAIS_SMS_KEYSTORE_PROPERTIES.
val fichierCle = file(
    System.getenv("RELAIS_SMS_KEYSTORE_PROPERTIES")
        ?: "C:/Users/MAI/Documents/MesProjets/cles-android/keystore.properties"
)
val proprietesCle = Properties().apply { if (fichierCle.exists()) fichierCle.inputStream().use { load(it) } }

android {
    namespace = "ml.mconsulting.smsrelais"
    compileSdk = 34

    defaultConfig {
        applicationId = "ml.mconsulting.smsrelais"
        minSdk = 23
        targetSdk = 34
        versionCode = 7
        versionName = "1.6"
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
            // Sans le fichier de la clé, l'APK de production est produit non signé (non installable)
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

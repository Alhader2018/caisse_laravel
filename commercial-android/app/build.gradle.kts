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
        versionCode = 8
        versionName = "1.5.0"
    }

    // BuildConfig.VERSION_CODE / VERSION_NAME : comparés à la version publiée dans la caisse (menu « Mise à jour »)
    buildFeatures {
        buildConfig = true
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

// Aucune dépendance : uniquement le SDK Android (org.json, HttpURLConnection, JobScheduler, PackageInstaller…).
dependencies {
}

// ./gradlew publierCaisse : compile l'APK signé et le publie dans la caisse avec son numéro de version.
// Les téléphones le voient dans le menu « Mise à jour » (GET /api/commercial/version) après le déploiement de la caisse.
// Notes de version facultatives : ./gradlew publierCaisse -Pnotes="Menu latéral, reporting Orange"
tasks.register("publierCaisse") {
    dependsOn("assembleRelease")
    doLast {
        val apk = layout.buildDirectory.file("outputs/apk/release/app-release.apk").get().asFile
        check(apk.exists()) { "APK signé introuvable ($apk) : vérifiez la clé de signature SYDRACI." }
        val dossier = rootProject.file("../public/telechargements")
        apk.copyTo(File(dossier, "SydraciCommercial.apk"), overwrite = true)
        val notes = (project.findProperty("notes") as String? ?: "").replace("\\", "\\\\").replace("\"", "\\\"")
        File(dossier, "SydraciCommercial.json").writeText(
            "{\n    \"version_code\": ${android.defaultConfig.versionCode},\n" +
                "    \"version_name\": \"${android.defaultConfig.versionName}\",\n" +
                "    \"notes\": \"$notes\"\n}\n"
        )
        println("Publié : version ${android.defaultConfig.versionName} (${android.defaultConfig.versionCode}) dans $dossier")
    }
}

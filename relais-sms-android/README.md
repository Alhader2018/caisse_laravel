# Relais SMS (Android)

Transfère automatiquement les SMS de l'opérateur Mobile Money reçus sur le téléphone de la tête de pont
vers la caisse (`POST /api/sms-relais`). L'agent de saisie les lit sur la page **SMS reçus** de la caisse.

- Kotlin, SDK Android uniquement (aucune bibliothèque), minSdk 23, targetSdk 34.
- Package : `ml.mconsulting.smsrelais`.

## Fonctionnement

1. `SmsReceiver` reçoit `SMS_RECEIVED`, recolle les SMS longs par expéditeur et ignore les expéditeurs non autorisés.
2. Chaque SMS est d'abord mis en **file d'attente locale** (SharedPreferences, JSON) : rien n'est perdu sans réseau.
3. L'envoi part aussitôt en arrière-plan (`goAsync()` + `HttpURLConnection`) :
   `POST` JSON `{expediteur, message, recu_le, appareil}` avec `Authorization: Bearer <jeton>`.
4. Si la caisse est injoignable, `RenvoiJobService` (JobScheduler) renvoie la file dès que le réseau revient,
   avec une attente progressive, même après un redémarrage du téléphone.
5. Toutes les 15 min, un **signal de vie** (`POST /api/sms-relais/ping`) indique à la caisse que le téléphone
   fonctionne, et ce qui reste en file est renvoyé. La page *SMS reçus* n'alerte que si le téléphone
   n'a plus contacté la caisse depuis 2 h (pas pendant une nuit sans SMS).
6. Les doublons sont sans risque : la caisse reconnaît un SMS déjà reçu (réponse 200 au lieu de 201).
7. **Renvoyer des SMS déjà reçus** (bouton de l’application, permission « Lire les SMS ») : relit la boîte de réception
   pour les dernières heures (1 à 24 h) ou pour **une date précise** (journée entière, de 00:00 à 23:59, choisie dans
   un calendrier) et envoie ces SMS à la caisse, qui écarte ceux déjà reçus. Utile après une panne, une réinstallation
   ou pour compléter un audit. Les SMS relus ne font jamais sortir de la file ceux qui attendent déjà (file : 3 000 SMS).

**Aucun blocage possible :**
- un SMS refusé par la caisse (erreur propre à ce SMS) passe en fin de file et les suivants partent ;
- un problème général (pas de réseau, jeton refusé 401, trop d'envois 429, mauvaise adresse 3xx/404,
  caisse indisponible 502-504) arrête le passage sans rien perdre ; on réessaie plus tard ;
- un SMS jamais accepté au bout de 7 jours est abandonné (signalé à l'écran).

Codes de réponse : 201/200 → retiré de la file ; 422/413 → retiré (données refusées) ; autres → gardé et renvoyé.

## Compilation (ligne de commande)

Outils installés en portable dans `C:\Users\MAI\android-outils` (JDK 17, SDK Android 34, Gradle 8.7).

```bash
cd relais-sms-android
export JAVA_HOME=/c/Users/MAI/android-outils/jdk-17.0.21.1+2
./gradlew assembleRelease     # APK de production signé : app/build/outputs/apk/release/app-release.apk
./gradlew assembleDebug       # APK de test (clé de débogage)
```

À chaque nouvelle version, augmenter `versionCode` (et `versionName`) dans `app/build.gradle.kts`,
sinon le téléphone refuse la mise à jour.

## Clé de signature (IMPORTANT)

L'APK de production est signé avec `C:\Users\MAI\Documents\MesProjets\cles-android\relais-sms.jks`,
dont les mots de passe sont dans `keystore.properties` (même dossier, hors du dépôt git).
**Sauvegardez ces deux fichiers** (clé USB, coffre-fort de mots de passe) : sans eux, aucune mise à jour
ne pourra être installée par-dessus l'application existante ; il faudrait la désinstaller sur chaque
téléphone (file d'attente et réglages perdus).
Empreinte SHA-256 du certificat : `46:9C:0D:25:16:99:FA:9A:80:D9:52:2B:59:2D:7F:B2:12:29:BB:0A:90:6A:BE:3B:36:31:EB:33:A7:F7:DE:54`.

## Installation sur le téléphone de la tête de pont

Le guide pas à pas est aussi affiché dans la caisse : *Paramètres › Relais SMS*.

1. Installer l'APK : lien « télécharger l'application » de la page *Paramètres › Relais SMS*
   (fichier `public/telechargements/RelaisSMS.apk`), à ouvrir depuis le téléphone.
   Si Google Play Protect bloque : « Plus de détails › Installer quand même ».
2. Ouvrir **Relais SMS** une première fois et **accepter la permission SMS**. Android ne transmet aucun SMS
   à une application qui n'a jamais été ouverte ou qui a été arrêtée de force.
3. Dans la caisse, *Paramètres › Relais SMS* : **ajouter le téléphone** (nom + expéditeurs autorisés).
   Un **fichier de configuration** `.json` est téléchargé (adresse + jeton du téléphone).
4. Envoyer ce fichier sur le téléphone (WhatsApp, câble USB, e-mail…) puis, dans l'application,
   **« Importer un fichier de configuration »** (ou ouvrir directement le fichier avec Relais SMS).
   Supprimer ensuite le fichier : il contient la clé du téléphone.
5. Cliquer sur **Envoyer un SMS de test à la caisse** : il doit apparaître sur la page *SMS reçus*.
6. Cliquer sur **Ne pas mettre l'application en veille** et choisir « Ne pas optimiser » pour Relais SMS.
   Sur Xiaomi, Tecno, Infinix, Huawei, etc., autoriser aussi le **démarrage automatique** dans les réglages du téléphone.

Ensuite tout se gère depuis la caisse (*Paramètres › Relais SMS*) :
- **expéditeurs autorisés / nom** : modifiés dans la caisse, appliqués par le téléphone dans les 15 minutes ;
- **Nouveau fichier** (fichier perdu, téléphone réinitialisé) : l'ancien jeton cesse aussitôt de fonctionner ;
- **Retirer** (téléphone perdu, volé ou remplacé) : il ne peut plus rien envoyer ; les SMS déjà reçus restent.
- Plusieurs téléphones par tête de pont sont possibles (chacun son jeton et son état « en ligne »).

La saisie manuelle (adresse + jeton) reste possible dans l'application (« Saisie manuelle des réglages »).
Le jeton global `SMS_RELAIS_TOKEN` du `.env` fonctionne aussi, mais ses SMS ne sont visibles que par l'admin.

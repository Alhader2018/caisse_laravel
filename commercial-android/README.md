# SYDRACI Commercial (Android)

Application des commerciaux (CI) : demandes d'**Achat UV** et de **Retrait** pour un PDV, envoyées à la caisse Laravel
(`/api/commercial`). La caisse enregistre chaque demande (page **Demandes**) et envoie aussitôt un **SMS Orange**
à la tête de pont du commercial : les opérations sont en base et les SMS centralisés.

- Kotlin, SDK Android uniquement (aucune bibliothèque), minSdk 23, targetSdk 34.
- Package : `ml.mconsulting.sydraci`. Charte SYDRACI Distribution (marine `#022C7B`, bleu `#0156A7`, orange `#F47D03`).

## Parcours (version 1.3, design identique à la maquette)

1. **Activation (première ouverture)** : le commercial tape **son numéro privé** (pas son numéro CI ; enregistré par la tête de pont),
   reçoit un **code à 6 chiffres par SMS** (API Orange, valable 10 min, 3 essais), puis **choisit son code PIN** (tapé deux fois).
   Plus aucun fichier de configuration : l'adresse de la caisse est fixée dans l'application (`https://caisse.sydraci.ml`).
2. **Code PIN à 4 chiffres** : logo, nom, clavier. Session de 12 h ; PIN redemandé à chaque ouverture et après
   5 minutes en arrière-plan ; **3 codes faux bloquent l'application** : la tête de pont clique sur « Réinitialiser »,
   puis le commercial refait l'activation par SMS et choisit un nouveau code PIN.
3. **Accueil** : deux gros boutons **ACHAT UV** et **RETRAIT**, et « Mes demandes du jour ». « Verrouiller » en haut.
4. **Demande** : numéro du PDV (tapé ou via **Contacts** : portefeuille ★ puis répertoire du téléphone),
   montant, **Envoyer**. Une seule confirmation (avec l'alerte « milliers ? » si le montant est ≤ 25 000 F).
5. **Envoyée ✓** : référence de la caisse, SMS parti chez la tête de pont → **Terminé**.
6. **Mes demandes du jour** : totaux achats / retraits et statut de chaque demande (en attente, validée, rejetée + motif).

## Menu latéral (version 1.5)

Bouton **☰** en haut de l'accueil :
- **Mes demandes** : demandes d'un jour (flèches ‹ › pour les jours précédents), statut et résultat du contrôle Orange.
- **Reporting Orange** : aujourd'hui, 7 jours, ce mois ou le mois dernier : totaux par type, contrôle avec le relevé
  Orange Money importé par l'administrateur (conformes, écarts de montant, absentes, pas encore contrôlées),
  demandes à vérifier et récapitulatif jour par jour (un jour touché ouvre ses demandes).
- **Paramètres** : compte (commercial, numéro CI, téléphone, tête de pont, portefeuille), actualiser le compte,
  verrouiller, version de l'application.
- **Mise à jour** : compare la version installée à celle publiée dans la caisse, télécharge l'APK, vérifie son
  empreinte SHA-256 puis le confie à l'installateur d'Android (`PackageInstaller`) ; le commercial confirme.
  La première fois, Android demande d'autoriser SYDRACI à installer des applications. Un bandeau sur l'accueil
  signale une nouvelle version. Les demandes en file et le code PIN sont conservés.

## Répertoire du commercial

La permission « Contacts » (`READ_CONTACTS`) n'est demandée **que** lorsque le commercial touche « Contacts »
(après son portefeuille, bouton « Mon répertoire »). S'il refuse, il saisit le numéro ou choisit dans son portefeuille ; un refus définitif propose
d'ouvrir les réglages Android. Les contacts restent sur le téléphone : seuls le numéro et le nom du PDV choisi
partent avec la demande. Seuls les numéros maliens valides sont proposés (`+223` / `00223` retirés).

## Hors connexion, sans doublon

- Chaque demande reçoit un identifiant unique (`client_id`, UUID) et passe d'abord par une **file locale**
  (SharedPreferences) : rien n'est perdu sans réseau.
- `EnvoiJobService` (JobScheduler) renvoie la file dès le retour du réseau, même après un redémarrage.
- Un renvoi est sans risque : la caisse reconnaît le `client_id` (réponse 200 `doublon: true`) et ne crée pas de 2ᵉ demande.
- L'heure de saisie sur le téléphone (`cree_le`) est conservée par la caisse (jusqu'à 3 jours).
- Refus propre à la demande (422) : elle reste affichée en rouge dans *Mes demandes*, le commercial la supprime.
- Session expirée (401) : la file attend que le commercial entre son code PIN.

## API utilisée

| Méthode | Chemin | Authentification | Rôle |
| --- | --- | --- | --- |
| POST | `/api/commercial/activation` | aucune | `{telephone}` : envoie le code d'activation par SMS (1 par minute) |
| POST | `/api/commercial/activation/confirmer` | aucune | `{telephone, code, pin, appareil}` : rend le jeton du téléphone, la session et le profil |
| POST | `/api/commercial/connexion` | `Bearer <jeton du téléphone>` + `{pin, appareil}` | ouvre la session, rend le profil et le portefeuille |
| GET | `/api/commercial/moi` | `Bearer <session>` | profil à jour |
| GET | `/api/commercial/demandes?date=AAAA-MM-JJ` | `Bearer <session>` | demandes du commercial ce jour-là |
| POST | `/api/commercial/demandes` | `Bearer <session>` | `{type: achat\|retrait, pdv_numero, nom_contact, montant, client_id, cree_le, petit_montant_confirme}` |
| POST | `/api/commercial/deconnexion` | `Bearer <session>` | ferme la session |
| GET | `/api/commercial/reporting?du=&au=` | `Bearer <session>` | reporting Orange de la période (31 jours au plus ; défaut : du 1er du mois à aujourd'hui) |
| GET | `/api/commercial/version` | aucune | dernière version publiée : `{version_code, version_name, notes, taille, sha256, url}` |

Réponses JSON `{ok, error?, code?}` ; les messages d'erreur sont en français et affichés tels quels.

## Compilation

Mêmes outils que Relais SMS (`C:\Users\MAI\android-outils` : JDK 17, SDK Android 34, Gradle 8.7).

```bash
cd commercial-android
export JAVA_HOME=/c/Users/MAI/android-outils/jdk-17.0.21.1+2
./gradlew assembleRelease     # APK signé : app/build/outputs/apk/release/app-release.apk
./gradlew assembleDebug       # APK de test
./gradlew publierCaisse -Pnotes="Ce qui change"   # APK signé copié dans public/telechargements + SydraciCommercial.json
```

**Publier une mise à jour** : augmenter `versionCode` / `versionName`, lancer `publierCaisse` (refuse un APK non signé),
committer `public/telechargements/SydraciCommercial.apk` et `SydraciCommercial.json`, déployer la caisse :
les téléphones voient la nouvelle version dans le menu *Mise à jour*.

Signature : clé propre à SYDRACI, `C:\Users\MAI\Documents\MesProjets\cles-android\sydraci-commercial.jks`,
mots de passe dans `sydraci-keystore.properties` (même dossier, **hors du dépôt git** ; variable
`SYDRACI_KEYSTORE_PROPERTIES` pour un autre chemin), copie de sauvegarde dans Google Drive
(dossier « Clés Android SYDRACI (ne pas partager) »). **Sans ces deux fichiers, aucune mise à jour ne peut s'installer
par-dessus l'application.**
Empreinte SHA-256 du certificat (depuis la 1.5.0) : `97:C1:03:29:9A:06:10:F0:3F:96:29:1C:8E:58:E0:88:09:5D:58:FA:C8:3E:37:EB:39:AD:A8:54:12:68:40:57`.

> La clé des versions 1.0 à 1.4.0 (empreinte `F6:61:66:1A…:3A:77`) a été perdue. Passage à la 1.5.0 :
> chaque commercial désinstalle l'ancienne application, installe la 1.5.0, puis refait l'activation par SMS
> (envoyer d'abord les demandes en attente). Les versions suivantes s'installent par le menu *Mise à jour*.

À chaque version, augmenter `versionCode` / `versionName` dans `app/build.gradle.kts`.

L'APK est publié dans `public/telechargements/SydraciCommercial.apk` (avec `SydraciCommercial.json`, par la tâche
`publierCaisse`) : le lien « télécharger l'application » apparaît dans *Paramètres › App commerciaux*.

## Mise en service d'un commercial

1. Caisse → *Paramètres › App commerciaux* (tête de pont ou admin) : choisir le commercial et **son numéro de téléphone**
   (un numéro par commercial). Les SMS Orange doivent être configurés (*Paramètres › SMS Orange*).
2. Envoyer le lien de l'APK au commercial ; il l'installe, tape son numéro, reçoit le code par SMS et choisit son PIN.
3. Ensuite : **Réinitialiser** (PIN oublié, application bloquée, téléphone changé : l'ancien ne marche plus),
   changer le numéro (nouvelle activation obligatoire), **Retirer** (commercial parti).

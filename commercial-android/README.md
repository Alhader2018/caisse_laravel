# SYDRACI Commercial (Android)

Application des commerciaux (CI) : demandes d'**Achat UV** et de **Retrait** pour un PDV, envoyées à la caisse Laravel
(`/api/commercial`). La caisse enregistre chaque demande (page **Demandes**) et envoie aussitôt un **SMS Orange**
à la tête de pont du commercial : les opérations sont en base et les SMS centralisés.

- Kotlin, SDK Android uniquement (aucune bibliothèque), minSdk 23, targetSdk 34.
- Package : `ml.mconsulting.sydraci`. Charte SYDRACI Distribution (marine `#022C7B`, bleu `#0156A7`, orange `#F47D03`).

## Parcours

1. **Configuration** : fichier `.json` téléchargé dans la caisse (*Paramètres › App commerciaux*), ouvert avec
   l'application ou importé (« Importer le fichier de configuration »). Il contient l'adresse de la caisse et le
   **jeton du téléphone** ; supprimez-le ensuite du téléphone.
2. **Code PIN à 4 chiffres** (clavier à l'écran) → `POST /api/commercial/connexion`. La caisse ouvre une session de 12 h.
   3 codes faux bloquent l'application : la tête de pont donne un nouveau PIN dans la caisse.
   Le PIN est redemandé à chaque ouverture et après 5 minutes en arrière-plan. Il n'est jamais enregistré sur le téléphone.
3. **Accueil** : Achat UV / Retrait / Mes demandes du jour.
4. **Formulaire** : numéro du PDV (saisi, choisi dans le **répertoire** ou dans **Mon portefeuille**), nom, montant
   (montants rapides 500 000 / 1 000 000 / 2 000 000). Un montant ≤ 25 000 F doit être confirmé (« pas des milliers ? »).
   Récapitulatif (avertit si le PDV n'est pas dans le portefeuille) puis **Envoyer**.
5. **Résultat** : référence de la caisse (ex. `R0912-0001`) ; le SMS part chez la tête de pont.
6. **Mes demandes** : demandes du jour (ou d'un jour précédent) avec leur statut (*En attente*, *Validée*, *Rejetée* + motif),
   l'état du SMS, et les totaux achats / retraits.

## Répertoire du commercial

La permission « Contacts » (`READ_CONTACTS`) n'est demandée **que** lorsque le commercial touche « Répertoire »,
après une explication. S'il refuse, il saisit le numéro ou choisit dans son portefeuille ; un refus définitif propose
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
| POST | `/api/commercial/connexion` | `Bearer <jeton du fichier>` + `{pin, appareil}` | ouvre la session, rend le profil et le portefeuille |
| GET | `/api/commercial/moi` | `Bearer <session>` | profil à jour |
| GET | `/api/commercial/demandes?date=AAAA-MM-JJ` | `Bearer <session>` | demandes du commercial ce jour-là |
| POST | `/api/commercial/demandes` | `Bearer <session>` | `{type: achat\|retrait, pdv_numero, nom_contact, montant, client_id, cree_le, petit_montant_confirme}` |
| POST | `/api/commercial/deconnexion` | `Bearer <session>` | ferme la session |

Réponses JSON `{ok, error?, code?}` ; les messages d'erreur sont en français et affichés tels quels.

## Compilation

Mêmes outils que Relais SMS (`C:\Users\MAI\android-outils` : JDK 17, SDK Android 34, Gradle 8.7).

```bash
cd commercial-android
export JAVA_HOME=/c/Users/MAI/android-outils/jdk-17.0.21.1+2
./gradlew assembleRelease     # APK signé : app/build/outputs/apk/release/app-release.apk
./gradlew assembleDebug       # APK de test
```

Signature : clé propre à SYDRACI, `C:\Users\MAI\Documents\MesProjets\cles-android\sydraci-commercial.jks`,
mots de passe dans `sydraci-keystore.properties` (même dossier, **hors du dépôt git** ; variable
`SYDRACI_KEYSTORE_PROPERTIES` pour un autre chemin). L'APK 1.0 publié dans la caisse est signé avec cette clé :
**sauvegardez ces deux fichiers**, sans eux aucune mise à jour ne pourra s'installer par-dessus l'application.
Empreinte SHA-256 du certificat : `F6:61:66:1A:A8:F0:23:82:08:84:72:FC:CF:91:2F:B6:1B:74:2A:57:F1:80:5A:30:E2:57:1E:67:72:A3:3A:77`.
À chaque version, augmenter `versionCode` / `versionName` dans `app/build.gradle.kts`.

L'APK est publié dans `public/telechargements/SydraciCommercial.apk` (version 1.0 incluse dans le dépôt) :
le lien « télécharger l'application » apparaît dans *Paramètres › App commerciaux*. Pour une nouvelle version,
remplacer ce fichier par `app/build/outputs/apk/release/app-release.apk`.

## Mise en service d'un commercial

1. Caisse → *Paramètres › App commerciaux* (tête de pont ou admin) : choisir le commercial, saisir un PIN
   (ou le laisser vide : PIN tiré au hasard, affiché **une seule fois**). Les PIN trop simples (0000, 1234…) sont refusés.
2. Télécharger le fichier de configuration et l'envoyer sur le téléphone du commercial (WhatsApp, câble…).
3. Installer l'APK, ouvrir le fichier avec SYDRACI, entrer le PIN.
4. Ensuite : **Nouveau PIN** (oubli ou blocage), **Nouveau fichier** (téléphone changé : l'ancien ne marche plus),
   **Retirer** (commercial parti).

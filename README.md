# Caisse UV de la tête de pont — version Laravel

Application web de gestion de la caisse d'une tête de pont : espèces, stock d'UV, dettes des points de vente (PDV).
Version **Laravel 12** (PHP 8.2+, PostgreSQL), **sans mode hors ligne** : chaque saisie est enregistrée directement sur le serveur.

## Règles de gestion appliquées par le serveur

- **Une seule session par jour** et par tête de pont. La clôture du soir est **définitive**.
- **Écart de report** : à l'ouverture, le solde saisi est comparé à la clôture comptée de la veille ; tout écart exige un motif.
- **L'agent de saisie** enregistre, la **tête de pont valide** ; seules les opérations validées comptent dans la caisse.
- **Soldes jamais négatifs** (espèces et UV), y compris en tenant compte des saisies en attente de l'agent.
- **Clôture** impossible tant qu'il reste des opérations en attente ; théorique et écarts **calculés par le serveur** ; tout écart doit être expliqué.
- **Journée clôturée = verrouillée** : ni modification, ni suppression, ni annulation. Les corrections se font par une opération dans la session ouverte.
- **Journal d'audit** de toutes les actions sensibles.

## Modules

Saisie (10 types d'opérations), journal (filtres, export CSV), validation, sessions (ouverture, clôture, fiche imprimable),
comptes PDV (dettes, retards, relevé), rapprochement opérateur (.xlsx/.csv lu dans le navigateur), réclamations,
demandes des commerciaux (application mobile + SMS Orange), bilan crédit/débit, tableau de bord (écarts cumulés), administration (têtes de pont, utilisateurs, annuaire PDV avec import, audit).

Profils : **Administrateur**, **Tête de pont**, **Agent de saisie**, **Consultation** (lecture seule).

---

## Mise en production sur cPanel

### 1. Préparer l'hébergement
1. **PostgreSQL Databases** : créez la base et l'utilisateur, puis *Add User to Database* avec **ALL PRIVILEGES**.
   Les noms complets ont le préfixe de votre compte (ex. `moncompte_caisse`).
2. **Select PHP Version** : PHP **8.2 ou plus**, extensions `pdo_pgsql`, `mbstring`, `openssl`, `tokenizer`, `xml`, `ctype`, `fileinfo`, `bcmath`.
3. **SSL/TLS** : activez le HTTPS.

### 2. Récupérer le code (Terminal cPanel)
```bash
cd ~
git clone -b laravel https://github.com/Alhader2018/caisse.git caisse-app
cd caisse-app
composer install --no-dev --optimize-autoloader
```
Sans la commande `composer` sur le serveur :
```bash
curl -sS https://getcomposer.org/installer | php
php composer.phar install --no-dev --optimize-autoloader
```

### 3. Faire pointer le domaine sur `public/`
cPanel → **Domaines** → `caisse.mondomaine.com` → **Document Root** : `caisse-app/public`.
(Si ce n'est pas possible, le `.htaccess` à la racine redirige vers `public/` et bloque les fichiers internes.)

### 4. Configurer
```bash
cp .env.example .env
nano .env            # APP_URL, DB_DATABASE, DB_USERNAME, DB_PASSWORD (avec le préfixe cPanel)
php artisan key:generate
chmod -R 775 storage bootstrap/cache
```

### 5. Créer les tables et le compte administrateur
```bash
php artisan migrate --force
php artisan caisse:admin admin "Prénom Nom"
```
Le mot de passe de l'admin est **affiché une seule fois** : notez-le, puis changez-le après la première connexion.
Si la base ne répond pas, la commande affiche la cause exacte (mot de passe, préfixe, droits, hôte).

### 6. Optimiser
```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

### 7. Premiers pas dans l'application
1. **Têtes de pont** : créez vos têtes de pont (code, nom, n° SIM, onglet du fichier opérateur).
2. **Utilisateurs** : créez les comptes tête de pont et agents de saisie (rattachés à une tête de pont).
3. **Annuaire PDV** : importez votre liste de PDV depuis Excel/CSV.
4. La tête de pont ouvre la session du jour, l'agent saisit, la tête de pont valide puis clôture le soir.

### 8. Sauvegardes automatiques (obligatoire)
cPanel → **Tâches Cron** → « Une fois par minute » :
```bash
cd /home/COMPTE/caisse-app && php artisan schedule:run >> /dev/null 2>&1
```
La base est alors sauvegardée chaque jour à 13:00 et 23:30 dans `storage/app/sauvegardes`
(30 jours conservés). Suivi et téléchargement : **Paramètres → Sauvegardes** (administrateur).
Téléchargez au moins une sauvegarde par semaine **hors du serveur**.
Si `pg_dump` n'est pas trouvé, indiquez son chemin dans `.env` (`CAISSE_PG_DUMP=/usr/pgsql-15/bin/pg_dump`).
Restauration : `gunzip -c caisse_AAAAMMJJ_HHMMSS.sql.gz | psql -h localhost -U utilisateur base_vide`.

### 9. Vérifier la configuration
```bash
php artisan caisse:diagnostic
```
Contrôle : mode production, débogage coupé, HTTPS, migrations, comptes de démo, ancienneté de la
dernière sauvegarde, sessions de la veille non clôturées. Aucun ✗ ne doit rester.

### Mettre à jour plus tard
```bash
cd ~/caisse-app && bash deploy.sh
```
Le script met le site en maintenance, récupère le code, **sauvegarde la base avant les migrations**,
migre, reconstruit les caches, remet le site en ligne puis lance le diagnostic.

### Clôture des sessions
Une session d'un jour précédent encore ouverte **bloque la saisie** à partir de 04:00
(`CAISSE_HEURE_BASCULE` dans `.env`). La tête de pont valide ou annule les opérations en attente,
clôture la session, puis ouvre celle du jour.

### Application des commerciaux et SMS Orange
Les commerciaux envoient leurs demandes d'**achat UV** et de **retrait** depuis l'application Android
**SYDRACI Commercial** ([commercial-android/README.md](commercial-android/README.md)). Chaque demande est
enregistrée (page **Demandes** : filtre par date, commercial et type, tableau des numéros chargés ou retirés,
validation ou rejet par la tête de pont, export) et un SMS part chez la tête de pont par l'**API SMS Orange**.
Le bouton **Versement** (app 1.4) annonce des espèces remises à la tête de pont : montant seul, sans PDV, validé dans Demandes, hors contrôle opérateur.
Chaque tête de pont règle ce SMS dans *Paramètres › App commerciaux* : le recevoir ou non, et sur quel numéro (par défaut le sien).

Identifiants Orange (portail développeur Orange, application « SMS Mali ») : **Paramètres › SMS Orange**
(administrateur) — Client ID, secret (chiffré en base, jamais réaffiché), numéro et nom d'expéditeur, bouton
« Envoyer un SMS de test », interrupteur d'envoi et renvoi des SMS non partis. À défaut, la caisse lit le `.env` :
```bash
ORANGE_CLIENT_ID=...
ORANGE_CLIENT_SECRET=...
ORANGE_SENDER_NUMBER=2230000      # numéro expéditeur fourni par Orange
ORANGE_SENDER_NAME=SYDRACI        # nom d'expéditeur validé par Orange (facultatif)
```
Sans ces valeurs, les demandes sont enregistrées mais aucun SMS ne part (« SMS désactivé »).
Le numéro de la tête de pont (fiche tête de pont) reçoit les SMS. Un SMS en échec est renvoyé toutes les
5 minutes pendant 24 h (5 essais) par `php artisan demandes:renvoyer-sms`, lancé par la tâche Cron ci-dessus.
Accès des téléphones : *Paramètres › App commerciaux* (numéro du commercial ; à la première ouverture il reçoit un code d'activation par SMS et choisit son code PIN à 4 chiffres ; 3 codes faux bloquent, la tête de pont réinitialise).

Contrôle du lendemain (administrateur seul) : *Demandes › Contrôle opérateur* (`/admin/controle-operateur`). L'admin importe le relevé Excel de l'opérateur de la veille ; le fichier est lu dans le navigateur et chaque demande est déclarée conforme, en écart de montant ou absente du relevé. Une demande validée en écart ou absente ouvre une réclamation au nom du commercial ; un réimport remplace les résultats sans doubler les réclamations.

### Imprimante ticket (agent « Caisse UV Print »)
Pour imprimer les tickets **sans fenêtre d'impression** (avec coupe du papier et tiroir-caisse),
installez sur chaque poste de caisse l'agent Windows téléchargeable dans
Paramètres → Ticket de caisse. Sans agent, la caisse utilise l'impression du navigateur.
Détails, sécurité et compilation : [agent/README.md](agent/README.md).

---

## Développement local

```bash
composer install
cp .env.example .env     # puis DB_CONNECTION=sqlite, APP_ENV=local, APP_DEBUG=true
php artisan key:generate
php artisan migrate --seed   # comptes de démo : admin, tdp, tdp2, agent, consulter / test1234
php artisan serve
```
Tests : `php artisan test` (si SQLite manque : `php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit`) (règles de caisse, verrous, droits par profil, pages).

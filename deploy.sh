#!/usr/bin/env bash
# =============================================================================
# Mise à jour de la caisse UV en production (Terminal cPanel) :
#   cd ~/caisse-app && bash deploy.sh
#
# Ordre : maintenance → récupération du code → dépendances → SAUVEGARDE de la base
#         → migrations → caches → fin de maintenance → diagnostic.
# En cas d'erreur, le site est remis en ligne et le script s'arrête.
# =============================================================================
set -euo pipefail
cd "$(dirname "$0")"

PHP="${PHP:-php}"
if command -v composer >/dev/null 2>&1; then COMPOSER="composer"; else COMPOSER="$PHP composer.phar"; fi

remettre_en_ligne() { $PHP artisan up >/dev/null 2>&1 || true; }
# Caches de routes / configuration / pages vidés : sans eux, Laravel relit les fichiers du code (plus lent mais
# toujours juste). Un cache resté d'une ancienne version donne « Route [...] not defined » après une mise à jour.
vider_caches() { $PHP artisan optimize:clear >/dev/null 2>&1 || true; }
trap 'echo "✗ Échec du déploiement (ligne $LINENO) : caches vidés, le site est remis en ligne."; vider_caches; remettre_en_ligne' ERR

echo "→ Mise en maintenance (les utilisateurs voient une page d'attente)"
$PHP artisan down --retry=30 || true

echo "→ Récupération du code (branche $(git rev-parse --abbrev-ref HEAD))"
git pull --ff-only
# Dès que le nouveau code est là, les anciens caches ne doivent plus servir (même si une étape suivante échoue)
vider_caches

echo "→ Dépendances PHP"
$COMPOSER install --no-dev --optimize-autoloader --no-interaction

echo "→ Sauvegarde de la base AVANT migration"
$PHP artisan caisse:sauvegarde

echo "→ Migrations"
$PHP artisan migrate --force

echo "→ Caches"
$PHP artisan optimize:clear
$PHP artisan config:cache
$PHP artisan route:cache
$PHP artisan view:cache

remettre_en_ligne
trap - ERR
echo "✓ Site remis en ligne"
echo
$PHP artisan caisse:diagnostic || echo "⚠ Corrigez les points signalés ci-dessus."

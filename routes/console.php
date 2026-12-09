<?php

use Illuminate\Support\Facades\Schedule;

/*
 * Tâches planifiées. Sur cPanel, une seule tâche Cron suffit (toutes les minutes) :
 *   * * * * * cd /home/COMPTE/caisse-app && php artisan schedule:run >> /dev/null 2>&1
 */

// Sauvegarde de la base deux fois par jour (milieu de journée et après la clôture du soir)
Schedule::command('caisse:sauvegarde')->dailyAt('13:00')->withoutOverlapping();
Schedule::command('caisse:sauvegarde')->dailyAt('23:30')->withoutOverlapping();

// SMS des demandes des commerciaux (application mobile) non partis : nouvel essai toutes les 5 minutes
Schedule::command('demandes:renvoyer-sms')->everyFiveMinutes()->withoutOverlapping();

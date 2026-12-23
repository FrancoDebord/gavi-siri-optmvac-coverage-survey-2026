<?php

use App\Jobs\DispatchDueSyncsJob;
use App\Jobs\RunQualityChecksJob;
use Illuminate\Support\Facades\Schedule;

// Synchronisation automatique : chaque minute, les sources dont l'intervalle est écoulé sont mises en file.
Schedule::job(new DispatchDueSyncsJob)->everyMinute()->withoutOverlapping();

// Passage complet du moteur chaque nuit (règles dépendant de la date du jour, seuils modifiés…).
Schedule::job(new RunQualityChecksJob('schedule'))->dailyAt('02:00');

// Tables au format ODK (odk_brut_*, odk_net_*) recalculées depuis les soumissions et les corrections validées.
Schedule::command('gavi:odk-tables')->dailyAt('01:30')->withoutOverlapping();

// Contours GPS des grappes : nouveaux fichiers du dossier settings/points_gps et compilation des points.
Schedule::command('gavi:import-boundaries')->everyTenMinutes()->withoutOverlapping();

// Fichiers d'export expirés (les traces restent).
Schedule::command('gavi:purge-exports')->dailyAt('03:00');

// Nettoyage des jobs échoués anciens.
Schedule::command('queue:prune-failed --hours=168')->daily();

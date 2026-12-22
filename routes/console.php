<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// --- M31 : une tâche planifiée ne doit jamais échouer en silence ---
// Chaque tâche en arrière-plan journalise sa sortie (storage/logs/scheduler.log,
// au lieu de /dev/null) et déclenche une alerte Log::error sur code de sortie
// non nul. onFailure EST déclenché pour les tâches runInBackground : c'est
// schedule:finish qui transmet le code de sortie réel à l'événement.
// (ssr:watchdog, toutes les minutes, n'est volontairement pas journalisé :
// ça inonderait le fichier.)
$echecPlanifie = function (string $commande) {
    return function () use ($commande) {
        Log::error("Tâche planifiée « {$commande} » en ÉCHEC (code de sortie non nul) — sortie dans storage/logs/scheduler.log");
    };
};

// --- Sauvegarde deux fois par jour (04:00 et 16:00) : la fenêtre de perte
//     maximale est réduite à ~12h de contributions. Rotation : les 14 plus
//     récentes sont conservées, les plus anciennes supprimées (7 jours). ---
// runInBackground : le cron du scheduler n'attend pas la fin du dump ;
// withoutOverlapping/onOneServer : une seule exécution à la fois.
Schedule::command('abc:backup')->twiceDaily(4, 16)
    ->runInBackground()
    ->withoutOverlapping()
    ->onOneServer()
    ->appendOutputTo(storage_path('logs/scheduler.log'))
    ->onFailure($echecPlanifie('abc:backup'));

// --- Watchdog SSR : relance le serveur Node d'Inertia s'il ne répond plus.
//     (Alternative à Supervisord, adaptée aux hébergements mutualisés.)
//     M32 : uniquement si le SSR est activé (INERTIA_SSR_ENABLED), avec garde
//     de chevauchement — une minute ne doit pas empiler les relances. ---
if (config('inertia.ssr.enabled', true)) {
    Schedule::command('ssr:watchdog')->everyMinute()
        ->withoutOverlapping()
        ->onOneServer();
}

// --- RGPD, canal de contribution anonyme : purge des hash d'IP après 30
//     jours (le hash ne sert qu'au plafond anti-spam 20/7 jours ; la
//     proposition, elle, est conservée). ---
Schedule::command('abc:purger-ip-hash')->dailyAt('05:00')
    ->runInBackground()
    ->onOneServer()
    ->appendOutputTo(storage_path('logs/scheduler.log'))
    ->onFailure($echecPlanifie('abc:purger-ip-hash'));

// --- Rappel automatique : propositions anonymes en attente depuis plus
//     de 7 jours (le contributeur ne peut pas être relancé). ---
Schedule::command('abc:rappel-contributions-attente')->dailyAt('09:00')
    ->runInBackground()
    ->onOneServer()
    ->appendOutputTo(storage_path('logs/scheduler.log'))
    ->onFailure($echecPlanifie('abc:rappel-contributions-attente'));

// --- Collect mensuel (désactivable en prod : COLLECT_AUTOMATIC=false).
//     Synchronisation par upsert + suppression ciblée : aucun superuser requis. ---
if (config('abc.collect_automatic')) {
    Schedule::command('abc:collect')->monthlyOn(1, '03:00')
        ->runInBackground()
        ->withoutOverlapping()
        ->onOneServer()
        ->appendOutputTo(storage_path('logs/scheduler.log'))
        ->onFailure($echecPlanifie('abc:collect'));
}

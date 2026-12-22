<?php

namespace App\Console\Commands;

use App\Services\CollectService;
use App\Services\StatusService;
use Illuminate\Console\Command;

class CollectCommand extends Command
{
    protected $signature = 'abc:collect {--init : Obsolète (synchronisation par défaut) : conservé pour compatibilité} {--force : Autorise une suppression ciblée supérieure à la moitié des projets}';

    protected $description = 'Collecte des 4 sources (registre, wayback, fonds vert) puis statuts, géocodage et anomalies';

    public function handle(CollectService $service): int
    {
        $this->line('Collect complet en cours…');
        $s = $service->collectAll($this->option('init'), $this->option('force'));

        $this->line("data.gouv : {$s['sources']['datagouv']['projets']} projets / {$s['sources']['datagouv']['communes']} communes");
        $this->line("wayback : {$s['sources']['wayback']['projets']} projets uniquement issus des archives (instantané 2022-12-06) + snapshots historiques");
        foreach ($s['sources']['fondsvert']['by_year'] as $year => $n) {
            $this->line("fonds vert biodiversité {$year} : {$n} candidats ABC (aucun projet créé)");
        }
        $fv = $s['sources']['fondsvert'];
        $this->line("fonds vert : {$fv['rattaches']} financement(s) rattaché(s), {$fv['en_worklist']} ligne(s) en file de vérification");
        $g = $s['geocoding'];
        $this->line("géocodage : {$g['distinct']} communes distinctes, {$g['fetched']} à récupérer, {$g['updated']} avec coordonnées");
        if ($g['echecs'] > 0) {
            // C12 : erreurs transitoires de geo.api.gouv.fr — rien n'a été
            // écrit pour ces codes (pas de blacklistage 0/0), retentés au
            // prochain collect. On avertit sans faire échouer tout le collect.
            $this->warn("géocodage incomplet : {$g['echecs']} code(s) en erreur transitoire (retentés au prochain collect)");
        }
        $this->line("contours : {$g['contours']['en_cache']} déjà en cache, {$g['contours']['fetched']} récupérés");
        $this->line("suppression ciblée : {$s['stale_deleted']} projet(s) disparus des sources et sans travail humain");
        $this->line("homonymies : {$s['homonymes_signales']} projet(s) signalés « Doublon suspect » à fusionner dans /verify si nécessaire");

        $this->line("\n=== {$s['total']} projets / {$s['communes']} lignes communes / {$s['geocoded']} géo ===");
        foreach ($s['statuses'] as $statut => $n) {
            $this->line('  '.str_pad((new StatusService)->statutLabel($statut), 16)." {$n}");
        }
        $this->line("anomalies détectées : {$s['anomalies']} commune(s)");

        return self::SUCCESS;
    }
}

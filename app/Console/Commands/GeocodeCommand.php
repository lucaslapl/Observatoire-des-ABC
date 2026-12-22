<?php

namespace App\Console\Commands;

use App\Services\AnomalyService;
use App\Services\GeocodeService;
use Illuminate\Console\Command;

class GeocodeCommand extends Command
{
    protected $signature = 'abc:geocode';

    protected $description = 'Géocode les communes manquantes (geo.api.gouv.fr : coordonnées, population, superficie) puis recalcule les anomalies';

    public function handle(GeocodeService $geocode, AnomalyService $anomalies): int
    {
        $g = $geocode->enrichGeocoding();
        $this->line("géocodage : {$g['distinct']} communes distinctes, {$g['fetched']} à récupérer, {$g['updated']} avec coordonnées");
        $this->line("contours : {$g['contours']['total']} communes, {$g['contours']['en_cache']} déjà en cache, {$g['contours']['fetched']} contours récupérés");
        $anom = $anomalies->computeAnomalies();
        $this->line("Anomalies détectées : {$anom} commune(s)");

        // C12 : des erreurs transitoires (429/5xx/réseau) ont empêché de
        // géocoder certains codes — rien n'a été écrit pour eux (pas de
        // blacklistage 0/0 à tort), ils seront retentés au prochain passage.
        // On signale l'incomplétude par un code d'échec plutôt qu'un succès
        // silencieux.
        if ($g['echecs'] > 0) {
            $this->warn("{$g['echecs']} code(s) non géocodé(s) (erreur transitoire de geo.api.gouv.fr) — retentés au prochain passage.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}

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

        return self::SUCCESS;
    }
}

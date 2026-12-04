<?php

namespace App\Console\Commands;

use App\Models\Commune;
use App\Services\CommuneContourService;
use Illuminate\Console\Command;

class ContourCommand extends Command
{
    protected $signature = 'abc:contours';

    protected $description = 'Préchauffe le cache des contours de communes (geo.api.gouv.fr) pour la mini-carte des fiches ABC — uniquement les codes manquants, pool de 12';

    public function handle(CommuneContourService $service): int
    {
        $codes = Commune::query()
            ->select('code_geographique')
            ->distinct()
            ->whereNotNull('code_geographique')
            ->where('code_geographique', '!=', '')
            ->pluck('code_geographique')
            ->all();

        $this->line(count($codes).' codes distincts, préchauffage des contours manquants…');

        $result = $service->prechauffer($codes);

        $this->line("contours : {$result['total']} codes, {$result['en_cache']} déjà en cache, {$result['fetched']} récupérés");

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Services\CommuneContourService;
use Illuminate\Console\Command;

class ContourImportCommand extends Command
{
    protected $signature = 'abc:contours:import {--file= : GeoJSON Admin Express des communes (défaut : détection dans data/inpn-data/admin-express)}';

    protected $description = 'Importe les contours des communes depuis un GeoJSON Admin Express local dans geo_cache (aucun appel API) — mini-carte des fiches ABC';

    public function handle(CommuneContourService $service): int
    {
        $file = $this->option('file') ?: $this->fichierParDefaut();
        if ($file === null) {
            $this->error('Aucun GeoJSON de communes trouvé. Indiquez --file=/chemin/a-com2025.geojson');

            return self::FAILURE;
        }

        $this->line("Import des contours depuis {$file}…");
        $r = $service->importerDepuisGeojson($file);
        $this->line("{$r['lus']} features lues, {$r['importes']} contours importés (codes des projets), {$r['ignores']} ignorées");
        if ($r['exemple_proprietes'] !== null) {
            $this->warn('Aucun code INSEE reconnu — propriétés de la première feature : '
                .implode(', ', $r['exemple_proprietes']));
        }

        return self::SUCCESS;
    }

    /**
     * Fichier GeoJSON Admin Express des communes dans les dossiers de
     * données connus (mêmes dossiers que l'import INPN).
     */
    private function fichierParDefaut(): ?string
    {
        $folders = [(string) config('abc.inpn.admin_express_dir'), base_path('data/admin-express')];
        foreach ($folders as $dir) {
            foreach (glob(rtrim($dir, '/').'/*.geojson') ?: [] as $f) {
                if (preg_match('/(^|[^a-z])com/i', basename($f)) === 1) {
                    return $f;
                }
            }
        }

        return null;
    }
}

<?php

namespace App\Services;

use App\Models\Commune;
use App\Models\GeoCache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Contour GeoJSON des communes pour la mini-carte des fiches ABC.
 *
 * Source : geo.api.gouv.fr (`?format=geojson&geometry=contour`, contour
 * simplifié Admin Express, quelques Ko à ~150 Ko par grosse commune).
 * Mis en cache durablement dans geo_cache (colonne JSON `contour`) :
 * une seule requête amont par code INSEE.
 *
 * Deux modes d'alimentation :
 * - prechauffer() : en masse, par pool de 12 workers, appelé depuis le
 *   géocodage (abc:collect / abc:geocode) — jamais sur le chemin
 *   d'une visite utilisateur ;
 * - contours() : à la demande pour un périmètre, cache d'abord puis
 *   pool pour les codes manquants (endpoint batch des fiches).
 *
 * Les échecs (réseau, code inconnu) ne sont PAS mis en cache et
 * renvoient null : le prochain appel retentera, aucun blacklistage à tort.
 */
class CommuneContourService
{
    /**
     * Géométrie GeoJSON (Polygon ou MultiPolygon) d'une commune, ou null
     * si indisponible.
     *
     * @return array{type: string, coordinates: mixed}|null
     */
    public function contour(string $code): ?array
    {
        return $this->contours([$code])[$code] ?? null;
    }

    /**
     * Contours d'un ensemble de codes INSEE, indexés par code. Le cache
     * est lu d'abord ; seuls les codes sans contour partent en pool de
     * 12 workers (un aller-retour amont par code manquant, jamais plus).
     *
     * @param  array<int, string>  $codes
     * @return array<string, array{type: string, coordinates: mixed}>
     */
    public function contours(array $codes): array
    {
        $codes = array_values(array_unique(array_filter($codes, fn (string $c) => $c !== '')));
        if ($codes === []) {
            return [];
        }

        $cached = GeoCache::query()
            ->whereIn('code_geographique', $codes)
            ->get()
            ->filter(fn (GeoCache $g) => is_array($g->contour))
            ->mapWithKeys(fn (GeoCache $g) => [$g->code_geographique => $g->contour]);

        $result = $cached->all();
        $missing = array_values(array_diff($codes, $cached->keys()->all()));

        foreach (array_chunk($missing, 12) as $chunk) {
            $responses = Http::pool(fn ($pool) => array_map(
                fn (string $code) => $pool->acceptJson()
                    ->withHeaders(['User-Agent' => config('abc.user_agent')])
                    ->get("https://geo.api.gouv.fr/communes/{$code}", [
                        'format' => 'geojson',
                        'geometry' => 'contour',
                    ]),
                $chunk,
            ));

            foreach ($chunk as $i => $code) {
                $res = $responses[$i] ?? null;
                // Erreur réseau transitoire : on n'écrit rien, le prochain
                // passage retentera.
                if ($res instanceof \Throwable || ! $res || ! $res->successful()) {
                    continue;
                }
                $geometry = $this->geometrieValide($res->json('geometry'));
                if ($geometry === null) {
                    continue;
                }
                GeoCache::updateOrCreate(
                    ['code_geographique' => $code],
                    ['contour' => $geometry],
                );
                $result[$code] = $geometry;
            }
        }

        return $result;
    }

    /**
     * Préchauffage du cache pour les codes donnés : ne re-requête que
     * ceux dont le contour manque. Appelé par le géocodage (collect /
     * abc:geocode) pour que les fiches servies aient déjà leurs contours.
     *
     * @param  array<int, string>  $codes
     * @return array{total: int, en_cache: int, fetched: int}
     */
    public function prechauffer(array $codes): array
    {
        $codes = array_values(array_unique(array_filter($codes, fn (string $c) => $c !== '')));
        if ($codes === []) {
            return ['total' => 0, 'en_cache' => 0, 'fetched' => 0];
        }

        $enCache = GeoCache::query()
            ->whereIn('code_geographique', $codes)
            ->whereNotNull('contour')
            ->count();

        $this->contours($codes);

        return [
            'total' => count($codes),
            'en_cache' => $enCache,
            'fetched' => count($codes) - $enCache,
        ];
    }

    /**
     * Import de masse depuis un GeoJSON Admin Express local (ex.
     * data/inpn-data/admin-express/a-com2025.geojson) : AUCUN appel à
     * l'API. Seuls les codes utilisés par les projets (table communes)
     * sont stockés, pour ne pas gonfler le cache des 35 000 communes.
     *
     * @param  array<int, string>|null  $codesVoulus  null = tous les codes des projets
     * @return array{lus: int, importes: int, ignores: int}
     */
    public function importerDepuisGeojson(string $file, ?array $codesVoulus = null): array
    {
        if (! is_file($file)) {
            throw new RuntimeException("Fichier introuvable : {$file}");
        }

        $voulus = $codesVoulus === null
            ? Commune::query()->select('code_geographique')->distinct()
                ->whereNotNull('code_geographique')
                ->where('code_geographique', '!=', '')
                ->pluck('code_geographique')->all()
            : $codesVoulus;
        $voulus = array_fill_keys($voulus, true);

        $lus = $importes = $ignores = 0;
        $batch = [];
        foreach ($this->geojsonFeatures($file) as $feature) {
            $lus++;
            // Admin Express : « codgeo » ; « code » pour les exports geo.api.gouv.fr.
            $code = $feature['properties']['codgeo'] ?? $feature['properties']['code'] ?? null;
            if (! is_string($code) || ! isset($voulus[$code])) {
                $ignores++;

                continue;
            }
            $geometry = $this->geometrieValide($feature['geometry']);
            if ($geometry === null) {
                $ignores++;

                continue;
            }
            $batch[$code] = $geometry;
            if (count($batch) >= 500) {
                $this->upsertContours($batch);
                $importes += count($batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            $this->upsertContours($batch);
            $importes += count($batch);
        }

        return ['lus' => $lus, 'importes' => $importes, 'ignores' => $ignores];
    }

    /**
     * @param  array<string, array{type: string, coordinates: mixed}>  $batch
     */
    private function upsertContours(array $batch): void
    {
        $now = now();
        $rows = [];
        foreach ($batch as $code => $geometry) {
            $rows[] = [
                'code_geographique' => $code,
                'contour' => json_encode($geometry),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        GeoCache::upsert($rows, ['code_geographique'], ['contour', 'updated_at']);
    }

    /**
     * Parcourt un GeoJSON FeatureCollection en flux : le fichier Admin
     * Express (~44 Mo) ne tient pas en mémoire une fois décodé. Même
     * stratégie que InpnImportService::geojsonFeatures().
     *
     * @return \Generator<int, array{properties: array<string, mixed>, geometry: mixed}>
     */
    private function geojsonFeatures(string $file): \Generator
    {
        $handle = fopen($file, 'r');
        if ($handle === false) {
            throw new RuntimeException("Impossible de lire le GeoJSON : {$file}");
        }

        $depth = 0;
        $inString = false;
        $escaped = false;
        $obj = null;
        while (($char = fgetc($handle)) !== false) {
            if ($inString) {
                if ($obj !== null) {
                    $obj .= $char;
                }
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $inString = false;
                }

                continue;
            }

            if ($char === '"') {
                $inString = true;
                if ($obj !== null) {
                    $obj .= $char;
                }

                continue;
            }

            if ($char === '{') {
                $depth++;
                if ($depth === 2) {
                    $obj = '{';
                } elseif ($obj !== null) {
                    $obj .= $char;
                }

                continue;
            }

            if ($char === '}' && $depth > 0) {
                $depth--;
                if ($depth === 1 && $obj !== null) {
                    $obj .= '}';
                    $feature = json_decode($obj, true);
                    if (is_array($feature) && ($feature['type'] ?? '') === 'Feature') {
                        $properties = is_array($feature['properties'] ?? null) ? $feature['properties'] : [];
                        yield ['properties' => $properties, 'geometry' => $feature['geometry'] ?? null];
                    }
                    $obj = null;

                    continue;
                }
                if ($obj !== null) {
                    $obj .= $char;
                }
                if ($depth === 0) {
                    break;
                }

                continue;
            }

            if ($obj !== null) {
                $obj .= $char;
            }
        }
        fclose($handle);
    }

    /**
     * @param  mixed  $geometry
     * @return array{type: string, coordinates: mixed}|null
     */
    private function geometrieValide($geometry): ?array
    {
        if (! is_array($geometry)
            || ! isset($geometry['type'], $geometry['coordinates'])
            || ! in_array($geometry['type'], ['Polygon', 'MultiPolygon'], true)) {
            return null;
        }

        return $geometry;
    }
}

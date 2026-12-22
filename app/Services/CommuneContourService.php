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
                if ($geometry === null || ! $this->geometrieCoherente($code, $geometry)) {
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

        $result = $this->contours($codes);

        return [
            'total' => count($codes),
            'en_cache' => $enCache,
            // C12 : contours RÉELLEMENT obtenus (le résultat de contours()
            // fusionne cache + nouveaux) — et non le nombre de codes tentés,
            // qui surestimait le succès en cas d'erreur transitoire.
            'fetched' => max(0, count($result) - $enCache),
        ];
    }

    /**
     * Purge les contours d'outre-mer (97/98) incohérents déjà en cache
     * (artefact Admin Express local : géométrie de métropole) : le contour
     * passe à null et sera re-fetché depuis l'API au prochain passage.
     *
     * @param  array<int, string>|null  $codes  null = tous les codes 97/98 en cache
     * @return array{examines: int, purges: int}
     */
    public function purgerContoursIncoherents(?array $codes = null): array
    {
        $query = GeoCache::query()->whereNotNull('contour');
        if ($codes === null) {
            $query->where(fn ($q) => $q->where('code_geographique', 'like', '97%')
                ->orWhere('code_geographique', 'like', '98%'));
        } else {
            $query->whereIn('code_geographique', $codes);
        }

        $examines = 0;
        $purges = 0;
        foreach ($query->get(['code_geographique', 'contour']) as $g) {
            $examines++;
            $geometry = is_array($g->contour) ? $g->contour : null;
            if ($geometry !== null && ! $this->geometrieCoherente($g->code_geographique, $geometry)) {
                $g->contour = null;
                $g->save();
                $purges++;
            }
        }

        return ['examines' => $examines, 'purges' => $purges];
    }

    /**
     * Import de masse depuis un GeoJSON Admin Express local (ex.
     * data/inpn-data/admin-express/a-com2025.geojson) : AUCUN appel à
     * l'API. Seuls les codes utilisés par les projets (table communes)
     * sont stockés, pour ne pas gonfler le cache des 35 000 communes.
     *
     * @param  array<int, string>|null  $codesVoulus  null = tous les codes des projets
     * @return array{lus: int, importes: int, ignores: int, exemple_proprietes: array<int, string>|null}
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
        // Normalisation casse : « 2a » (fichier) == « 2A » (base).
        $voulus = array_fill_keys(array_map(
            fn (string $c) => strtoupper($c),
            $voulus
        ), true);

        $lus = $importes = $ignores = 0;
        $exempleProprietes = null;
        $batch = [];
        foreach ($this->geojsonFeatures($file) as $feature) {
            $lus++;
            if ($exempleProprietes === null) {
                $exempleProprietes = array_keys($feature['properties']);
            }
            $code = $this->codeDepuisProprietes($feature['properties']);
            if ($code === null || ! isset($voulus[$code])) {
                $ignores++;

                continue;
            }
            $geometry = $this->geometrieValide($feature['geometry']);
            if ($geometry === null || ! $this->geometrieCoherente($code, $geometry)) {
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

        return [
            'lus' => $lus,
            'importes' => $importes,
            'ignores' => $ignores,
            // Diagnostic si aucun code ne correspond (mauvais millésime…) :
            // clés des propriétés de la première feature lue.
            'exemple_proprietes' => $importes === 0 && $lus > 0 ? $exempleProprietes : null,
        ];
    }

    /**
     * Code INSEE dans les propriétés d'une feature GeoJSON, selon le
     * millésime Admin Express : « codgeo » (CARTO), « code » (geo.api.gouv.fr),
     * « code_insee », « insee »… Fallback : scan insensible à la casse.
     *
     * @param  array<string, mixed>  $props
     */
    private function codeDepuisProprietes(array $props): ?string
    {
        foreach (['codgeo', 'code', 'code_insee', 'insee', 'codeInsee', 'code_commune'] as $cle) {
            if (isset($props[$cle]) && is_string($props[$cle]) && preg_match('/^[0-9A-Za-z]{5}$/', $props[$cle]) === 1) {
                return strtoupper($props[$cle]);
            }
        }
        foreach ($props as $cle => $valeur) {
            $cleMin = strtolower((string) $cle);
            if ((str_contains($cleMin, 'codgeo') || str_contains($cleMin, 'insee'))
                && is_string($valeur) && preg_match('/^[0-9A-Za-z]{5}$/', $valeur) === 1) {
                return strtoupper($valeur);
            }
        }

        return null;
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

    /**
     * Bounding box (WGS84) de la France métropolitaine + Corse. Toute
     * géométrie entièrement contenue dedans est incohérente pour un code
     * INSEE d'outre-mer (97/98) : les exports Admin Express locaux
     * (a-com2025/a-com2026) associent à ces codes des géométries de
     * métropole — jamais importées ni mises en cache.
     */
    private const BOX_METRO = ['lonMin' => -6.0, 'lonMax' => 10.0, 'latMin' => 41.0, 'latMax' => 51.5];

    /**
     * Cohérence géographique entre le code INSEE et la géométrie reçue
     * (API ou fichier Admin Express). Seuls les codes d'outre-mer (97/98)
     * sont contrôlés : une géométrie entièrement dans la bounding box
     * métropole pour ces codes est un artefact de la source, pas un
     * contour réel.
     *
     * @param  array{type: string, coordinates: mixed}  $geometry
     */
    private function geometrieCoherente(string $code, array $geometry): bool
    {
        $dept = strtoupper(substr($code, 0, 2));
        if ($dept !== '97' && $dept !== '98') {
            return true;
        }

        [$lonMin, $lonMax, $latMin, $latMax] = $this->bornes($geometry['coordinates']);
        if ($lonMin === null || $latMin === null) {
            return false;
        }

        $dansMetro = $lonMin >= self::BOX_METRO['lonMin'] && $lonMax <= self::BOX_METRO['lonMax']
            && $latMin >= self::BOX_METRO['latMin'] && $latMax <= self::BOX_METRO['latMax'];

        return ! $dansMetro;
    }

    /**
     * Bornes [lonMin, lonMax, latMin, latMax] d'une géométrie GeoJSON
     * (valeurs null si aucun point trouvé).
     *
     * @return array{0: ?float, 1: ?float, 2: ?float, 3: ?float}
     */
    private function bornes(mixed $coordinates): array
    {
        $minLon = $maxLon = $minLat = $maxLat = null;
        $walk = function (mixed $c) use (&$walk, &$minLon, &$maxLon, &$minLat, &$maxLat): void {
            if (! is_array($c) || $c === []) {
                return;
            }
            if (is_numeric($c[0] ?? null) && is_numeric($c[1] ?? null)) {
                $lon = (float) $c[0];
                $lat = (float) $c[1];
                $minLon = $minLon === null ? $lon : min($minLon, $lon);
                $maxLon = $maxLon === null ? $lon : max($maxLon, $lon);
                $minLat = $minLat === null ? $lat : min($minLat, $lat);
                $maxLat = $maxLat === null ? $lat : max($maxLat, $lat);

                return;
            }
            foreach ($c as $sub) {
                $walk($sub);
            }
        };
        $walk($coordinates);

        return [$minLon, $maxLon, $minLat, $maxLat];
    }
}

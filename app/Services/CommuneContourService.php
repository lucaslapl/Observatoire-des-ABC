<?php

namespace App\Services;

use App\Models\GeoCache;
use Illuminate\Support\Facades\Http;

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

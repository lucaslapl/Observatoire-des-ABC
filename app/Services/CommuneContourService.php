<?php

namespace App\Services;

use App\Models\GeoCache;
use Illuminate\Support\Facades\Http;

/**
 * Contour GeoJSON des communes pour la mini-carte des fiches ABC.
 *
 * Source : geo.api.gouv.fr (`?format=geojson&geometry=contour`, contour
 * simplifié Admin Express, quelques Ko par commune). Mis en cache
 * durablement dans geo_cache (colonne JSON `contour`) : une seule requête
 * par code INSEE, comme le géocodage.
 *
 * Les échecs (réseau, code inconnu) ne sont PAS mis en cache et renvoient
 * null : le prochain appel retentera, aucun blacklistage à tort.
 */
class CommuneContourService
{
    /**
     * Géométrie GeoJSON (Polygon ou MultiPolygon) de la commune, ou null
     * si indisponible.
     *
     * @return array{type: string, coordinates: mixed}|null
     */
    public function contour(string $code): ?array
    {
        $cached = GeoCache::find($code);
        if ($cached && is_array($cached->contour)) {
            return $cached->contour;
        }

        $res = Http::acceptJson()
            ->withHeaders(['User-Agent' => config('abc.user_agent')])
            ->get("https://geo.api.gouv.fr/communes/{$code}", [
                'format' => 'geojson',
                'geometry' => 'contour',
            ]);

        if (! $res->successful()) {
            return null;
        }

        $geometry = $res->json('geometry');
        if (! is_array($geometry)
            || ! isset($geometry['type'], $geometry['coordinates'])
            || ! in_array($geometry['type'], ['Polygon', 'MultiPolygon'], true)) {
            return null;
        }

        GeoCache::updateOrCreate(
            ['code_geographique' => $code],
            ['contour' => $geometry],
        );

        return $geometry;
    }
}

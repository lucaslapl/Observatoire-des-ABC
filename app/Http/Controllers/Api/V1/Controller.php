<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\ApiCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

abstract class Controller extends \App\Http\Controllers\Controller
{
    /**
     * Négociation de format : paramètre format=geojson|json, sinon l'en-tête
     * Accept (application/geo+json). JSON par défaut.
     *
     * Délègue à ApiCache::representation — source unique de vérité, aussi
     * utilisée dans la clé de cache (M25) : la représentation fait partie
     * de la clé pour qu'un GET geo+json ne serve jamais l'entrée d'un GET
     * json (et inversement).
     */
    protected function wantsGeoJson(Request $request): bool
    {
        return ApiCache::representation($request) === 'geojson';
    }

    protected function json(array $payload, bool $geojson = false): JsonResponse
    {
        return response()->json($payload)->header(
            'Content-Type',
            $geojson ? 'application/geo+json' : 'application/json'
        );
    }
}

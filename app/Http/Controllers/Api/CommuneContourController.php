<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CommuneContourService;

class CommuneContourController extends Controller
{
    /**
     * Contour GeoJSON d'une commune (mini-carte des fiches ABC).
     * `contour` vaut null si le code est inconnu ou temporairement
     * indisponible : le front retombe alors sur les seules pastilles.
     */
    public function show(string $code, CommuneContourService $service): array
    {
        return [
            'code' => $code,
            'contour' => $service->contour($code),
        ];
    }
}

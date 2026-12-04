<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Projet;
use App\Services\CommuneContourService;
use Illuminate\Http\JsonResponse;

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

    /**
     * Tous les contours du périmètre d'un projet, indexés par code INSEE,
     * en UNE requête (mini-carte des fiches ABC) : le cache serveur est lu
     * d'abord, seuls les codes manquants partent en pool de 12 workers.
     *
     * @return array{projet: string, contours: array<string, array>}|JsonResponse
     */
    public function projet(string $id, CommuneContourService $service): array|JsonResponse
    {
        $projet = Projet::find($id);
        if (! $projet) {
            return response()->json(['error' => 'Projet introuvable'], 404);
        }

        $codes = $projet->communes()
            ->whereNotNull('code_geographique')
            ->where('code_geographique', '!=', '')
            ->pluck('code_geographique')
            ->all();

        return [
            'projet' => $id,
            'contours' => $service->contours($codes),
        ];
    }
}

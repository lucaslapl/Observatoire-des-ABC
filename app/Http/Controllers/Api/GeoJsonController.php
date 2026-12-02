<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Commune;
use App\Models\Projet;
use App\Models\User;
use App\Services\GeoJsonService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class GeoJsonController extends Controller
{
    /**
     * GeoJSON public (~4 Mo). Le jeu de données ne change qu'au collect
     * mensuel ou après une vérification : on sert un ETag dérivé de l'état
     * des tables et un 304 immédiat si l'ETag correspond.
     *
     * Fenêtre navigateur courte (60 s) : le tooltip crédite les auteurs
     * des ABC issus de propositions, et le basculement d'anonymat d'un
     * compte doit être respecté vite — l'ETag inclut donc aussi l'état de
     * la table users, sinon une simple revalidation répondrait 304 et le
     * navigateur garderait le nom affiché.
     */
    public function index(GeoJsonService $service, Request $request): Response
    {
        $etag = $this->etag();

        if (trim((string) $request->header('if-none-match')) === $etag) {
            return response()->noContent(304)
                ->setEtag($etag)
                ->header('Cache-Control', 'public, max-age=60');
        }

        return response()->json($service->buildGeoJson())
            ->setEtag($etag)
            ->header('Cache-Control', 'public, max-age=60');
    }

    private function etag(): string
    {
        return '"'.md5(implode('|', [
            Projet::max('updated_at'),
            Projet::count(),
            Commune::max('updated_at'),
            Commune::count(),
            User::max('updated_at'),
            User::count(),
        ])).'"';
    }
}

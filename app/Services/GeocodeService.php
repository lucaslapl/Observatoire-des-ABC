<?php

namespace App\Services;

use App\Models\Commune;
use App\Models\GeoCache;
use App\Support\ApiCache;
use App\Support\MassUpdate;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Géocodage via geo.api.gouv.fr avec cache (équivalent de src/geocode.ts).
 * Outre-mer non couvert → lon=0, lat=0 (conservé tel quel pour la parité du
 * filtre « géolocalisé »).
 *
 * La même requête apporte la démographie du code INSEE : population
 * (populations légales, recensement INSEE) et superficie (IGN Admin Express,
 * hectares côté API, stockée en km²).
 * Les valeurs sont durables dans geo_cache puis dénormalisées sur communes,
 * comme les coordonnées.
 */
class GeocodeService
{
    public function enrichGeocoding(): array
    {
        $rows = Commune::query()
            ->select('code_geographique')
            ->distinct()
            ->whereNotNull('code_geographique')
            ->where('code_geographique', '!=', '')
            ->get();

        $cached = GeoCache::all()->keyBy('code_geographique');

        $toFetch = [];
        foreach ($rows as $r) {
            $g = $cached->get($r->code_geographique);
            // Codes jamais géocodés, ou géocodés avant l'ajout des colonnes
            // démographiques (population absente du cache) : récupérés une
            // fois pour obtenir population et superficie. Les codes inconnus
            // de l'API (lon=0, lat=0) ne sont pas retentés.
            if ($g === null
                || ($g->population === null && ($g->lon != 0 || $g->lat != 0))) {
                $toFetch[] = $r->code_geographique;
            }
        }

        $stats = $this->fetchParallel($toFetch);

        // Préchauffage des contours (mini-carte des fiches) : uniquement
        // les codes dont le contour manque partent en requête (pool de 12),
        // le collect ne bombarde jamais l'API amont.
        $contours = app(CommuneContourService::class)->prechauffer(
            $rows->pluck('code_geographique')->all()
        );

        // M42 : le cache est rechargé EN UNE requête après les fetchs (au
        // lieu d'un GeoCache::find() par code) et la dénormalisation sur
        // `communes` part en écritures groupées (au lieu d'un UPDATE par
        // code) — des dizaines de milliers de lignes en quelques requêtes.
        $cached = GeoCache::all()->keyBy('code_geographique');

        $ecritures = [];
        foreach ($rows as $r) {
            $g = $cached->get($r->code_geographique);
            if ($g && ($g->lon || $g->lat)) {
                $ecritures[] = [
                    'code_geographique' => $r->code_geographique,
                    'lon' => $g->lon,
                    'lat' => $g->lat,
                    'population' => $g->population,
                    'surface_km2' => $g->surface_km2,
                ];
            }
        }

        MassUpdate::executer(
            'communes',
            ['code_geographique'],
            ['lon', 'lat', 'population', 'surface_km2'],
            $ecritures,
            [
                'code_geographique' => 'text',
                'lon' => 'double precision',
                'lat' => 'double precision',
                'population' => 'integer',
                'surface_km2' => 'double precision',
            ],
        );

        // Géocodage écrit en masse (sans observateurs) : invalidation
        // explicite du cache applicatif de l'API v1.
        ApiCache::invalidate();

        return [
            'distinct' => $rows->count(),
            'fetched' => count($toFetch),
            // Sémantique inchangée : nombre de codes distincts géocodés.
            'updated' => count($ecritures),
            'contours' => $contours,
            // C12 : erreurs transitoires (429/5xx/réseau) — rien n'a été
            // écrit pour ces codes, ils seront retentés au prochain passage.
            'echecs' => $stats['echecs'],
            'inconnus' => $stats['inconnus'],
        ];
    }

    /**
     * Détail d'une commune par code INSEE (propositions d'ABC manquants,
     * ajouts au périmètre) : nom, coordonnées, démographie et découpage
     * administratif. Les coordonnées sont mises en cache dans geo_cache
     * comme le collect : le prochain enrichGeocoding ne re-requêtera pas
     * le code.
     *
     * M24/M46 : le résultat DISTINGUE trois cas, car les appelants ne
     * doivent jamais publier une commune fictive ni écrire sur une
     * indisponibilité amont :
     * - « ok » : commune trouvée (coordonnées éventuellement 0/0 pour un
     *   territoire sans centre, ex. certaines collectivités d'outre-mer) ;
     * - « inconnu » : vraie 404, le code n'existe pas dans le référentiel
     *   → l'appelant REFUSE la proposition (rien n'est écrit) ;
     * - « indisponible » : 429/5xx/erreur réseau → l'appelant AVORTE sans
     *   écriture et invite à réessayer (erreur transitoire).
     *
     * @return array{statut: 'ok'|'inconnu'|'indisponible', nom: ?string, lon: float, lat: float, population: ?int, surface_km2: ?float, departement: ?string, region: ?string, epci: ?string}
     */
    public function communeDetail(string $code): array
    {
        $vide = [
            'nom' => null, 'lon' => 0.0, 'lat' => 0.0, 'population' => null,
            'surface_km2' => null, 'departement' => null, 'region' => null, 'epci' => null,
        ];

        try {
            $res = Http::acceptJson()
                ->withHeaders(['User-Agent' => config('abc.user_agent')])
                ->timeout(10)
                ->get("https://geo.api.gouv.fr/communes/{$code}", [
                    'fields' => 'name,centre,population,surface,codeDepartement,codeRegion,codeEpci',
                ]);
        } catch (ConnectionException) {
            // M46 : timeout/réseau ne doit plus produire une 500 — c'est une
            // indisponibilité transitoire, l'appelant avorte sans écriture.
            return ['statut' => 'indisponible'] + $vide;
        }

        if ($res->status() === 404) {
            // Code réellement inconnu du référentiel : l'appelant refuse.
            return ['statut' => 'inconnu'] + $vide;
        }

        if (! $res->successful()) {
            // 429 / 5xx : transitoire, rien n'est écrit (ni ici ni dans
            // geo_cache — un marquage 0/0 blacklisterait le code à tort).
            return ['statut' => 'indisponible'] + $vide;
        }

        $j = $res->json();
        $updates = ['lon' => 0, 'lat' => 0];
        if (isset($j['centre']['coordinates'])) {
            $updates['lon'] = $j['centre']['coordinates'][0];
            $updates['lat'] = $j['centre']['coordinates'][1];
        }
        if (isset($j['name'])) {
            $updates['name'] = $j['name'];
        }
        $population = null;
        if (isset($j['population'])) {
            $population = (int) $j['population'];
            $updates['population'] = $population;
        }
        $surfaceKm2 = null;
        if (isset($j['surface'])) {
            $surfaceKm2 = round(((float) $j['surface']) / 100, 2);
            $updates['surface_km2'] = $surfaceKm2;
        }
        GeoCache::updateOrCreate(
            ['code_geographique' => $code],
            $updates,
        );

        return ['statut' => 'ok'] + [
            'nom' => $j['name'] ?? $j['nom'] ?? null,
            'lon' => (float) $updates['lon'],
            'lat' => (float) $updates['lat'],
            'population' => $population,
            'surface_km2' => $surfaceKm2,
            'departement' => $j['codeDepartement'] ?? null,
            'region' => $j['codeRegion'] ?? null,
            'epci' => $j['codeEpci'] ?? null,
        ];
    }

    /**
     * Récupération avec un pool de 12 workers (équivalent de CONCURRENCY = 12).
     *
     * C12 : la sentinelle lon=0/lat=0 n'est écrite que pour une VRAIE 404
     * (code inconnu de l'API). Toute erreur transitoire (429, 5xx, réseau)
     * n'écrit RIEN : un marquage 0/0 blacklisterait le code à tort et le
     * filtre de nouvelle tentative ne le retenterait plus jamais.
     *
     * @return array{ok: int, inconnus: int, echecs: int}
     */
    private function fetchParallel(array $codes): array
    {
        $stats = ['ok' => 0, 'inconnus' => 0, 'echecs' => 0];
        $chunks = array_chunk($codes, 12);
        foreach ($chunks as $chunk) {
            $responses = Http::pool(fn ($pool) => array_map(
                fn ($code) => $pool->acceptJson()
                    ->withHeaders(['User-Agent' => config('abc.user_agent')])
                    ->get("https://geo.api.gouv.fr/communes/{$code}?fields=centre,name,population,surface"),
                $chunk,
            ));

            foreach ($chunk as $i => $code) {
                $res = $responses[$i] ?? null;
                // Erreur réseau transitoire : le pool renvoie l'exception à la
                // place de la réponse. On n'écrit rien — un marquage lon=0/lat=0
                // blacklisterait le code à tort, le prochain passage retentera.
                if ($res instanceof \Throwable) {
                    $stats['echecs']++;

                    continue;
                }
                if ($res && $res->successful()) {
                    $j = $res->json();
                    $updates = ['lon' => 0, 'lat' => 0];
                    if (isset($j['centre']['coordinates'])) {
                        $updates['lon'] = $j['centre']['coordinates'][0];
                        $updates['lat'] = $j['centre']['coordinates'][1];
                    }
                    if (isset($j['name'])) {
                        $updates['name'] = $j['name'];
                    }
                    if (isset($j['population'])) {
                        $updates['population'] = (int) $j['population'];
                    }
                    // L'API exprime la surface en hectares.
                    if (isset($j['surface'])) {
                        $updates['surface_km2'] = round(((float) $j['surface']) / 100, 2);
                    }
                    GeoCache::updateOrCreate(
                        ['code_geographique' => $code],
                        $updates,
                    );
                    $stats['ok']++;
                } elseif ($res && $res->status() === 404) {
                    // Code réellement inconnu de l'API : sentinelle 0/0
                    // assumée (ce code ne sera pas retenté).
                    GeoCache::updateOrCreate(
                        ['code_geographique' => $code],
                        ['lon' => 0, 'lat' => 0],
                    );
                    $stats['inconnus']++;
                } else {
                    // 429 / 5xx / toute autre erreur transitoire : on n'écrit
                    // RIEN, le code sera retenté au prochain passage (C12).
                    $stats['echecs']++;
                }
            }
        }

        return $stats;
    }
}

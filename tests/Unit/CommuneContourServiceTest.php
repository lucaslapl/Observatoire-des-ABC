<?php

namespace Tests\Unit;

use App\Models\Commune;
use App\Models\GeoCache;
use App\Models\Projet;
use App\Services\CommuneContourService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CommuneContourServiceTest extends TestCase
{
    use DatabaseMigrations;

    private function geometry(): array
    {
        return [
            'type' => 'Polygon',
            'coordinates' => [[[6.1, 48.6], [6.2, 48.6], [6.2, 48.7], [6.1, 48.7], [6.1, 48.6]]],
        ];
    }

    public function test_retourne_et_cache_le_contour_depuis_api(): void
    {
        Http::fake([
            'geo.api.gouv.fr/communes/54395*' => Http::response([
                'type' => 'Feature',
                'geometry' => $this->geometry(),
                'properties' => ['code' => '54395', 'nom' => 'Nancy'],
            ]),
        ]);

        $contour = app(CommuneContourService::class)->contour('54395');

        $this->assertSame('Polygon', $contour['type']);
        $this->assertSame($this->geometry()['coordinates'], $contour['coordinates']);

        $cache = GeoCache::find('54395');
        $this->assertSame('Polygon', $cache->contour['type']);
        Http::assertSentCount(1);
    }

    public function test_lecture_dans_le_cache_sans_appel_api(): void
    {
        GeoCache::create([
            'code_geographique' => '54395',
            'lon' => 6.18,
            'lat' => 48.69,
            'contour' => $this->geometry(),
        ]);
        Http::fake();

        $contour = app(CommuneContourService::class)->contour('54395');

        $this->assertSame('Polygon', $contour['type']);
        Http::assertNothingSent();
    }

    public function test_code_inconnu_renvoie_null_sans_cache(): void
    {
        Http::fake([
            'geo.api.gouv.fr/communes/00000*' => Http::response('Not Found', 404),
        ]);

        $this->assertNull(app(CommuneContourService::class)->contour('00000'));
        $this->assertNull(GeoCache::find('00000')?->contour);
    }

    public function test_reponse_sans_geometrie_valide_renvoie_null(): void
    {
        Http::fake([
            'geo.api.gouv.fr/communes/54395*' => Http::response([
                'type' => 'Feature',
                'geometry' => null,
                'properties' => [],
            ]),
        ]);

        $this->assertNull(app(CommuneContourService::class)->contour('54395'));
        $this->assertNull(GeoCache::find('54395')?->contour);
    }

    public function test_contours_en_batch_ne_requete_que_les_codes_manquants(): void
    {
        GeoCache::create([
            'code_geographique' => '54395',
            'lon' => 6.18,
            'lat' => 48.69,
            'contour' => $this->geometry(),
        ]);
        Http::fake([
            'geo.api.gouv.fr/communes/21231*' => Http::response([
                'type' => 'Feature',
                'geometry' => $this->geometry(),
                'properties' => ['codgeo' => '21231'],
            ]),
        ]);

        $contours = app(CommuneContourService::class)->contours(['54395', '21231']);

        // PHP transtype les clés numériques en entiers : comparaison non stricte.
        $this->assertEquals(['54395', '21231'], array_keys($contours));
        $this->assertSame('Polygon', $contours['21231']['type']);
        // Un seul appel amont : 54395 était déjà en cache.
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/communes/21231'));
    }

    public function test_prechauffer_ne_retourne_que_les_codes_sans_contour(): void
    {
        GeoCache::create([
            'code_geographique' => '54395',
            'lon' => 6.18,
            'lat' => 48.69,
            'contour' => $this->geometry(),
        ]);
        Http::fake([
            'geo.api.gouv.fr/communes/21231*' => Http::response([
                'type' => 'Feature',
                'geometry' => $this->geometry(),
                'properties' => ['codgeo' => '21231'],
            ]),
            'geo.api.gouv.fr/communes/00000*' => Http::response('Not Found', 404),
        ]);

        $result = app(CommuneContourService::class)->prechauffer(['54395', '21231', '00000']);

        $this->assertSame(3, $result['total']);
        $this->assertSame(1, $result['en_cache']);
        $this->assertSame(2, $result['fetched']);
        $this->assertSame('Polygon', GeoCache::find('21231')->contour['type']);
        // 00000 inconnu de l'API : non mis en cache, retenté au prochain passage.
        $this->assertNull(GeoCache::find('00000')?->contour);
    }

    public function test_commande_abc_contours_prechauffe_les_codes_des_projets(): void
    {
        Projet::create([
            'id' => 'abc-contours-cmd',
            'nom' => 'ABC Contours Cmd',
            'statut' => 'en_cours',
            'source' => 'datagouv',
        ]);
        Commune::create([
            'projet_id' => 'abc-contours-cmd',
            'code_geographique' => '21231',
            'libelle_geographique' => 'Dijon',
        ]);
        Http::fake([
            'geo.api.gouv.fr/communes/21231*' => Http::response([
                'type' => 'Feature',
                'geometry' => $this->geometry(),
                'properties' => ['codgeo' => '21231'],
            ]),
        ]);

        $this->artisan('abc:contours')->assertSuccessful();

        $this->assertSame('Polygon', GeoCache::find('21231')->contour['type']);
    }

    public function test_import_depuis_geojson_admin_express_sans_appel_api(): void
    {
        Projet::create([
            'id' => 'abc-import',
            'nom' => 'ABC Import',
            'statut' => 'en_cours',
            'source' => 'datagouv',
        ]);
        Commune::create([
            'projet_id' => 'abc-import',
            'code_geographique' => '21231',
            'libelle_geographique' => 'Dijon',
        ]);
        Commune::create([
            'projet_id' => 'abc-import',
            'code_geographique' => '54395',
            'libelle_geographique' => 'Nancy',
        ]);

        $geojson = json_encode([
            'type' => 'FeatureCollection',
            'features' => [
                [
                    'type' => 'Feature',
                    'properties' => ['codgeo' => '21231', 'nom' => 'Dijon'],
                    'geometry' => $this->geometry(),
                ],
                [
                    'type' => 'Feature',
                    'properties' => ['codgeo' => '99999', 'nom' => 'Commune hors projet'],
                    'geometry' => $this->geometry(),
                ],
                [
                    // Autre nommage possible selon le millésime (code_insee).
                    'type' => 'Feature',
                    'properties' => ['code_insee' => '54395', 'nom' => 'Nancy'],
                    'geometry' => $this->geometry(),
                ],
            ],
        ]);
        $file = tempnam(sys_get_temp_dir(), 'com').'.geojson';
        file_put_contents($file, $geojson);
        Http::fake();

        try {
            $r = app(CommuneContourService::class)->importerDepuisGeojson($file);
        } finally {
            unlink($file);
        }

        // Seuls les codes utilisés par un projet sont importés ; les deux
        // noms de propriété (codgeo, code_insee) sont reconnus.
        $this->assertSame(3, $r['lus']);
        $this->assertSame(2, $r['importes']);
        $this->assertSame('Polygon', GeoCache::find('21231')->contour['type']);
        $this->assertSame('Polygon', GeoCache::find('54395')->contour['type']);
        $this->assertNull(GeoCache::find('99999'));
        Http::assertNothingSent();
    }

    public function test_import_diagnostic_si_aucun_code_reconnu(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'com').'.geojson';
        file_put_contents($file, json_encode([
            'type' => 'FeatureCollection',
            'features' => [
                [
                    'type' => 'Feature',
                    'properties' => ['id_ign' => 'XXXXX', 'nom' => 'Sans code INSEE'],
                    'geometry' => $this->geometry(),
                ],
            ],
        ]));

        try {
            $r = app(CommuneContourService::class)->importerDepuisGeojson($file, ['21231']);
        } finally {
            unlink($file);
        }

        $this->assertSame(0, $r['importes']);
        $this->assertSame(['id_ign', 'nom'], $r['exemple_proprietes']);
    }
}

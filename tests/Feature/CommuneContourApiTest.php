<?php

namespace Tests\Feature;

use App\Models\Commune;
use App\Models\GeoCache;
use App\Models\Projet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CommuneContourApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_contour_sert_la_geometrie_et_la_met_en_cache(): void
    {
        $geometry = [
            'type' => 'MultiPolygon',
            'coordinates' => [[[[6.1, 48.6], [6.2, 48.6], [6.2, 48.7], [6.1, 48.6]]]],
        ];
        Http::fake([
            'geo.api.gouv.fr/communes/54395*' => Http::response([
                'type' => 'Feature',
                'geometry' => $geometry,
                'properties' => ['code' => '54395'],
            ]),
        ]);

        $response = $this->getJson('/api/communes/54395/contour');

        $response->assertOk()
            ->assertJsonPath('code', '54395')
            ->assertJsonPath('contour.type', 'MultiPolygon');
        $this->assertSame('MultiPolygon', GeoCache::find('54395')->contour['type']);
    }

    public function test_contour_indisponible_renvoie_null(): void
    {
        Http::fake([
            'geo.api.gouv.fr/communes/00000*' => Http::response('Not Found', 404),
        ]);

        $this->getJson('/api/communes/00000/contour')
            ->assertOk()
            ->assertJsonPath('contour', null);
    }

    public function test_code_invalide_est_rejete(): void
    {
        $this->getJson('/api/communes/trop-long-pour-un-insee/contour')->assertNotFound();
    }

    public function test_contours_batch_du_perimetre_d_un_projet(): void
    {
        $projet = Projet::create([
            'id' => 'abc-batch',
            'nom' => 'ABC Batch',
            'statut' => 'en_cours',
            'source' => 'datagouv',
        ]);
        Commune::create(['projet_id' => 'abc-batch', 'code_geographique' => '54395', 'libelle_geographique' => 'Nancy', 'lon' => 6.18, 'lat' => 48.69]);
        Commune::create(['projet_id' => 'abc-batch', 'code_geographique' => '21231', 'libelle_geographique' => 'Dijon', 'lon' => 5.04, 'lat' => 47.32]);
        GeoCache::create([
            'code_geographique' => '54395',
            'lon' => 6.18,
            'lat' => 48.69,
            'contour' => ['type' => 'Polygon', 'coordinates' => [[[6.1, 48.6], [6.2, 48.6], [6.2, 48.7], [6.1, 48.6]]]],
        ]);
        $geometry = ['type' => 'Polygon', 'coordinates' => [[[5.0, 47.3], [5.1, 47.3], [5.1, 47.4], [5.0, 47.3]]]];
        Http::fake([
            'geo.api.gouv.fr/communes/21231*' => Http::response([
                'type' => 'Feature',
                'geometry' => $geometry,
                'properties' => ['code' => '21231'],
            ]),
        ]);

        $response = $this->getJson('/api/projets/abc-batch/contours');

        $response->assertOk()
            ->assertJsonPath('projet', 'abc-batch')
            ->assertJsonPath('contours.54395.type', 'Polygon')
            ->assertJsonPath('contours.21231.type', 'Polygon');
        // Seul le code manquant a partir en requête amont.
        Http::assertSentCount(1);
    }

    public function test_contours_batch_projet_inconnu_renvoie_404(): void
    {
        $this->getJson('/api/projets/abc-inconnu/contours')->assertNotFound();
    }
}

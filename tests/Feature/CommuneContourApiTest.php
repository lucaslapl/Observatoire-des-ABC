<?php

namespace Tests\Feature;

use App\Models\GeoCache;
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
}

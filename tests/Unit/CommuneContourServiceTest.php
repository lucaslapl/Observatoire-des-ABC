<?php

namespace Tests\Unit;

use App\Models\GeoCache;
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
}

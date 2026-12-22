<?php

namespace Tests\Feature;

use App\Collectors\DatagouvCollector;
use App\Models\SourceRevision;
use App\Services\DownloadService;
use App\Services\SourceRevisionService;
use App\Services\StatsService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * M36 — la fraîcheur affichée dans /api/meta suit la révision réellement
 * ingérée (last_modified data.gouv persisté au collect), plus la date
 * pinnée de config.
 */
class SourceRevisionTest extends TestCase
{
    use DatabaseMigrations;

    private string $cacheDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cacheDir = sys_get_temp_dir().'/abc-src-rev-'.uniqid();
        mkdir($this->cacheDir, 0777, true);
        config(['abc.cache_dir' => $this->cacheDir]);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->cacheDir.'/*') ?: []);
        rmdir($this->cacheDir);
        parent::tearDown();
    }

    public function test_m36_dates_fusionnent_persiste_et_pinne(): void
    {
        $service = app(SourceRevisionService::class);

        // Sans persistance : dates pinnées de config.
        $this->assertSame(config('abc.source_dates'), $service->dates());

        $service->enregistrer('datagouv', [
            'url' => 'https://static.data.gouv.fr/r/20260912/atlas-biodiversite.csv',
            'date' => '2026-09-12',
            'resolue' => true,
        ]);

        $dates = $service->dates();
        $this->assertSame('2026-09-12', $dates['data.gouv']);
        // Les autres clés restent pinnées, structure inchangée.
        $this->assertSame('2022-12-06', $dates['wayback']);
        $this->assertSame(array_keys(config('abc.source_dates')), array_keys($dates));
    }

    public function test_m36_repli_ne_persiste_rien(): void
    {
        $service = app(SourceRevisionService::class);

        $service->enregistrer('datagouv', [
            'url' => config('abc.sources.datagouv'),
            'date' => null,
            'resolue' => false,
        ]);

        $this->assertNull(SourceRevision::find('data.gouv'));
        $this->assertSame(config('abc.source_dates'), $service->dates());
    }

    public function test_m36_date_inconnue_n_ecrase_pas_la_date_connue(): void
    {
        $service = app(SourceRevisionService::class);
        $service->enregistrer('datagouv', ['url' => 'https://x/1.csv', 'date' => '2026-09-12', 'resolue' => true]);

        // Résolution réussie mais sans last_modified exploitable.
        $service->enregistrer('datagouv', ['url' => 'https://x/2.csv', 'date' => null, 'resolue' => true]);

        $revision = SourceRevision::find('data.gouv');
        $this->assertSame('2026-09-12', $revision->date_resource);
        $this->assertSame('https://x/2.csv', $revision->url);
    }

    public function test_m36_cle_sans_mapping_ignoree(): void
    {
        // wayback : archive figée, absente de source_date_keys.
        app(SourceRevisionService::class)->enregistrer('wayback', [
            'url' => 'https://web.archive.org/x.csv',
            'date' => '2026-01-01',
            'resolue' => true,
        ]);

        $this->assertSame(0, SourceRevision::count());
    }

    public function test_m36_collect_persiste_la_revision_reellement_ingeree(): void
    {
        config(['abc.auto_resolve_sources' => true]);
        $url = 'https://static.data.gouv.fr/r/20260912-090102/atlas-biodiversite.csv';

        Http::fake([
            'www.data.gouv.fr/api/1/datasets/atlas-de-la-biodiversite-communale-abc/*' => Http::response([
                'resources' => [
                    ['format' => 'csv', 'url' => $url, 'last_modified' => '2026-09-12T09:01:02+02:00'],
                ],
            ]),
            '*' => Http::response('réseau interdit dans ce test', 500),
        ]);

        // Fixture de cache pour l'URL RÉSOUDAUE (téléchargement évité).
        file_put_contents(
            app(DownloadService::class)->cachePath($url, 'registre ABC (data.gouv)'),
            "index;code_geographique;libelle_geographique;epci;libelle_epci;departement;libelle_departement;region;ept;libelle_petr;code_pnr;libelle_pnr;nom;structure_porteuse;type_de_structure_porteuse;annee_debut;avancement\n".
            "1;11001;Village-Un;;CC Village;11;Aude;11;;;110;PNR Test;ABC de Village-Un;Village-Un;Commune;2020;Fini\n"
        );

        [$projects] = app(DatagouvCollector::class)->collect();

        $this->assertSame(1, $projects);
        $revision = SourceRevision::find('data.gouv');
        $this->assertNotNull($revision);
        $this->assertSame('2026-09-12', $revision->date_resource);
        $this->assertSame($url, $revision->url);
        $this->assertNotNull($revision->ingere_le);

        // /api/meta annonce la fraîcheur réelle, plus la date pinnée.
        $meta = app(StatsService::class)->meta();
        $this->assertSame('2026-09-12', $meta['sources']['data.gouv']);
        $this->assertSame('2022-12-06', $meta['sources']['wayback']);
    }

    public function test_m36_collect_en_repli_garde_la_date_pinne(): void
    {
        config(['abc.auto_resolve_sources' => true]);

        Http::fake([
            'www.data.gouv.fr/api/1/datasets/*' => Http::response(null, 500),
            '*' => Http::response('réseau interdit dans ce test', 500),
        ]);

        // Fixture de cache pour l'URL PINNÉE (repli).
        $pinned = config('abc.sources.datagouv');
        file_put_contents(
            app(DownloadService::class)->cachePath($pinned, 'registre ABC (data.gouv)'),
            "index;code_geographique;libelle_geographique;epci;libelle_epci;departement;libelle_departement;region;ept;libelle_petr;code_pnr;libelle_pnr;nom;structure_porteuse;type_de_structure_porteuse;annee_debut;avancement\n".
            "1;11001;Village-Un;;CC Village;11;Aude;11;;;110;PNR Test;ABC de Village-Un;Village-Un;Commune;2020;Fini\n"
        );

        [$projects] = app(DatagouvCollector::class)->collect();

        $this->assertSame(1, $projects);
        // Repli : aucune révision persistée, /api/meta garde la date pinnée.
        $this->assertNull(SourceRevision::find('data.gouv'));
        $meta = app(StatsService::class)->meta();
        // Clé « data.gouv » contenant un point : accès par tableau, pas par
        // notation pointée de config().
        $this->assertSame(config('abc.source_dates')['data.gouv'], $meta['sources']['data.gouv']);
    }
}

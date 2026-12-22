<?php

namespace Tests\Unit;

use App\Services\DownloadService;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class DownloadServiceTest extends TestCase
{
    private string $cacheDir;

    private const CSV = "col1;col2\na;b\nc;d\ne;f\ng;h\ni;j\nk;l\nm;n\no;p\nq;r\ns;t\nu;v\nw;x\ny;z\na1;b1\nc1;d1\ne1;f1\ng1;h1\ni1;j1\nk1;l1\nm1;n1\no1;p1\nq1;r1\ns1;t1\nu1;v1\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->cacheDir = sys_get_temp_dir().'/abc-cache-test-'.uniqid();
        mkdir($this->cacheDir);
        config(['abc.cache_dir' => $this->cacheDir, 'abc.request_delay_ms' => 0]);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->cacheDir.'/*') ?: []);
        @rmdir($this->cacheDir);
        parent::tearDown();
    }

    public function test_downloads_and_caches_csv(): void
    {
        Http::fake([
            'ex.fr/source.csv' => Http::response(self::CSV, 200, ['Content-Type' => 'text/csv']),
        ]);

        $service = app(DownloadService::class);
        $path = $service->downloadToCache('https://ex.fr/source.csv', 'Test');

        $this->assertSame($service->cachePath('https://ex.fr/source.csv', 'Test'), $path);
        $this->assertFileExists($path);
        // Nom lisible + empreinte de l'URL.
        $this->assertMatchesRegularExpression('/^source\.csv-[0-9a-f]{16}$/', basename($path));
    }

    public function test_second_appel_dans_le_ttl_ne_retelecharge_pas(): void
    {
        Http::fake(['ex.fr/source.csv' => Http::response(self::CSV)]);

        $service = app(DownloadService::class);
        $service->downloadToCache('https://ex.fr/source.csv', 'Test');
        $service->downloadToCache('https://ex.fr/source.csv', 'Test');

        Http::assertSentCount(1);
    }

    public function test_fichier_perime_est_retelecharge(): void
    {
        config(['abc.cache_ttl_hours' => 1]);
        Http::fake([
            'ex.fr/source.csv' => Http::sequence()
                ->push(self::CSV)
                ->push(self::CSV."revision2\n"),
        ]);

        $service = app(DownloadService::class);
        $path = $service->downloadToCache('https://ex.fr/source.csv', 'Test');

        // Le fichier de cache a vieilli de 2 h (> TTL de 1 h).
        touch($path, time() - 7200);

        $this->assertSame($path, $service->downloadToCache('https://ex.fr/source.csv', 'Test'));
        $this->assertStringContainsString('revision2', (string) file_get_contents($path));
        Http::assertSentCount(2);
    }

    public function test_nouvelle_revision_sous_le_meme_nom_de_fichier_est_telechargee(): void
    {
        // C13 : l'OFB republie atlas-biodiversite.csv sous une nouvelle URL
        // (horodatage dans le chemin static.data.gouv.fr). Un cache indexé par
        // le seul nom de fichier servirait l'ancienne révision indéfiniment.
        $ancienne = 'https://static.data.gouv.fr/resources/abc/20260709-081207/atlas-biodiversite.csv';
        $nouvelle = 'https://static.data.gouv.fr/resources/abc/20260820-091500/atlas-biodiversite.csv';

        Http::fake([
            'static.data.gouv.fr/resources/abc/20260709-081207/*' => Http::response(self::CSV),
            'static.data.gouv.fr/resources/abc/20260820-091500/*' => Http::response(self::CSV."revision2\n"),
        ]);

        $service = app(DownloadService::class);
        $pathAncien = $service->downloadToCache($ancienne, 'registre ABC');
        $pathNouveau = $service->downloadToCache($nouvelle, 'registre ABC');

        $this->assertNotSame($pathAncien, $pathNouveau);
        $this->assertStringContainsString('revision2', (string) file_get_contents($pathNouveau));
        $this->assertStringNotContainsString('revision2', (string) file_get_contents($pathAncien));
        Http::assertSentCount(2);
    }

    public function test_deux_sources_au_meme_nom_de_fichier_ne_se_contaminent_pas(): void
    {
        Http::fake([
            'a.fr/export.csv' => Http::response(self::CSV."sourceA\n"),
            'b.fr/export.csv' => Http::response(self::CSV."sourceB\n"),
        ]);

        $service = app(DownloadService::class);
        $pathA = $service->downloadToCache('https://a.fr/export.csv', 'Source A');
        $pathB = $service->downloadToCache('https://b.fr/export.csv', 'Source B');

        $this->assertNotSame($pathA, $pathB);
        $this->assertStringContainsString('sourceA', (string) file_get_contents($pathA));
        $this->assertStringContainsString('sourceB', (string) file_get_contents($pathB));
    }

    public function test_html_response_is_rejected_and_never_cached(): void
    {
        // Régression 2026-10 : archive.org répond 200 avec une page HTML ;
        // une version antérieure la mettait en cache pour toujours.
        $url = 'https://archive.org/abcexport?page&_format=csv';
        Http::fake([
            'archive.org/abcexport*' => Http::response(
                '<!DOCTYPE html><html><head><title>Wayback Machine</title></head><body></body></html>',
                200,
                ['Content-Type' => 'text/html'],
            ),
        ]);

        try {
            app(DownloadService::class)->downloadToCache($url, 'Wayback');
            $this->fail('Une RuntimeException était attendue.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('page HTML', $e->getMessage());
        }

        $this->assertFileDoesNotExist(app(DownloadService::class)->cachePath($url, 'Wayback'));
    }

    public function test_poisoned_cached_file_is_rejected(): void
    {
        $url = 'https://archive.org/abcexport?page&_format=csv';
        $path = app(DownloadService::class)->cachePath($url, 'Wayback');
        file_put_contents($path, str_repeat('<html><head><title>Erreur</title></head></html>', 3));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('page HTML');
        app(DownloadService::class)->downloadToCache($url, 'Wayback');
    }

    public function test_too_short_response_is_rejected(): void
    {
        Http::fake([
            'ex.fr/source.csv' => Http::response('abc', 200),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('trop courte');
        app(DownloadService::class)->downloadToCache('https://ex.fr/source.csv', 'Test');
    }
}

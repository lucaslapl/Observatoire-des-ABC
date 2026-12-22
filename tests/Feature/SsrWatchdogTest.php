<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SsrWatchdogTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        @unlink(storage_path('app/ssr.pid'));
        @unlink(storage_path('app/fake-ssr.pid'));

        // phpunit.xml pose INERTIA_SSR_ENABLED=false : les tests du watchdog
        // l'activent explicitement (le cas « désactivé » a son propre test).
        config([
            'inertia.ssr.enabled' => true,
            'inertia.ssr.node_bin' => '/chemin/inexistant/node',
        ]);
    }

    protected function tearDown(): void
    {
        // Tue les processus éventuellement lancés par les tests (vrai serveur
        // PHP de test, PID dans fake-ssr.pid / ssr.pid).
        foreach ([storage_path('app/fake-ssr.pid'), storage_path('app/ssr.pid')] as $f) {
            if (is_file($f)) {
                $pid = (int) trim((string) file_get_contents($f));
                if ($pid > 0) {
                    function_exists('posix_kill') ? @posix_kill($pid, 9) : exec('kill -9 '.$pid.' 2>/dev/null');
                }
            }
        }

        @unlink(storage_path('app/ssr.pid'));
        @unlink(storage_path('app/fake-ssr.pid'));
        @unlink(storage_path('app/fake-node.sh'));
        @unlink(storage_path('app/fake-ssr-router.php'));
        @unlink(storage_path('logs/ssr.log'));
        putenv('SSR_PORT');

        parent::tearDown();
    }

    public function test_no_relance_quand_le_serveur_repond(): void
    {
        Http::fake([
            '*/health' => Http::response(['status' => 'OK', 'timestamp' => now()->timestamp], 200),
        ]);

        $this->artisan('ssr:watchdog')
            ->expectsOutput('SSR : serveur opérationnel.')
            ->assertExitCode(0);

        $this->assertFileDoesNotExist(storage_path('app/ssr.pid'));
    }

    public function test_m32_desactive_ne_fait_rien(): void
    {
        config(['inertia.ssr.enabled' => false]);

        $this->artisan('ssr:watchdog')
            ->expectsOutput('SSR : rendu serveur désactivé (inertia.ssr.enabled=false) — rien à faire.')
            ->assertExitCode(0);

        $this->assertFileDoesNotExist(storage_path('app/ssr.pid'));
    }

    public function test_m32_relance_en_echec_quand_le_processus_ne_demarre_pas(): void
    {
        // M32 : avant, SSR_NODE_BIN inexistant affichait « processus lancé »
        // avec le code 0 — le SSR restait down sans que personne le sache.
        Http::fake([
            '*/health' => Http::response(status: 503),
        ]);

        $this->artisan('ssr:watchdog')
            ->expectsOutput('SSR : serveur injoignable, relance en cours…')
            ->expectsOutputToContain('ne s\'est pas lancé')
            ->assertExitCode(1);

        // Aucun fichier PID ne doit rester (le processus n'a pas survécu).
        $this->assertFileDoesNotExist(storage_path('app/ssr.pid'));
    }

    public function test_m32_restart_sans_pid_signale_puis_echoue_proprement(): void
    {
        Http::fake([
            '*/health' => Http::response(status: 503),
        ]);

        $this->artisan('ssr:watchdog --restart')
            ->expectsOutput('SSR : aucun fichier PID, rien à arrêter.')
            ->assertExitCode(1);
    }

    public function test_m32_relance_reussie_verifiee_par_health_check(): void
    {
        // Bout en bout réel : un faux « node » qui démarre un vrai serveur
        // HTTP PHP répondant 200 sur /health. Le watchdog doit constater le
        // santé-check OK après lancement et retourner SUCCESS.
        $port = 13987;
        config(['inertia.ssr.url' => "http://127.0.0.1:{$port}"]);

        $router = storage_path('app/fake-ssr-router.php');
        file_put_contents($router, '<?php http_response_code(200); header("Content-Type: application/json"); echo \'{"status":"OK"}\';');

        $script = storage_path('app/fake-node.sh');
        file_put_contents($script, "#!/bin/sh\n"
            .'echo $$ > '.escapeshellarg(storage_path('app/fake-ssr.pid'))."\n"
            .'exec '.escapeshellarg(PHP_BINARY).' -S 127.0.0.1:${SSR_PORT:-13714} '.escapeshellarg($router)."\n");
        chmod($script, 0755);

        config(['inertia.ssr.node_bin' => $script]);

        $this->artisan('ssr:watchdog')
            ->expectsOutput('SSR : serveur injoignable, relance en cours…')
            ->expectsOutputToContain('opérationnel après relance')
            ->assertExitCode(0);

        // Le PID du serveur vivant est enregistré pour le cron suivant.
        $this->assertFileExists(storage_path('app/ssr.pid'));
        $this->assertFileExists(storage_path('app/fake-ssr.pid'));
    }

    public function test_le_port_de_inertia_ssr_url_est_transmis_au_processus_node(): void
    {
        config(['inertia.ssr.url' => 'http://127.0.0.1:15000']);

        $this->artisan('ssr:watchdog')
            ->expectsOutput('SSR : serveur injoignable, relance en cours…')
            ->assertExitCode(1);

        $this->assertSame('15000', getenv('SSR_PORT'));
    }

    public function test_le_port_par_defaut_est_13714(): void
    {
        config(['inertia.ssr.url' => 'http://127.0.0.1:13714']);

        $this->artisan('ssr:watchdog')
            ->expectsOutput('SSR : serveur injoignable, relance en cours…')
            ->assertExitCode(1);

        $this->assertSame('13714', getenv('SSR_PORT'));
    }
}

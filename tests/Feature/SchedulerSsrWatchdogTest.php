<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * M32 : le watchdog SSR n'est planifié que si le SSR est activé
 * (INERTIA_SSR_ENABLED). L'env est lu au boot de l'application (routes/
 * console.php y est chargé) : il est positionné AVANT parent::setUp() puis
 * restauré au tearDown. Le cas « SSR désactivé » est couvert par
 * ReferenceDatasetTest.
 */
class SchedulerSsrWatchdogTest extends TestCase
{
    private string|false $envAvant;

    protected function setUp(): void
    {
        $this->envAvant = getenv('INERTIA_SSR_ENABLED');
        putenv('INERTIA_SSR_ENABLED=true');
        $_ENV['INERTIA_SSR_ENABLED'] = 'true';
        $_SERVER['INERTIA_SSR_ENABLED'] = 'true';
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if ($this->envAvant === false) {
            putenv('INERTIA_SSR_ENABLED');
            unset($_ENV['INERTIA_SSR_ENABLED'], $_SERVER['INERTIA_SSR_ENABLED']);
        } else {
            putenv('INERTIA_SSR_ENABLED='.$this->envAvant);
            $_ENV['INERTIA_SSR_ENABLED'] = $this->envAvant;
            $_SERVER['INERTIA_SSR_ENABLED'] = $this->envAvant;
        }
    }

    public function test_watchdog_planifie_quand_le_ssr_est_actif(): void
    {
        $this->assertTrue(config('inertia.ssr.enabled'));

        Artisan::call('schedule:list');
        $planning = Artisan::output();

        $this->assertStringContainsString('ssr:watchdog', $planning);
    }
}

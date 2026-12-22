<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * M31 : les tâches planifiées en arrière-plan ne doivent jamais échouer en
 * silence — sortie journalisée (pas /dev/null) + alerte onFailure sur code
 * de sortie non nul.
 */
class SchedulerVisibilityTest extends TestCase
{
    public function test_taches_en_arriere_plan_journalisees_et_surveillees(): void
    {
        // Charge routes/console.php : le planning n'est enregistré qu'au
        // bootstrap console (même mécanisme que schedule:list).
        Artisan::call('schedule:list');

        $events = app(Schedule::class)->events();
        $this->assertNotEmpty($events);

        foreach (['abc:backup', 'abc:purger-ip-hash', 'abc:rappel-contributions-attente'] as $commande) {
            $event = null;
            foreach ($events as $e) {
                if (str_contains((string) $e->command, $commande)) {
                    $event = $e;
                    break;
                }
            }
            $this->assertNotNull($event, "Tâche {$commande} absente du planning");

            // Sortie journalisée au lieu de /dev/null.
            $this->assertSame(
                storage_path('logs/scheduler.log'),
                $event->output,
                "Sortie non journalisée pour {$commande}"
            );

            // Alerte onFailure enregistrée (afterCallbacks est protégé).
            $after = new \ReflectionProperty($event, 'afterCallbacks');
            $after->setAccessible(true);
            $this->assertNotEmpty($after->getValue($event), "Pas de onFailure sur {$commande}");
        }
    }
}

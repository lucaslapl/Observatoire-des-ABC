<?php

namespace Tests\Feature;

use App\Models\Projet;
use App\Models\Snapshot;
use App\Services\StatusRecomputeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StatusRecomputeServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_m44_statut_maj_at_suit_le_changement_de_statut(): void
    {
        $projet = Projet::create([
            'id' => 'abc-m44',
            'nom' => 'ABC M44',
            'statut' => 'en_cours',
            'source' => 'data.gouv',
            'annee_debut' => 2020,
            'statut_maj_at' => '2022-06-01 00:00:00',
        ]);
        Snapshot::create([
            'snapshot_date' => '2026-01-01',
            'projet_id' => $projet->id,
            'avancement' => 'Fini',
            'source' => 'data.gouv',
        ]);

        app(StatusRecomputeService::class)->recomputeStatuses();

        $projet->refresh();
        $this->assertSame('termine', $projet->statut);
        // M44 : le <lastmod> du sitemap suit le changement de statut — avant,
        // il restait figé à la date héritée de 2022 indéfiniment.
        $this->assertNotNull($projet->statut_maj_at);
        $this->assertSame(now()->format('Y-m-d'), $projet->statut_maj_at->format('Y-m-d'));
    }

    public function test_m44_statut_inchange_ne_touche_pas_statut_maj_at(): void
    {
        $projet = Projet::create([
            'id' => 'abc-m44-stable',
            'nom' => 'ABC M44 Stable',
            'statut' => 'termine',
            'source' => 'data.gouv',
            'annee_debut' => 2020,
            'statut_maj_at' => '2022-06-01 00:00:00',
        ]);

        app(StatusRecomputeService::class)->recomputeStatuses();

        $projet->refresh();
        $this->assertSame('termine', $projet->statut);
        // Aucun changement de statut : la date héritée est préservée.
        $this->assertSame('2022-06-01', $projet->statut_maj_at->format('Y-m-d'));
    }
}

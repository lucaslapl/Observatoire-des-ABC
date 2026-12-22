<?php

namespace Tests\Feature;

use App\Models\Contribution;
use App\Models\Projet;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Base légale de la rediffusion des corrections : l'acceptation explicite
 * de la Licence Ouverte 2.0 (case du formulaire de proposition, envoyée
 * comme accepte_licence) est enregistrée sur la contribution. Le champ
 * reste optionnel pour ne pas casser les clients existants (parité de
 * l'API historique) : sans lui, la trace vaut null.
 */
class ContributionLicenceTest extends TestCase
{
    use RefreshDatabase;

    private string $projetId = 'abc-licence';

    private User $contributeur;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        Projet::create([
            'id' => $this->projetId,
            'nom' => 'ABC Test Licence',
            'statut' => 'en_cours',
            'source' => 'data.gouv',
        ]);

        $this->contributeur = User::factory()->create();
        $this->contributeur->assignRole('contributeur');
    }

    private function postContribution(array $body)
    {
        return $this->actingAs($this->contributeur)->postJson('/api/contributions', $body);
    }

    public function test_lacceptation_explicite_est_enregistree(): void
    {
        $response = $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'statut',
            'statut_suggere' => 'termine',
            'source' => 'https://exemple.fr/fin-du-projet',
            'accepte_licence' => true,
        ]);

        $response->assertCreated();

        $this->assertDatabaseHas('contributions', [
            'projet_id' => $this->projetId,
            'statut' => 'validee',
            'licence_acceptee' => true,
        ]);
    }

    public function test_sans_le_champ_la_contribution_rest_valide_sans_trace(): void
    {
        $response = $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'statut',
            'statut_suggere' => 'termine',
            'source' => 'https://exemple.fr/fin-du-projet',
        ]);

        $response->assertCreated();

        $contribution = Contribution::query()->where('projet_id', $this->projetId)->first();
        $this->assertNotNull($contribution);
        $this->assertNull($contribution->licence_acceptee);

        // L'acceptation ne fuit pas dans le payload de correction.
        $this->assertArrayNotHasKey('accepte_licence', $contribution->payload_json);
    }

    public function test_le_champ_doit_etre_booleen(): void
    {
        $response = $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'statut',
            'statut_suggere' => 'termine',
            'source' => 'https://exemple.fr/fin-du-projet',
            'accepte_licence' => 'peut-être',
        ]);

        $response->assertStatus(422);
        $this->assertArrayHasKey('accepte_licence', $response->json('errors'));
    }

    public function test_m22_accepte_licence_false_est_refuse_explicitement(): void
    {
        // M22 : avant, « false » était enregistré puis ignoré — la
        // contribution était publiée et exposée publiquement en contradiction
        // avec la base légale documentée. Désormais : refus à la création.
        $response = $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'statut',
            'statut_suggere' => 'termine',
            'source' => 'https://exemple.fr/fin-du-projet',
            'accepte_licence' => false,
        ]);

        $response->assertStatus(422);
        $this->assertArrayHasKey('accepte_licence', $response->json('errors'));
        $this->assertDatabaseCount('contributions', 0);
    }

    public function test_m22_contribution_sans_licence_acceptee_nest_pas_exposee_publiquement(): void
    {
        // Une ligne héritée avec licence_acceptee=false (écrite avant M22)
        // ne doit apparaître ni dans l'API publique ni dans l'historique.
        Contribution::create([
            'projet_id' => $this->projetId,
            'user_id' => $this->contributeur->id,
            'type' => 'note',
            'payload_json' => ['note' => 'Note sans licence', 'source' => 'https://exemple.fr'],
            'commentaire' => 'Commentaire sans licence',
            'statut' => 'validee',
            'licence_acceptee' => false,
        ]);
        // Témoin : une contribution ancienne sans le champ (null) reste visible.
        Contribution::create([
            'projet_id' => $this->projetId,
            'user_id' => $this->contributeur->id,
            'type' => 'note',
            'payload_json' => ['note' => 'Note héritée', 'source' => 'https://exemple.fr'],
            'statut' => 'validee',
            'licence_acceptee' => null,
        ]);

        $api = $this->getJson('/api/contributions')->assertOk();
        $notes = array_column($api->json('contributions'), 'payload_json');
        $contenus = array_map(fn ($p) => is_array($p) ? ($p['note'] ?? '') : (string) $p, $notes);
        $this->assertNotContains('Note sans licence', $contenus);
        $this->assertContains('Note héritée', $contenus);

        // Historique public (page Inertia) : on inspecte les props, le HTML
        // initial ne contient que le JSON échappé de data-page. L'entrée
        // exposée porte « contenu » (et « source ») pour les contributions
        // validées.
        $page = $this->get('/contributions')->assertOk();
        $props = $page->viewData('page')['props'];
        $contenusHistorique = array_column($props['contributions']['data'], 'contenu');
        $this->assertNotContains('Note sans licence', $contenusHistorique);
        $this->assertContains('Note héritée', $contenusHistorique);
    }
}

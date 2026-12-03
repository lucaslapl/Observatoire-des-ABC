<?php

namespace Tests\Feature;

use App\Models\Contribution;
use App\Models\Projet;
use App\Models\User;
use App\Support\ApiCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Crédit des contributeurs sur la fiche (LandingService) : le nom du compte
 * apparaît tant qu'il n'a pas demandé l'anonymat de ses contributions, il est
 * masqué « un contributeur anonyme » sinon, et les contributions retirées par
 * la modération ne sont pas créditées.
 */
class ProjetCreditContributeursTest extends TestCase
{
    use RefreshDatabase;

    public function test_les_corrections_publiees_sont_creditees_par_leur_nom(): void
    {
        $projet = $this->projet();

        Contribution::create([
            'projet_id' => $projet->id,
            'user_id' => User::factory()->create(['name' => 'Jeanne Dupont'])->id,
            'type' => 'statut',
            'payload_json' => ['statut' => 'termine'],
            'ip' => '203.0.113.9',
            'statut' => 'validee',
        ]);

        // Contribution retirée par la modération : non créditée.
        Contribution::create([
            'projet_id' => $projet->id,
            'user_id' => User::factory()->create(['name' => 'Pierre Martin'])->id,
            'type' => 'note',
            'payload_json' => ['note' => 'Note retirée.'],
            'ip' => '203.0.113.10',
            'statut' => 'retiree',
        ]);

        $response = $this->getJson('/api/v1/projets/'.$projet->id);
        $response->assertOk();

        $this->assertSame(['Jeanne Dupont'], $response->json('data.contributeurs'));
        $this->assertNull($response->json('data.contributeur'));
    }

    public function test_lanonymat_masque_le_nom_dans_le_credit_de_la_fiche(): void
    {
        $projet = $this->projet();

        $user = User::factory()->create(['name' => 'Jeanne Dupont']);
        Contribution::create([
            'projet_id' => $projet->id,
            'user_id' => $user->id,
            'type' => 'date_debut',
            'payload_json' => ['annee_debut' => 2021],
            'ip' => '203.0.113.9',
            'statut' => 'validee',
        ]);

        $response = $this->getJson('/api/v1/projets/'.$projet->id);
        $response->assertOk();
        $this->assertSame(['Jeanne Dupont'], $response->json('data.contributeurs'));

        // L'anonymat est rétroactif : le crédit déjà publié est masqué.
        $user->update(['contributions_anonymes' => true]);
        ApiCache::invalidate();

        $response = $this->getJson('/api/v1/projets/'.$projet->id);
        $response->assertOk();
        $this->assertSame(['un contributeur anonyme'], $response->json('data.contributeurs'));
        $this->assertStringNotContainsString('Jeanne Dupont', $response->getContent());
    }

    public function test_un_abc_propose_est_credite_sur_la_ligne_source(): void
    {
        $projet = $this->projet(source: 'contribution');

        $user = User::factory()->create(['name' => 'Jeanne Dupont']);
        Contribution::create([
            'projet_id' => $projet->id,
            'user_id' => $user->id,
            'type' => 'nouveau_projet',
            'payload_json' => ['nom' => 'ABC de Vannes'],
            'ip' => '203.0.113.9',
            'statut' => 'validee',
        ]);

        // La proposition n'est pas comptée dans les corrections : elle est
        // créditée à part, via « contributeur ».
        $response = $this->getJson('/api/v1/projets/'.$projet->id);
        $response->assertOk();
        $this->assertSame('Jeanne Dupont', $response->json('data.contributeur'));
        $this->assertSame([], $response->json('data.contributeurs'));

        $user->update(['contributions_anonymes' => true]);
        ApiCache::invalidate();

        $response = $this->getJson('/api/v1/projets/'.$projet->id);
        $response->assertOk();
        $this->assertSame('un contributeur anonyme', $response->json('data.contributeur'));
        $this->assertStringNotContainsString('Jeanne Dupont', $response->getContent());
    }

    private function projet(string $id = 'abc-credit', string $source = 'data.gouv'): Projet
    {
        return Projet::create([
            'id' => $id,
            'nom' => 'ABC de Vannes',
            'statut' => 'en_cours',
            'source' => $source,
        ]);
    }
}

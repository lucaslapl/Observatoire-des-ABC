<?php

namespace Tests\Feature;

use App\Models\Commune;
use App\Models\Contribution;
use App\Models\Projet;
use App\Models\User;
use App\Models\Verification;
use App\Services\ContributionService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * Publication des contributions du canal inscrit (POST /api/contributions)
 * et des propositions d'ABC (POST /proposer-abc) :
 * - M19 : création + application atomiques (refus métier ou exception →
 *   rien n'est conservé, pas de contribution orpheline) ;
 * - M21 : contenu obligatoire par type + cohérence des années, côté
 *   contrôleur ET en défense en profondeur dans le service ;
 * - M23 : les contenus aux limites des validations passent en base ;
 * - M24 : code INSEE inconnu (vraie 404) = refus, indisponibilité amont
 *   (429/5xx/réseau) = abandon sans écriture — jamais de commune fictive.
 */
class ContributionPublicationTest extends TestCase
{
    use RefreshDatabase;

    private string $projetId = 'abc-publication';

    private User $contributeur;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        Projet::create([
            'id' => $this->projetId,
            'nom' => 'ABC Publication',
            'statut' => 'en_cours',
            'source' => 'data.gouv',
        ]);
        Commune::create([
            'projet_id' => $this->projetId,
            'code_geographique' => '34087',
            'libelle_geographique' => 'Montpellier',
            'lon' => 3.87,
            'lat' => 43.61,
        ]);

        $this->contributeur = User::factory()->create();
        $this->contributeur->assignRole('contributeur');
    }

    private function postContribution(array $body)
    {
        return $this->actingAs($this->contributeur)->postJson('/api/contributions', $body);
    }

    // --- M21 : contenu obligatoire par type (contrôleur) -----------------

    public function test_m21_statut_sans_statut_suggere_refuse(): void
    {
        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'statut',
            'source' => 'https://exemple.fr/source',
        ])->assertStatus(422)->assertJsonValidationErrors('statut_suggere');

        $this->assertDatabaseCount('contributions', 0);
    }

    public function test_m21_date_debut_sans_annee_refusee(): void
    {
        // Le scénario de l'audit : uniquement une source → l'ancienne ligne
        // « Dates confirmées » serait effacée sans remplacement.
        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'date_debut',
            'source' => 'https://exemple.fr/source',
        ])->assertStatus(422)->assertJsonValidationErrors('annee_debut_suggeree');

        $this->assertDatabaseCount('contributions', 0);
    }

    public function test_m21_annee_fin_anterieure_a_annee_debut_refusee(): void
    {
        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'date_debut',
            'annee_debut_suggeree' => 2024,
            'annee_fin_suggeree' => 2020,
            'source' => 'https://exemple.fr/source',
        ])->assertStatus(422)->assertJsonValidationErrors('annee_fin_suggeree');

        $this->assertDatabaseCount('contributions', 0);
    }

    public function test_m21_lien_note_et_autre_sans_contenu_refuses(): void
    {
        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'lien',
        ])->assertStatus(422)->assertJsonValidationErrors('lien');

        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'note',
            'note' => '   ',
        ])->assertStatus(422)->assertJsonValidationErrors('note');

        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'autre',
        ])->assertStatus(422)->assertJsonValidationErrors('texte');

        $this->assertDatabaseCount('contributions', 0);
    }

    public function test_m21_garde_service_contribution_vide_creee_directement(): void
    {
        // Défense en profondeur : une contribution vide qui échapperait aux
        // contrôleurs (import, script…) est refusée à l'application.
        $c = Contribution::create([
            'projet_id' => $this->projetId,
            'type' => 'statut',
            'payload_json' => [],
            'statut' => 'en_attente',
        ]);

        $result = app(ContributionService::class)->applyContribution($c->id, 'testeur');

        $this->assertFalse($result['ok']);
        $this->assertSame('en_attente', $c->fresh()->statut);
        $this->assertDatabaseCount('audit_log', 0);
    }

    public function test_m21_garde_service_annees_incoherentes(): void
    {
        $c = Contribution::create([
            'projet_id' => $this->projetId,
            'type' => 'date_debut',
            'payload_json' => ['annee_debut_suggeree' => '2024', 'annee_fin_suggeree' => '2020'],
            'statut' => 'en_attente',
        ]);

        $result = app(ContributionService::class)->applyContribution($c->id, 'testeur');

        $this->assertFalse($result['ok']);
        $this->assertSame('en_attente', $c->fresh()->statut);
        $this->assertNull(Projet::find($this->projetId)->annee_debut);
    }

    // --- M19 : atomicité création + application --------------------------

    public function test_m19_refus_metier_ne_laisse_aucune_contribution_orpheline(): void
    {
        // Retrait de la TOTALITÉ des communes → refus métier du service.
        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'commune_retrait',
            'codes' => ['34087'],
        ])->assertStatus(422);

        // Atomique : ni la contribution ni aucun effet ne subsistent.
        $this->assertDatabaseCount('contributions', 0);
        $this->assertDatabaseHas('communes', ['projet_id' => $this->projetId, 'code_geographique' => '34087']);
    }

    public function test_m19_exception_pendant_application_annule_tout(): void
    {
        // Un service qui lève une exception en plein applyContribution :
        // avant M19, la contribution restait « en_attente » orpheline.
        $mock = Mockery::mock(ContributionService::class);
        $mock->shouldReceive('applyContribution')->andThrow(new \RuntimeException('panne simulée'));
        $this->instance(ContributionService::class, $mock);

        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'note',
            'note' => 'Une note valide',
        ])->assertStatus(500);

        $this->assertDatabaseCount('contributions', 0);
        $this->assertDatabaseCount('audit_log', 0);
    }

    // --- M24 : codes INSEE inconnus / indisponibilité amont --------------

    public function test_m24_commune_ajout_code_inconnu_refuse(): void
    {
        Http::fake(['geo.api.gouv.fr/*' => Http::response(null, 404)]);

        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'commune_ajout',
            'communes' => [['code' => '00000', 'nom' => 'Commune fictive']],
        ])->assertStatus(422);

        // Rien n'est écrit : ni contribution, ni commune fictive.
        $this->assertDatabaseCount('contributions', 0);
        $this->assertDatabaseMissing('communes', ['code_geographique' => '00000']);
    }

    public function test_m24_commune_ajout_indisponibilite_amont_avorte_sans_ecriture(): void
    {
        Http::fake(['geo.api.gouv.fr/*' => Http::response('oups', 500)]);

        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'commune_ajout',
            'communes' => [['code' => '75056', 'nom' => 'Paris']],
        ])->assertStatus(503);

        $this->assertDatabaseCount('contributions', 0);
        $this->assertDatabaseMissing('communes', ['code_geographique' => '75056']);
    }

    public function test_m24_proposition_abc_code_inconnu_refusee_sans_ecriture(): void
    {
        Http::fake(['geo.api.gouv.fr/*' => Http::response(null, 404)]);

        $this->actingAs($this->contributeur)->post('/proposer-abc', [
            'nom' => 'ABC de la Commune Fictive',
            'statut_suggere' => 'en_cours',
            'communes' => [['code' => '00000', 'nom' => 'Fictive']],
            'lien' => 'https://exemple.fr/abc',
            'accepte_licence' => '1',
        ])->assertSessionHasErrors('communes');

        $this->assertDatabaseCount('contributions', 0);
        $this->assertDatabaseMissing('communes', ['code_geographique' => '00000']);
    }

    public function test_m24_service_nouveau_projet_code_inconnu_refuse_avant_toute_ecriture(): void
    {
        Http::fake(['geo.api.gouv.fr/*' => Http::response(null, 404)]);

        $c = Contribution::create([
            'projet_id' => null,
            'user_id' => $this->contributeur->id,
            'type' => 'nouveau_projet',
            'payload_json' => [
                'nom' => 'ABC Service Fictif',
                'statut_suggere' => 'en_cours',
                'communes' => [['code' => '00000', 'nom' => 'Fictive']],
                'lien' => 'https://exemple.fr/abc',
            ],
            'statut' => 'en_attente',
            'licence_acceptee' => true,
        ]);

        $result = app(ContributionService::class)->applyContribution($c->id, 'testeur');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('inconnu', $result['error']);
        // Aucun projet créé, contribution toujours en attente.
        $this->assertSame('en_attente', $c->fresh()->statut);
        $this->assertSame(1, Projet::count());
        $this->assertDatabaseMissing('communes', ['code_geographique' => '00000']);
    }

    public function test_m24_commune_ajout_valide_avec_api_disponible(): void
    {
        // Commune proche du périmètre existant (Montpellier) : le garde-fou
        // d'anomalie géographique ne doit pas se déclencher.
        Http::fake(['geo.api.gouv.fr/*' => Http::response([
            'name' => 'Castelnau-le-Lez',
            'centre' => ['coordinates' => [3.90, 43.64]],
            'population' => 26000,
            'surface' => 1438,
            'codeDepartement' => '34',
            'codeRegion' => '76',
            'codeEpci' => '243400017',
        ], 200)]);

        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'commune_ajout',
            'communes' => [['code' => '34172', 'nom' => 'Castelnau-le-Lez']],
        ])->assertCreated();

        $this->assertDatabaseHas('communes', [
            'projet_id' => $this->projetId,
            'code_geographique' => '34172',
            'libelle_geographique' => 'Castelnau-le-Lez',
        ]);
    }

    // --- M23 : contenus aux limites des validations ----------------------

    public function test_m23_contenus_long_aux_limites_des_validations(): void
    {
        $longTexte = str_repeat('a', 2000);
        // Canal inscrit : commentaire plafonné à 1000 (2000 sur /proposer-abc).
        $longCommentaire = str_repeat('b', 1000);
        $longStructure = str_repeat('c', 300);
        $longLien = 'https://exemple.fr/'.str_repeat('d', 480);

        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'autre',
            'texte' => $longTexte,
            'commentaire' => $longCommentaire,
        ])->assertCreated();

        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'structure_porteuse',
            'structure_porteuse' => $longStructure,
            'source' => 'https://exemple.fr/source',
        ])->assertCreated();

        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'lien',
            'lien' => $longLien,
        ])->assertCreated();

        // Les valeurs sont stockées ENTIÈRES (sur PostgreSQL, c'est la
        // migration M23 qui le permet : varchar(255) échouait en 500).
        $this->assertSame(1000, mb_strlen(Contribution::where('type', 'autre')->first()->commentaire));
        $this->assertSame(300, mb_strlen(Projet::find($this->projetId)->structure_porteuse));
        // Le lien d'une contribution « lien » atterrit dans verifications.lien.
        $this->assertSame(
            mb_strlen($longLien),
            mb_strlen((string) Verification::find($this->projetId)->lien),
        );
    }
}

<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Commune;
use App\Models\Contribution;
use App\Models\Projet;
use App\Models\User;
use App\Services\ContributionService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Corrections du périmètre géographique proposées par des contributeurs :
 * ajout / retrait de communes et signalement « cet ABC n'existe pas »,
 * publiées immédiatement à la soumission (modération a posteriori) et
 * réversibles par un admin / modérateur depuis le panneau.
 */
class ContributionPerimetreTest extends TestCase
{
    use RefreshDatabase;

    private string $projetId = 'abc-test-ville';

    private User $contributeur;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        Projet::create([
            'id' => $this->projetId,
            'nom' => 'ABC Test Ville',
            'structure_porteuse' => 'Ville Test',
            'annee_debut' => 2020,
            'statut' => 'en_cours',
            'source' => 'datagouv',
        ]);
        Commune::create([
            'projet_id' => $this->projetId,
            'code_geographique' => '34281',
            'libelle_geographique' => 'Saint-Mathieu-de-Tréviers',
            'departement' => '34',
            'libelle_departement' => 'Hérault',
            'region' => '76',
            'anomalie' => false,
            'lon' => 3.85,
            'lat' => 43.75,
        ]);
        Commune::create([
            'projet_id' => $this->projetId,
            'code_geographique' => '34088',
            'libelle_geographique' => 'Montpellier',
            'departement' => '34',
            'libelle_departement' => 'Hérault',
            'region' => '76',
            'anomalie' => false,
            'lon' => 3.88,
            'lat' => 43.61,
        ]);

        $this->contributeur = User::factory()->create();
        $this->contributeur->assignRole('contributeur');

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
    }

    private function fakeGeoApi(): void
    {
        Http::fake(['geo.api.gouv.fr/communes/*' => Http::response([
            'code' => '34330',
            'name' => 'Causse-de-la-Selle',
            'centre' => ['coordinates' => [3.6, 43.9]],
            'population' => 81,
            'surface' => 3000,
            'codeDepartement' => '34',
            'codeRegion' => '76',
            'codeEpci' => '243400123',
        ])]);
    }

    /**
     * Applique une contribution directement via le service : le pipeline
     * d'application appelé à la publication (tout compte vérifié), sans
     * passer par la couche HTTP.
     */
    private function publier(Contribution $c, ?User $par = null): array
    {
        $par ??= $this->admin;

        return app(ContributionService::class)->applyContribution($c->id, $par->name);
    }

    /* ---------------- Ajout de commune ---------------- */

    public function test_contributeur_ajout_de_commune_publie_immediatement(): void
    {
        $this->fakeGeoApi();
        $this->actingAs($this->contributeur)->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'commune_ajout',
            'communes' => [['code' => '34330', 'nom' => 'Causse-de-la-Selle']],
            'commentaire' => 'Commune du même EPCI, citée dans le diagnostic ABC.',
        ])->assertCreated()->assertJson(['ok' => true, 'publiee' => true]);

        // Publication directe : la contribution est validee et la commune
        // apparaît immédiatement dans le périmètre.
        $this->assertDatabaseHas('contributions', [
            'projet_id' => $this->projetId,
            'type' => 'commune_ajout',
            'statut' => 'validee',
        ]);
        $this->assertDatabaseHas('communes', [
            'projet_id' => $this->projetId,
            'code_geographique' => '34330',
        ]);
    }

    public function test_validation_ajout_cree_la_commune_geocodee(): void
    {
        $this->fakeGeoApi();

        $contribution = Contribution::create([
            'projet_id' => $this->projetId,
            'user_id' => $this->contributeur->id,
            'type' => 'commune_ajout',
            'payload_json' => ['communes' => [['code' => '34330', 'nom' => 'Causse-de-la-Selle']]],
            'statut' => 'en_attente',
        ]);

        $this->assertTrue($this->publier($contribution)['ok']);

        $this->assertDatabaseHas('communes', [
            'projet_id' => $this->projetId,
            'code_geographique' => '34330',
            'libelle_geographique' => 'Causse-de-la-Selle',
        ]);
        $this->assertDatabaseHas('contributions', [
            'id' => $contribution->id,
            'statut' => 'validee',
        ]);
        $this->assertDatabaseHas('audit_log', [
            'contribution_id' => $contribution->id,
            'action' => 'validee',
        ]);
    }

    public function test_validation_ajout_ignore_les_codes_deja_rattaches(): void
    {
        $this->fakeGeoApi();

        $contribution = Contribution::create([
            'projet_id' => $this->projetId,
            'user_id' => $this->contributeur->id,
            'type' => 'commune_ajout',
            'payload_json' => ['communes' => [
                ['code' => '34281'],
                ['code' => '34330'],
            ]],
            'statut' => 'en_attente',
        ]);

        $this->assertTrue($this->publier($contribution)['ok']);

        $this->assertSame(1, Commune::where('projet_id', $this->projetId)
            ->where('code_geographique', '34281')->count());
        $this->assertDatabaseHas('communes', [
            'projet_id' => $this->projetId,
            'code_geographique' => '34330',
        ]);
    }

    public function test_admin_ajout_de_commune_applique_immediatement(): void
    {
        $this->fakeGeoApi();

        $this->actingAs($this->admin)->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'commune_ajout',
            'communes' => [['code' => '34330', 'nom' => 'Causse-de-la-Selle']],
        ])->assertCreated()->assertJson(['ok' => true, 'publiee' => true, 'nb_ajoutees' => 1]);

        $this->assertDatabaseHas('communes', [
            'projet_id' => $this->projetId,
            'code_geographique' => '34330',
        ]);
    }

    public function test_application_echouee_remonte_lerreur_et_ne_publie_rien(): void
    {
        // ABC mono-communal : le retrait de l'unique commune est refusé par
        // le service — la publication ne doit pas répondre « ok », quelque
        // soit le rôle de l'auteur.
        Projet::create([
            'id' => 'abc-mono-communal',
            'nom' => 'ABC Mono Communal',
            'statut' => 'en_cours',
            'source' => 'datagouv',
        ]);
        Commune::create([
            'projet_id' => 'abc-mono-communal',
            'code_geographique' => '56260',
            'libelle_geographique' => 'Vannes',
            'departement' => '56',
            'libelle_departement' => 'Morbihan',
            'region' => 'Bretagne',
            'anomalie' => false,
            'lon' => 2.76,
            'lat' => 47.66,
        ]);

        $response = $this->actingAs($this->admin)->postJson('/api/contributions', [
            'projet_id' => 'abc-mono-communal',
            'type' => 'commune_retrait',
            'codes' => ['56260'],
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString(
            'Impossible de retirer toutes les communes',
            (string) $response->json('error')
        );
        // Rien n'est publié : la contribution non applicable n'est pas
        // conservée, et la commune est toujours là.
        $this->assertDatabaseCount('contributions', 0);
        $this->assertDatabaseHas('communes', [
            'projet_id' => 'abc-mono-communal',
            'code_geographique' => '56260',
        ]);
    }

    public function test_retrait_des_communes_ajoutees_est_reversible(): void
    {
        $this->fakeGeoApi();

        $contribution = Contribution::create([
            'projet_id' => $this->projetId,
            'user_id' => $this->admin->id,
            'type' => 'commune_ajout',
            'payload_json' => ['communes' => [['code' => '34330']]],
            'statut' => 'en_attente',
        ]);
        $this->assertTrue($this->publier($contribution)['ok']);

        $this->actingAs($this->admin)
            ->postJson("/api/admin/contributions/{$contribution->id}/retirer")
            ->assertOk()->assertJson(['ok' => true]);

        $this->assertDatabaseMissing('communes', [
            'projet_id' => $this->projetId,
            'code_geographique' => '34330',
        ]);
        $this->assertDatabaseHas('contributions', [
            'id' => $contribution->id,
            'statut' => 'retiree',
        ]);
    }

    /* ---------------- Retrait de commune ---------------- */

    public function test_validation_retrait_supprime_la_commune_et_le_retirer_la_retablit(): void
    {
        $contribution = Contribution::create([
            'projet_id' => $this->projetId,
            'user_id' => $this->contributeur->id,
            'type' => 'commune_retrait',
            'payload_json' => ['codes' => ['34281']],
            'commentaire' => 'Cette commune a son propre ABC, pas celui-là.',
            'statut' => 'en_attente',
        ]);

        $this->assertTrue($this->publier($contribution)['ok']);

        $this->assertDatabaseMissing('communes', [
            'projet_id' => $this->projetId,
            'code_geographique' => '34281',
        ]);

        $this->actingAs($this->admin)
            ->postJson("/api/admin/contributions/{$contribution->id}/retirer")
            ->assertOk()->assertJson(['ok' => true]);

        // La ligne est rétablie à l'identique (archive du journal d'audit).
        $this->assertDatabaseHas('communes', [
            'projet_id' => $this->projetId,
            'code_geographique' => '34281',
            'libelle_geographique' => 'Saint-Mathieu-de-Tréviers',
        ]);
    }

    public function test_validation_retrait_ignore_les_codes_absents_du_projet(): void
    {
        $contribution = Contribution::create([
            'projet_id' => $this->projetId,
            'user_id' => $this->contributeur->id,
            'type' => 'commune_retrait',
            'payload_json' => ['codes' => ['99999']],
            'statut' => 'en_attente',
        ]);

        $this->assertTrue($this->publier($contribution)['ok']);

        $this->assertDatabaseHas('communes', [
            'projet_id' => $this->projetId,
            'code_geographique' => '34281',
        ]);
    }

    public function test_retrait_de_toutes_les_communes_refuse(): void
    {
        // ABC mono-communal : retirer l'unique commune viderait le périmètre.
        Projet::create([
            'id' => 'abc-mono-communal',
            'nom' => 'ABC Mono Communal',
            'statut' => 'en_cours',
            'source' => 'datagouv',
        ]);
        Commune::create([
            'projet_id' => 'abc-mono-communal',
            'code_geographique' => '56260',
            'libelle_geographique' => 'Vannes',
            'departement' => '56',
            'libelle_departement' => 'Morbihan',
            'region' => 'Bretagne',
            'anomalie' => false,
            'lon' => 2.76,
            'lat' => 47.66,
        ]);

        $contribution = Contribution::create([
            'projet_id' => 'abc-mono-communal',
            'user_id' => $this->contributeur->id,
            'type' => 'commune_retrait',
            'payload_json' => ['codes' => ['56260']],
            'statut' => 'en_attente',
        ]);

        $result = $this->publier($contribution);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Impossible de retirer toutes les communes', $result['error']);

        $this->assertDatabaseHas('communes', [
            'projet_id' => 'abc-mono-communal',
            'code_geographique' => '56260',
        ]);
        // Non appliquée : la contribution reste en attente (aucune
        // publication n'a eu lieu).
        $this->assertDatabaseHas('contributions', [
            'id' => $contribution->id,
            'statut' => 'en_attente',
        ]);
    }

    /* ---------------- Signalement « cet ABC n'existe pas » ---------------- */

    public function test_signalement_projet_officiel_supprime_et_exclut(): void
    {
        // Travail humain antérieur : une autre contribution rattachée.
        Contribution::create([
            'projet_id' => $this->projetId,
            'user_id' => $this->contributeur->id,
            'type' => 'note',
            'payload_json' => ['note' => 'Vu sur le site officiel'],
            'statut' => 'validee',
        ]);

        $contribution = Contribution::create([
            'projet_id' => $this->projetId,
            'user_id' => $this->contributeur->id,
            'type' => 'signalement_inexistant',
            'payload_json' => ['texte' => 'Aucune trace de cet ABC : ligne erronée du fichier data.gouv'],
            'statut' => 'en_attente',
        ]);

        $this->assertTrue($this->publier($contribution)['ok']);

        $this->assertDatabaseMissing('projets', ['id' => $this->projetId]);
        $this->assertDatabaseMissing('communes', ['projet_id' => $this->projetId]);
        // Exclusion : le prochain collect ne le ré-importera pas.
        $this->assertDatabaseHas('project_exclusions', ['projet_id' => $this->projetId]);
        // Le travail humain reste tracé, détaché du projet supprimé.
        $this->assertDatabaseHas('contributions', [
            'id' => $contribution->id,
            'projet_id' => null,
            'statut' => 'validee',
        ]);
        $this->assertSame(2, Contribution::whereNull('projet_id')->count());
    }

    public function test_signalement_projet_contribution_supprime_sans_exclusion(): void
    {
        Projet::create([
            'id' => 'abc-invente',
            'nom' => 'ABC Inventé Par Un Contributeur',
            'statut' => 'inconnu',
            'source' => 'contribution',
        ]);

        $contribution = Contribution::create([
            'projet_id' => 'abc-invente',
            'user_id' => $this->contributeur->id,
            'type' => 'signalement_inexistant',
            'payload_json' => ['texte' => "Projet inventé, aucune source n'existe nulle part"],
            'statut' => 'en_attente',
        ]);

        $this->assertTrue($this->publier($contribution)['ok']);

        $this->assertDatabaseMissing('projets', ['id' => 'abc-invente']);
        // Venu d'une contribution, rien ne le recréera : pas d'exclusion.
        $this->assertDatabaseMissing('project_exclusions', ['projet_id' => 'abc-invente']);

        // … et le retrait est refusé : la suppression est définitive.
        $this->actingAs($this->admin)
            ->postJson("/api/admin/contributions/{$contribution->id}/retirer")
            ->assertStatus(400);
        $this->assertDatabaseHas('contributions', [
            'id' => $contribution->id,
            'statut' => 'validee',
        ]);
    }

    public function test_retirer_signalement_officiel_leve_exclusion(): void
    {
        $contribution = Contribution::create([
            'projet_id' => $this->projetId,
            'user_id' => $this->contributeur->id,
            'type' => 'signalement_inexistant',
            'payload_json' => ['texte' => 'Ligne erronée du fichier officiel data.gouv'],
            'statut' => 'en_attente',
        ]);
        $this->assertTrue($this->publier($contribution)['ok']);

        $this->actingAs($this->admin)
            ->postJson("/api/admin/contributions/{$contribution->id}/retirer")
            ->assertOk()->assertJson(['ok' => true]);

        $this->assertDatabaseMissing('project_exclusions', ['projet_id' => $this->projetId]);
        $this->assertDatabaseHas('contributions', [
            'id' => $contribution->id,
            'statut' => 'retiree',
        ]);
        $audit = AuditLog::where('contribution_id', $contribution->id)
            ->where('action', 'retiree')->first();
        $this->assertNotNull($audit);
    }

    public function test_admin_signalement_applique_immediatement(): void
    {
        $this->actingAs($this->admin)->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'signalement_inexistant',
            'texte' => 'Doublon de « ABC Test Ville » déjà recensé sous un autre nom',
        ])->assertCreated()->assertJson(['ok' => true, 'publiee' => true]);

        $this->assertDatabaseMissing('projets', ['id' => $this->projetId]);
        $this->assertDatabaseHas('project_exclusions', ['projet_id' => $this->projetId]);
    }

    /* ---------------- Garde-fous de saisie ---------------- */

    public function test_signalement_exige_une_justification(): void
    {
        $this->actingAs($this->contributeur)->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'signalement_inexistant',
            'texte' => 'Trop court',
        ])->assertStatus(422)->assertInvalid('texte');

        $this->assertDatabaseCount('contributions', 0);
    }

    public function test_ajout_sans_communes_refuse(): void
    {
        $this->actingAs($this->contributeur)->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'commune_ajout',
        ])->assertStatus(422)->assertInvalid('communes');
    }

    public function test_retrait_avec_code_insee_invalide_refuse(): void
    {
        $this->actingAs($this->contributeur)->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'commune_retrait',
            'codes' => ['34B81'],
        ])->assertStatus(422)->assertInvalid('codes.0');

        $this->assertDatabaseCount('contributions', 0);
    }

    public function test_ajout_avec_code_insee_invalide_refuse(): void
    {
        $this->actingAs($this->contributeur)->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'commune_ajout',
            'communes' => [['code' => 'AB123']],
        ])->assertStatus(422)->assertInvalid('communes.0.code');
    }

    /* ---------------- Garde-fou d'anomalie géographique ---------------- */

    public function test_ajout_de_commune_trop_eloignee_refuse(): void
    {
        // Commune du Pas-de-Calais : à plus de 100 km de l'Hérault.
        Http::fake(['geo.api.gouv.fr/communes/62041*' => Http::response([
            'code' => '62041',
            'name' => 'Arras',
            'centre' => ['coordinates' => [2.29, 50.29]],
            'codeDepartement' => '62',
            'codeRegion' => '32',
            'codeEpci' => '620004123',
        ])]);

        $this->actingAs($this->contributeur)->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'commune_ajout',
            'communes' => [['code' => '62041', 'nom' => 'Arras']],
        ])->assertStatus(422)->assertJson([
            'code' => 'anomalie_distance',
        ]);

        $this->assertDatabaseCount('contributions', 0);
        $this->assertDatabaseMissing('communes', [
            'projet_id' => $this->projetId,
            'code_geographique' => '62041',
        ]);
    }

    public function test_application_d_un_ajout_trop_eloignee_refusee(): void
    {
        // La suggestion a été déposée quand le garde-fou laissait passer :
        // la validation par la modération revérifie la distance.
        Http::fake(['geo.api.gouv.fr/communes/62041*' => Http::response([
            'code' => '62041',
            'name' => 'Arras',
            'centre' => ['coordinates' => [2.29, 50.29]],
            'codeDepartement' => '62',
            'codeRegion' => '32',
            'codeEpci' => '620004123',
        ])]);

        $contribution = Contribution::create([
            'projet_id' => $this->projetId,
            'user_id' => $this->contributeur->id,
            'type' => 'commune_ajout',
            'payload_json' => ['communes' => [['code' => '62041', 'nom' => 'Arras']]],
            'statut' => 'en_attente',
        ]);

        // Garde-fou défensif du service : la distance est revérifiée à
        // l'application, même si la saisie avait laissé passer la commune.
        $result = $this->publier($contribution);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('géographiquement incohérente', $result['error']);

        $this->assertDatabaseMissing('communes', [
            'projet_id' => $this->projetId,
            'code_geographique' => '62041',
        ]);
        // Non appliquée : la contribution reste en attente.
        $this->assertDatabaseHas('contributions', [
            'id' => $contribution->id,
            'statut' => 'en_attente',
        ]);
    }

    public function test_proposition_abc_communes_incoherentes_refusee(): void
    {
        // Géocodage : une commune héraultaise, une commune du Pas-de-Calais —
        // homonyme mal choisi, le classique des propositions d'ABC.
        Http::fake([
            'geo.api.gouv.fr/communes/34281' => Http::response([
                'code' => '34281', 'name' => 'Saint-Mathieu-de-Tréviers',
                'centre' => ['coordinates' => [3.85, 43.75]],
                'codeDepartement' => '34', 'codeRegion' => '76', 'codeEpci' => '243400123',
            ]),
            'geo.api.gouv.fr/communes/62041*' => Http::response([
                'code' => '62041', 'name' => 'Arras',
                'centre' => ['coordinates' => [2.29, 50.29]],
                'codeDepartement' => '62', 'codeRegion' => '32', 'codeEpci' => '620004123',
            ]),
        ]);

        $this->actingAs($this->contributeur)->post('/proposer-abc', [
            'nom' => 'ABC de Saint-Mathieu',
            'statut_suggere' => 'en_cours',
            'communes' => [
                ['code' => '34281', 'nom' => 'Saint-Mathieu-de-Tréviers'],
                ['code' => '62041', 'nom' => 'Arras'],
            ],
            'lien' => 'https://exemple.fr/abc',
            'accepte_licence' => true,
        ])->assertInvalid('communes');

        $this->assertDatabaseCount('contributions', 0);
    }

    public function test_proposition_abc_communes_coherentes_acceptee(): void
    {
        Http::fake(['geo.api.gouv.fr/communes/*' => Http::response([
            'code' => '34281', 'name' => 'Saint-Mathieu-de-Tréviers',
            'centre' => ['coordinates' => [3.85, 43.75]],
            'population' => 3000, 'surface' => 900,
            'codeDepartement' => '34', 'codeRegion' => '76', 'codeEpci' => '243400123',
        ])]);

        $this->actingAs($this->contributeur)->post('/proposer-abc', [
            'nom' => 'ABC de Saint-Mathieu',
            'statut_suggere' => 'en_cours',
            'communes' => [
                ['code' => '34281', 'nom' => 'Saint-Mathieu-de-Tréviers'],
                ['code' => '34330', 'nom' => 'Causse-de-la-Selle'],
            ],
            'lien' => 'https://exemple.fr/abc',
            'accepte_licence' => true,
        ])->assertRedirect(route('proposer-abc'));

        $this->assertDatabaseHas('contributions', [
            'type' => 'nouveau_projet',
            'statut' => 'validee',
        ]);
        // Publication directe : le projet est créé immédiatement.
        $this->assertDatabaseHas('projets', [
            'id' => 'abc-de-saint-mathieu',
            'source' => 'contribution',
        ]);
    }
}

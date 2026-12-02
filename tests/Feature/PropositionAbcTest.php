<?php

namespace Tests\Feature;

use App\Models\Contribution;
use App\Models\Projet;
use App\Models\User;
use App\Services\CollectService;
use App\Services\ProjectIdService;
use App\Support\ApiCache;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Proposition d'un ABC manquant par un inscrit vérifié (type
 * nouveau_projet) : soumission, garde-fous, modération (le projet n'est
 * créé qu'à la validation) et survie au collect.
 */
class PropositionAbcTest extends TestCase
{
    use RefreshDatabase;

    private User $contributeur;

    private ProjectIdService $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->contributeur = User::factory()->create();
        $this->contributeur->assignRole('contributeur');

        $this->ids = new ProjectIdService;
    }

    /**
     * @return array<string, mixed>
     */
    private function proposition(): array
    {
        return [
            'nom' => 'ABC de Saint-Mathieu',
            'structure_porteuse' => 'Commune de Saint-Mathieu',
            'statut_suggere' => 'en_cours',
            'annee_debut_suggeree' => 2024,
            'communes' => [
                ['code' => '34281', 'nom' => 'Saint-Mathieu-de-Tréviers'],
            ],
            'lien' => 'https://exemple.fr/abc-saint-mathieu',
            'commentaire' => 'Lancé par la commune, site officiel en référence.',
            'accepte_licence' => true,
        ];
    }

    private function idCalcule(): string
    {
        return $this->ids->projetId('ABC de Saint-Mathieu', 'Commune de Saint-Mathieu', 2024);
    }

    private function fakeGeoApi(): void
    {
        Http::fake(['geo.api.gouv.fr/communes/*' => Http::response([
            'code' => '34281',
            'name' => 'Saint-Mathieu-de-Tréviers',
            'centre' => ['coordinates' => [3.85, 43.75]],
            'population' => 3000,
            'surface' => 900,
            'codeDepartement' => '34',
            'codeRegion' => '76',
            'codeEpci' => '243400123',
        ])]);
    }

    public function test_invite_est_redirige_vers_login(): void
    {
        $this->get('/proposer-abc')->assertRedirect('/login');
    }

    public function test_inscrit_non_verifie_est_redirige(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->get('/proposer-abc')
            ->assertRedirect(route('verification.notice'));
    }

    public function test_inscrit_verifie_peut_proposer(): void
    {
        $this->actingAs($this->contributeur)
            ->post('/proposer-abc', $this->proposition())
            ->assertRedirect(route('proposer-abc'));

        $this->assertDatabaseHas('contributions', [
            'projet_id' => null,
            'user_id' => $this->contributeur->id,
            'type' => 'nouveau_projet',
            'statut' => 'en_attente',
            'licence_acceptee' => true,
        ]);
        $this->assertDatabaseCount('projets', 0);
    }

    public function test_doublon_exact_refuse(): void
    {
        Projet::create([
            'id' => $this->idCalcule(),
            'nom' => 'ABC de Saint-Mathieu',
            'statut' => 'en_cours',
            'source' => 'datagouv',
        ]);

        $this->actingAs($this->contributeur)
            ->post('/proposer-abc', $this->proposition())
            ->assertInvalid('nom');

        $this->assertDatabaseCount('contributions', 0);
    }

    public function test_nom_generique_refuse(): void
    {
        $this->actingAs($this->contributeur)
            ->post('/proposer-abc', [
                ...$this->proposition(),
                'nom' => 'Atlas de la biodiversité communale',
            ])
            ->assertInvalid('nom');

        $this->assertDatabaseCount('contributions', 0);
    }

    public function test_plafond_de_propositions_en_attente(): void
    {
        for ($i = 0; $i < 3; $i++) {
            Contribution::create([
                'user_id' => $this->contributeur->id,
                'type' => 'nouveau_projet',
                'statut' => 'en_attente',
                'payload_json' => ['nom' => "ABC exemple {$i}"],
            ]);
        }

        $this->actingAs($this->contributeur)
            ->post('/proposer-abc', $this->proposition())
            ->assertInvalid('nom');

        $this->assertSame(3, Contribution::where('user_id', $this->contributeur->id)->count());
    }

    public function test_validation_cree_le_projet_ses_communes_et_le_verdict(): void
    {
        $this->fakeGeoApi();
        $this->actingAs($this->contributeur)
            ->post('/proposer-abc', $this->proposition());

        $contribution = Contribution::where('type', 'nouveau_projet')->first();
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->actingAs($admin)
            ->postJson("/api/admin/contributions/{$contribution->id}/valider")
            ->assertOk()
            ->assertJson(['ok' => true]);

        $id = $this->idCalcule();
        $this->assertDatabaseHas('projets', [
            'id' => $id,
            'nom' => 'ABC de Saint-Mathieu',
            'structure_porteuse' => 'Commune de Saint-Mathieu',
            'annee_debut' => 2024,
            'statut' => 'en_cours',
            'source' => 'contribution',
            'url_page' => 'https://exemple.fr/abc-saint-mathieu',
        ]);
        $this->assertDatabaseHas('communes', [
            'projet_id' => $id,
            'code_geographique' => '34281',
            'libelle_geographique' => 'Saint-Mathieu-de-Tréviers',
            'departement' => '34',
            'region' => '76',
            'lon' => 3.85,
            'lat' => 43.75,
            'population' => 3000,
        ]);
        $this->assertDatabaseHas('verifications', [
            'projet_id' => $id,
            'etat' => 'confirme_en_cours',
            'verifie_par' => $admin->name,
        ]);
        $this->assertDatabaseHas('contributions', [
            'id' => $contribution->id,
            'projet_id' => $id,
            'statut' => 'validee',
            'traite_par' => $admin->name,
        ]);
        $this->assertDatabaseHas('audit_log', [
            'contribution_id' => $contribution->id,
            'action' => 'validee',
            'par_admin' => $admin->name,
        ]);
    }

    public function test_refus_ne_cree_rien(): void
    {
        $this->actingAs($this->contributeur)
            ->post('/proposer-abc', $this->proposition());

        $contribution = Contribution::where('type', 'nouveau_projet')->first();
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->actingAs($admin)
            ->postJson("/api/admin/contributions/{$contribution->id}/refuser", ['note_admin' => 'Non confirmé'])
            ->assertOk();

        $this->assertDatabaseCount('projets', 0);
        $this->assertDatabaseHas('contributions', [
            'id' => $contribution->id,
            'projet_id' => null,
            'statut' => 'refusee',
        ]);
    }

    public function test_retrait_supprime_le_projet_et_garde_la_trace(): void
    {
        $this->fakeGeoApi();
        $this->actingAs($this->contributeur)
            ->post('/proposer-abc', $this->proposition());

        $contribution = Contribution::where('type', 'nouveau_projet')->first();
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->actingAs($admin)
            ->postJson("/api/admin/contributions/{$contribution->id}/valider")
            ->assertOk();

        $this->actingAs($admin)
            ->postJson("/api/admin/contributions/{$contribution->id}/retirer")
            ->assertOk();

        $id = $this->idCalcule();
        $this->assertDatabaseMissing('projets', ['id' => $id]);
        $this->assertDatabaseMissing('communes', ['projet_id' => $id]);
        $this->assertDatabaseMissing('verifications', ['projet_id' => $id]);
        // La proposition reste tracée : la FK cascade n'emporte jamais le
        // travail humain.
        $this->assertDatabaseHas('contributions', [
            'id' => $contribution->id,
            'projet_id' => null,
            'statut' => 'retiree',
        ]);
    }

    public function test_projet_valide_survit_au_collect_malgre_projet_id_null(): void
    {
        $this->fakeGeoApi();
        $this->actingAs($this->contributeur)
            ->post('/proposer-abc', $this->proposition());

        $contribution = Contribution::where('type', 'nouveau_projet')->first();
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $this->actingAs($admin)
            ->postJson("/api/admin/contributions/{$contribution->id}/valider")
            ->assertOk();

        // Une autre proposition en attente (projet_id NULL) et un projet
        // obsolète sans travail humain : le NOT IN de deleteStaleProjects
        // doit continuer de supprimer le projet obsolète — un NULL dans la
        // sous-requête neutraliserait sinon toute suppression — tout en
        // épargnant l'ABC validé par contribution.
        Contribution::create([
            'user_id' => $this->contributeur->id,
            'type' => 'nouveau_projet',
            'statut' => 'en_attente',
            'payload_json' => ['nom' => 'ABC ailleurs'],
        ]);
        Projet::create([
            'id' => 'projet-stale',
            'nom' => 'Projet disparu des sources',
            'statut' => 'en_cours',
            'source' => 'datagouv',
        ]);

        $stale = app(CollectService::class)->deleteStaleProjects(['source-persistance']);

        $this->assertSame(1, $stale);
        $this->assertDatabaseMissing('projets', ['id' => 'projet-stale']);
        $this->assertDatabaseHas('projets', ['id' => $this->idCalcule()]);
    }

    public function test_geojson_porte_le_nom_du_contributeur(): void
    {
        $this->fakeGeoApi();
        $this->actingAs($this->contributeur)
            ->post('/proposer-abc', $this->proposition());

        $contribution = Contribution::where('type', 'nouveau_projet')->first();
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $this->actingAs($admin)
            ->postJson("/api/admin/contributions/{$contribution->id}/valider")
            ->assertOk();

        $response = $this->getJson('/api/abc.geojson')->assertOk();
        $feature = collect($response->json('features'))
            ->firstWhere('properties.projet_id', $this->idCalcule());
        $this->assertNotNull($feature, 'Le projet validé doit apparaître dans le GeoJSON');
        $this->assertSame($this->contributeur->name, $feature['properties']['contributeur']);

        // Anonymat demandé : le nom est masqué, même règle que le journal
        // des mises à jour.
        $this->contributeur->update(['contributions_anonymes' => true]);
        ApiCache::invalidate();

        $response = $this->getJson('/api/abc.geojson')->assertOk();
        $feature = collect($response->json('features'))
            ->firstWhere('properties.projet_id', $this->idCalcule());
        $this->assertSame('un contributeur anonyme', $feature['properties']['contributeur']);
    }

    public function test_api_contributions_refuse_le_type_nouveau_projet(): void
    {
        $this->fakeGeoApi();
        Projet::create([
            'id' => 'abc-existant',
            'nom' => 'ABC existant',
            'statut' => 'en_cours',
            'source' => 'datagouv',
        ]);

        $this->actingAs($this->contributeur)
            ->postJson('/api/contributions', [
                'projet_id' => 'abc-existant',
                'type' => 'nouveau_projet',
                'nom' => 'ABC pirate',
                'statut_suggere' => 'en_cours',
            ])
            ->assertStatus(422);

        $this->assertDatabaseCount('contributions', 0);
    }
}

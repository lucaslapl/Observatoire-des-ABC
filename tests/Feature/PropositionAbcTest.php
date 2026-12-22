<?php

namespace Tests\Feature;

use App\Models\Contribution;
use App\Models\ProjectAlias;
use App\Models\ProjectExclusion;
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
 * nouveau_projet) : publication immédiate (le projet est créé dès la
 * soumission), garde-fous, retrait a posteriori et survie au collect.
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
        $this->fakeGeoApi();
        $this->actingAs($this->contributeur)
            ->post('/proposer-abc', $this->proposition())
            ->assertRedirect(route('proposer-abc'));

        // Publication directe : la contribution est validee et le projet
        // (communes, verdict) créé immédiatement.
        $this->assertDatabaseHas('contributions', [
            'projet_id' => $this->idCalcule(),
            'user_id' => $this->contributeur->id,
            'type' => 'nouveau_projet',
            'statut' => 'validee',
            'licence_acceptee' => true,
        ]);
        $this->assertDatabaseHas('projets', [
            'id' => $this->idCalcule(),
            'source' => 'contribution',
        ]);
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

    public function test_plafond_glissant_de_propositions(): void
    {
        // Plafond : 5 propositions d'ABC sur 7 jours glissants. Une
        // proposition plus ancienne ne compte plus.
        for ($i = 0; $i < 5; $i++) {
            Contribution::create([
                'user_id' => $this->contributeur->id,
                'type' => 'nouveau_projet',
                'statut' => 'validee',
                'payload_json' => ['nom' => "ABC exemple {$i}"],
            ]);
        }

        $this->actingAs($this->contributeur)
            ->post('/proposer-abc', $this->proposition())
            ->assertInvalid('nom');

        Contribution::query()
            ->where('user_id', $this->contributeur->id)
            ->orderBy('id')
            ->limit(1)
            ->update(['created_at' => now()->subDays(8)]);

        $this->fakeGeoApi();
        $this->actingAs($this->contributeur)
            ->post('/proposer-abc', $this->proposition())
            ->assertRedirect(route('proposer-abc'));

        $this->assertSame(6, Contribution::where('user_id', $this->contributeur->id)->count());
    }

    public function test_proposition_cree_le_projet_ses_communes_et_le_verdict(): void
    {
        $this->fakeGeoApi();
        $this->actingAs($this->contributeur)
            ->post('/proposer-abc', $this->proposition());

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
            'region' => 'Occitanie',
            'lon' => 3.85,
            'lat' => 43.75,
            'population' => 3000,
        ]);
        // Le verdict initial crédite l'auteur de la proposition.
        $this->assertDatabaseHas('verifications', [
            'projet_id' => $id,
            'etat' => 'confirme_en_cours',
            'verifie_par' => $this->contributeur->name,
        ]);
        $this->assertDatabaseHas('contributions', [
            'projet_id' => $id,
            'user_id' => $this->contributeur->id,
            'statut' => 'validee',
            'traite_par' => $this->contributeur->name,
        ]);
        $this->assertDatabaseHas('audit_log', [
            'action' => 'validee',
            'par_admin' => $this->contributeur->name,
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

    public function test_projet_publie_survit_au_collect_malgre_projet_id_null(): void
    {
        $this->fakeGeoApi();
        $this->actingAs($this->contributeur)
            ->post('/proposer-abc', $this->proposition());

        // Une contribution retirée (projet_id NULL, retrouvée par la
        // sous-requête du NOT IN) et un projet obsolète sans travail humain :
        // le NOT IN de deleteStaleProjects doit continuer de supprimer le
        // projet obsolète — un NULL dans la sous-requête neutraliserait sinon
        // toute suppression — tout en épargnant l'ABC publié par
        // contribution.
        Contribution::create([
            'user_id' => $this->contributeur->id,
            'type' => 'nouveau_projet',
            'statut' => 'retiree',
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

    public function test_lien_javascript_refuse(): void
    {
        // « url » seul accepterait javascript: : le schéma http/https est
        // exigé explicitement (le lien devient cliquable sur la fiche).
        $this->actingAs($this->contributeur)->post('/proposer-abc', [
            ...$this->proposition(),
            'lien' => 'javascript:alert(1)',
        ])->assertSessionHasErrors('lien');

        $this->assertDatabaseCount('contributions', 0);
    }

    public function test_proposition_refusee_si_projet_exclu(): void
    {
        // C14 : un ABC exclu par un admin ne doit jamais être recréé par
        // le guichet de proposition.
        $this->fakeGeoApi();
        ProjectExclusion::create([
            'projet_id' => $this->idCalcule(),
            'motif' => 'ABC fantaisiste exclu par un admin',
            'par_admin' => 'admin',
        ]);

        $this->actingAs($this->contributeur)
            ->post('/proposer-abc', $this->proposition())
            ->assertRedirect(route('proposer-abc'))
            ->assertSessionHas('error');

        $this->assertDatabaseMissing('projets', ['id' => $this->idCalcule()]);
        $this->assertDatabaseCount('contributions', 0);
    }

    public function test_proposition_refusee_si_projet_fusionne_alias(): void
    {
        // C14 : idem pour un ABC fusionné (alias d'un canonique).
        $this->fakeGeoApi();
        $canonique = Projet::create([
            'id' => 'abc-canonique-existant',
            'nom' => 'ABC Canonique Existant',
            'statut' => 'en_cours',
            'source' => 'data.gouv',
        ]);
        ProjectAlias::create([
            'project_id' => $canonique->id,
            'alias_project_id' => $this->idCalcule(),
            'alias_slug' => 'abc-de-saint-mathieu',
        ]);

        $this->actingAs($this->contributeur)
            ->post('/proposer-abc', $this->proposition())
            ->assertSessionHas('error');

        $this->assertDatabaseMissing('projets', ['id' => $this->idCalcule()]);
        $this->assertDatabaseCount('contributions', 0);
    }

    public function test_retrait_nouveau_projet_detache_aussi_les_autres_contributions(): void
    {
        // C5 : la FK cascade ne doit emporter aucune contribution — toutes
        // sont détachées et conservées avant la suppression du projet.
        $this->fakeGeoApi();
        $this->actingAs($this->contributeur)->post('/proposer-abc', $this->proposition());

        $id = $this->idCalcule();
        $proposition = Contribution::where('type', 'nouveau_projet')->first();

        // Seconde contribution humaine sur le projet créé.
        $seconde = Contribution::create([
            'projet_id' => $id,
            'user_id' => $this->contributeur->id,
            'type' => 'statut',
            'payload_json' => ['statut_suggere' => 'termine', 'source' => 'https://exemple.fr/source'],
            'statut' => 'validee',
        ]);

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->actingAs($admin)
            ->postJson("/api/admin/contributions/{$proposition->id}/retirer")
            ->assertOk();

        $this->assertDatabaseMissing('projets', ['id' => $id]);
        $this->assertDatabaseHas('contributions', [
            'id' => $seconde->id,
            'projet_id' => null,
            'statut' => 'validee',
        ]);
        $this->assertDatabaseHas('contributions', [
            'id' => $proposition->id,
            'projet_id' => null,
            'statut' => 'retiree',
        ]);
    }

    public function test_retrait_nouveau_projet_refuse_si_projet_fusionne(): void
    {
        // C5 : le projet proposé est devenu le canonique d'une fusion —
        // le retirer supprimerait le travail fusionné : refusé.
        $this->fakeGeoApi();
        $this->actingAs($this->contributeur)->post('/proposer-abc', $this->proposition());

        $id = $this->idCalcule();
        $proposition = Contribution::where('type', 'nouveau_projet')->first();
        ProjectAlias::create([
            'project_id' => $id,
            'alias_project_id' => 'abc-ancien-doublon',
            'alias_slug' => 'abc-ancien-doublon',
        ]);

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->actingAs($admin)
            ->postJson("/api/admin/contributions/{$proposition->id}/retirer")
            ->assertStatus(400);

        $this->assertDatabaseHas('projets', ['id' => $id]);
        $this->assertDatabaseHas('contributions', ['id' => $proposition->id, 'statut' => 'validee']);
    }
}

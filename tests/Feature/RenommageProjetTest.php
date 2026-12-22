<?php

namespace Tests\Feature;

use App\Models\ProjectAlias;
use App\Models\Projet;
use App\Models\User;
use App\Models\Verification;
use App\Services\ChangelogService;
use App\Services\DoublonSuspectService;
use App\Services\ProjetRepository;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RenommageProjetTest extends TestCase
{
    use RefreshDatabase;

    private string $projetId = 'atlas-de-la-biodiversite-communale-commune-de-vitre-2025';

    private string $projetId2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        Projet::create([
            'id' => $this->projetId,
            'nom' => 'Atlas de la Biodiversité Communale',
            'structure_porteuse' => 'Commune de Vitré',
            'statut' => 'en_cours',
            'source' => 'fondsvert-p113-2025',
        ]);
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        return $admin;
    }

    public function test_admin_can_rename_project_with_slug_alias_and_audit(): void
    {
        $avant = Projet::find($this->projetId);
        $ancienSlug = $avant->slug;
        $this->assertSame('atlas-de-la-biodiversite-communale', $ancienSlug);

        $this->actingAs($this->admin())
            ->postJson("/api/admin/projets/{$this->projetId}/renommer", [
                'nom' => 'ABC de Vitré 2026',
                'motif' => 'nom générique dans la source Fonds vert',
            ])
            ->assertOk()
            ->assertJson(['ok' => true, 'nom' => 'ABC de Vitré 2026', 'slug' => 'abc-de-vitre-2026']);

        $projet = Projet::find($this->projetId);
        $this->assertSame('Atlas de la Biodiversité Communale', $projet->nom, 'le nom source reste intact');
        $this->assertSame('ABC de Vitré 2026', $projet->nom_corrige);
        $this->assertSame('ABC de Vitré 2026', $projet->nom_affiche);
        $this->assertSame('abc-de-vitre-2026', $projet->slug);

        // L'ancien slug devient un alias 301 vers le projet renommé.
        $this->assertDatabaseHas('project_aliases', [
            'alias_slug' => $ancienSlug,
            'project_id' => $this->projetId,
            'alias_project_id' => null,
            'source' => 'renommage',
        ]);
        $this->assertDatabaseHas('audit_log', ['action' => 'projet_renomme']);
    }

    public function test_old_slug_redirects_301_to_new_one(): void
    {
        $this->actingAs($this->admin())
            ->postJson("/api/admin/projets/{$this->projetId}/renommer", ['nom' => 'ABC de Vitré 2026'])
            ->assertOk();

        $this->get('/abc/atlas-de-la-biodiversite-communale')
            ->assertStatus(301)
            ->assertRedirect('/abc/abc-de-vitre-2026');

        $this->get('/abc/abc-de-vitre-2026')->assertOk();
    }

    public function test_collect_upsert_never_overwrites_nom_corrige(): void
    {
        $this->actingAs($this->admin())
            ->postJson("/api/admin/projets/{$this->projetId}/renommer", ['nom' => 'ABC de Vitré 2026'])
            ->assertOk();

        // Le collect ré-upsert le projet depuis la source, avec le nom brut.
        app(ProjetRepository::class)->upsertProjet([
            'id' => $this->projetId,
            'nom' => 'Atlas de la Biodiversité Communale',
            'structure_porteuse' => 'Commune de Vitré',
            'statut' => 'en_cours',
            'source' => 'fondsvert-p113-2025',
        ]);

        $projet = Projet::find($this->projetId);
        $this->assertSame('Atlas de la Biodiversité Communale', $projet->nom);
        $this->assertSame('ABC de Vitré 2026', $projet->nom_corrige, 'la correction humaine survit au collect');
        $this->assertSame('ABC de Vitré 2026', $projet->nom_affiche);
    }

    public function test_rename_to_source_name_clears_the_correction(): void
    {
        $this->actingAs($this->admin())
            ->postJson("/api/admin/projets/{$this->projetId}/renommer", ['nom' => 'ABC de Vitré 2026'])
            ->assertOk();

        $this->actingAs($this->admin())
            ->postJson("/api/admin/projets/{$this->projetId}/renommer", ['nom' => 'Atlas de la Biodiversité Communale'])
            ->assertOk()
            ->assertJson(['ok' => true, 'nom' => 'Atlas de la Biodiversité Communale', 'slug' => 'atlas-de-la-biodiversite-communale']);

        $this->assertNull(Projet::find($this->projetId)->nom_corrige);
    }

    public function test_recherche_finds_project_by_corrected_name(): void
    {
        $this->actingAs($this->admin())
            ->postJson("/api/admin/projets/{$this->projetId}/renommer", ['nom' => 'ABC de Vitré 2026'])
            ->assertOk();

        $this->actingAs($this->admin())
            ->getJson('/api/admin/projets/recherche?q=vitré')
            ->assertOk()
            ->assertJsonFragment(['id' => $this->projetId, 'nom' => 'ABC de Vitré 2026', 'nom_source' => 'Atlas de la Biodiversité Communale']);
    }

    public function test_rename_appears_in_changelog_home_and_fiche_history(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)
            ->postJson("/api/admin/projets/{$this->projetId}/renommer", ['nom' => 'ABC de Vitré 2026'])
            ->assertOk();

        $accueil = app(ChangelogService::class)->paginate(10);
        $this->assertSame('Nom du projet corrigé', $accueil['items'][0]['label']);
        $this->assertSame('ABC de Vitré 2026', $accueil['items'][0]['projet_nom']);
        // Détail « ancien nom → nouveau nom » pour la transparence.
        $this->assertSame('« Atlas de la Biodiversité Communale » → « ABC de Vitré 2026 »', $accueil['items'][0]['detail']);
        // L'email de l'opérateur est résolu en nom du compte.
        $this->assertSame($admin->name, $accueil['items'][0]['auteur']);

        $fiche = app(ChangelogService::class)->pourProjet($this->projetId);
        $this->assertSame('Nom du projet corrigé', $fiche[0]['label']);
        $this->assertSame('« Atlas de la Biodiversité Communale » → « ABC de Vitré 2026 »', $fiche[0]['detail']);
        $this->assertSame($admin->name, $fiche[0]['auteur']);
    }

    public function test_rename_removes_doublon_suspect_auto_notes(): void
    {
        Verification::create([
            'projet_id' => $this->projetId,
            'etat' => 'a_verifier',
            'note_auto' => "Doublon suspect (Fonds vert P113 2024 ligne 61cf48a59d1429b067178dfda228c8eccdb37927) : « Atlas de la biodiversité communale » (bénéficiaire : COMMUNE DE SALAISE SUR SANNE) semble financer ce projet, mais d'autres projets portent le même nom.\nAutre motif conservé.",
        ]);

        $this->actingAs($this->admin())
            ->postJson("/api/admin/projets/{$this->projetId}/renommer", ['nom' => 'ABC de Vitré 2026'])
            ->assertOk()
            ->assertJson(['ok' => true, 'notes_retirees' => 1]);

        $note = Verification::find($this->projetId)->note_auto;
        $this->assertSame('Autre motif conservé.', $note);
    }

    public function test_renamed_project_leaves_the_homonym_group(): void
    {
        Projet::create([
            'id' => 'abc-homonyme-test',
            'nom' => 'ABC de Test',
            'statut' => 'a_venir',
            'source' => 'data.gouv',
        ]);
        $this->projetId2 = 'abc-de-test-2';
        Projet::create([
            'id' => $this->projetId2,
            'nom' => 'ABC de Test',
            'statut' => 'a_venir',
            'source' => 'wayback',
        ]);

        // Sans correction : les deux homonymes sont signalés.
        $this->assertSame(2, app(DoublonSuspectService::class)->signalerHomonymes());

        // Après renommage de l'un d'eux, plus d'homonymie signalée.
        $this->actingAs($this->admin())
            ->postJson("/api/admin/projets/{$this->projetId2}/renommer", ['nom' => 'ABC de Test 2026'])
            ->assertOk();

        Verification::query()->update(['note_auto' => null]);
        $this->assertSame(0, app(DoublonSuspectService::class)->signalerHomonymes());
    }

    public function test_moderateur_can_rename_but_contributor_cannot(): void
    {
        $this->postJson("/api/admin/projets/{$this->projetId}/renommer", ['nom' => 'ABC de Vitré 2026'])
            ->assertStatus(401);

        $contributeur = User::factory()->create();
        $contributeur->assignRole('contributeur');
        $this->actingAs($contributeur)
            ->postJson("/api/admin/projets/{$this->projetId}/renommer", ['nom' => 'ABC de Vitré 2026'])
            ->assertStatus(403);

        $moderateur = User::factory()->create();
        $moderateur->assignRole('moderateur');
        $this->actingAs($moderateur)
            ->postJson("/api/admin/projets/{$this->projetId}/renommer", ['nom' => 'ABC de Vitré 2026'])
            ->assertOk()
            ->assertJson(['ok' => true, 'nom' => 'ABC de Vitré 2026']);

        $this->assertSame('ABC de Vitré 2026', Projet::find($this->projetId)->nom_corrige);
    }

    public function test_m29_un_slug_alias_reserve_ne_peut_pas_etre_reattribue(): void
    {
        // Projet A : slug automatique depuis son nom.
        $a = Projet::create([
            'id' => 'abc-m29-a',
            'nom' => 'ABC Alpha M29',
            'statut' => 'en_cours',
            'source' => 'data.gouv',
        ]);
        $this->assertSame('abc-alpha-m29', $a->slug);

        // Renommage de A : son ancien slug devient un alias (redirection 301).
        ProjectAlias::create([
            'project_id' => $a->id,
            'alias_project_id' => null,
            'alias_slug' => 'abc-alpha-m29',
            'source' => 'renommage',
        ]);
        $a->update(['slug' => 'abc-alpha-m29-v2']);

        // M29 : un AUTRE projet nommé pareil ne doit pas recevoir le slug
        // aliasé — sinon /abc/abc-alpha-m29 afficherait B au lieu de
        // rediriger vers A (détournement d'URL).
        $this->assertSame('abc-alpha-m29-2', Projet::makeUniqueSlug('ABC Alpha M29'));

        // … mais A peut reprendre son PROPRE slug historique.
        $this->assertSame('abc-alpha-m29', Projet::makeUniqueSlug('ABC Alpha M29', $a->id));

        // Functionnellement : l'URL aliasée redirige toujours vers A.
        $this->get('/abc/abc-alpha-m29')->assertStatus(301);
    }
}

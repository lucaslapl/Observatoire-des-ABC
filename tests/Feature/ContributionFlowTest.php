<?php

namespace Tests\Feature;

use App\Models\Contribution;
use App\Models\Projet;
use App\Models\User;
use App\Models\Verification;
use App\Services\ContributionAnonymeService;
use App\Services\ContributionService;
use App\Services\ProjetRepository;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ContributionFlowTest extends TestCase
{
    use RefreshDatabase;

    private string $projetId = 'abc-test-ville';

    private User $contributeur;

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

        $this->contributeur = User::factory()->create();
        $this->contributeur->assignRole('contributeur');
    }

    private function postContribution(array $body)
    {
        return $this->actingAs($this->contributeur)->postJson('/api/contributions', $body);
    }

    public function test_admin_contribution_is_applied_immediately(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $response = $this->actingAs($admin)->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'date_debut',
            'annee_debut_suggeree' => 2023,
            'annee_fin_suggeree' => 2026,
            'source' => 'https://exemple.fr/abc-test-ville',
        ]);

        $response->assertCreated()->assertJson(['ok' => true, 'publiee' => true]);

        $this->assertDatabaseHas('contributions', [
            'projet_id' => $this->projetId,
            'user_id' => $admin->id,
            'statut' => 'validee',
            'traite_par' => $admin->name,
        ]);
        $this->assertDatabaseHas('projets', [
            'id' => $this->projetId,
            'annee_debut' => 2023,
            'annee_fin' => 2026,
        ]);
        $this->assertDatabaseHas('verifications', [
            'projet_id' => $this->projetId,
            'etat' => 'confirme_date',
            'verifie_par' => $admin->name,
        ]);
        $this->assertDatabaseHas('audit_log', [
            'action' => 'validee',
            'par_admin' => $admin->name,
        ]);
    }

    public function test_admin_date_contribution_with_statut_sets_verdict_statut(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        // ABC débuté en cours d'année : le statut source reste « a_venir » et
        // le recalcul par année l'afficherait « va débuter » jusqu'en 2027.
        // Le contributeur précise « en cours » en même temps que la date.
        $this->actingAs($admin)->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'date_debut',
            'annee_debut_suggeree' => 2026,
            'statut_suggere' => 'en_cours',
            'source' => 'https://exemple.fr/abc-test-ville',
        ])->assertCreated()->assertJson(['ok' => true, 'publiee' => true]);

        $this->assertDatabaseHas('projets', [
            'id' => $this->projetId,
            'annee_debut' => 2026,
        ]);
        $this->assertDatabaseHas('verifications', [
            'projet_id' => $this->projetId,
            'etat' => 'confirme_en_cours',
        ]);
    }

    public function test_date_contribution_remplace_la_ligne_dates_confirmees(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        Verification::create([
            'projet_id' => $this->projetId,
            'etat' => 'a_verifier',
            'note' => 'Vu sur le site officiel',
        ]);

        $send = fn (array $extra) => $this->actingAs($admin)->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'date_debut',
        ] + $extra)->assertCreated();

        $send(['annee_debut_suggeree' => 2026, 'source' => 'https://exemple.fr/article-1']);
        $send(['annee_debut_suggeree' => 2026, 'annee_fin_suggeree' => 2029, 'statut_suggere' => 'en_cours', 'source' => 'https://exemple.fr/article-2']);

        $verification = Verification::where('projet_id', $this->projetId)->first();
        $this->assertSame('confirme_en_cours', $verification->etat);
        $this->assertSame(1, substr_count((string) $verification->note, 'Dates confirmées'));
        $this->assertSame(1, substr_count((string) $verification->note, 'Source : https'));
        $this->assertStringContainsString('Vu sur le site officiel', (string) $verification->note);
        $this->assertStringContainsString('Dates confirmées : 2026–2029', (string) $verification->note);
        $this->assertStringContainsString('https://exemple.fr/article-2', (string) $verification->note);
    }

    public function test_statut_inconnu_contribution_sets_verdict_statut_inconnu(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        // Le contributeur n'a pas pu déterminer où en est l'ABC.
        $this->actingAs($admin)->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'statut',
            'statut_suggere' => 'inconnu',
            'source' => 'https://exemple.fr/abc-test-ville',
        ])->assertCreated()->assertJson(['ok' => true, 'publiee' => true]);

        $this->assertDatabaseHas('verifications', [
            'projet_id' => $this->projetId,
            'etat' => 'statut_inconnu',
        ]);
    }

    public function test_date_sans_fin_avec_statut_inconnu(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        // Dates connues (début seul, pas de fin) + statut non déterminé :
        // le verdict enregistré est « statut_inconnu », la ligne « Dates
        // confirmées » est posée et l'année de fin effacée.
        $this->actingAs($admin)->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'date_debut',
            'annee_debut_suggeree' => 2026,
            'statut_suggere' => 'inconnu',
            'source' => 'https://exemple.fr/abc-test-ville',
        ])->assertCreated()->assertJson(['ok' => true, 'publiee' => true]);

        $this->assertDatabaseHas('projets', [
            'id' => $this->projetId,
            'annee_debut' => 2026,
            'annee_fin' => null,
        ]);
        $verification = Verification::where('projet_id', $this->projetId)->first();
        $this->assertSame('statut_inconnu', $verification->etat);
        $this->assertStringContainsString('Dates confirmées : 2026', (string) $verification->note);
    }

    public function test_statut_contribution_avec_note_publique(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        // La note publique jointe à la correction (ex. raison d'un
        // « statut inconnu ») est ajoutée à la note de vérification affichée
        // sur la fiche.
        $this->actingAs($admin)->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'statut',
            'statut_suggere' => 'inconnu',
            'note' => 'Aucune trace du projet trouvée malgré les recherches.',
        ])->assertCreated();

        $verification = Verification::where('projet_id', $this->projetId)->first();
        $this->assertSame('statut_inconnu', $verification->etat);
        $this->assertStringContainsString('Aucune trace du projet trouvée malgré les recherches.', (string) $verification->note);
    }

    public function test_statut_contribution_conserve_la_source_dans_la_note(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        // La source qui justifie le statut confirmé reste visible publiquement
        // (popup, fiche) via une ligne dédiée de la note de vérification.
        $send = fn (string $statut, string $source) => $this->actingAs($admin)->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'statut',
            'statut_suggere' => $statut,
            'source' => $source,
        ])->assertCreated();

        $send('termine', 'https://exemple.fr/article-1');
        $send('en_cours', 'https://exemple.fr/article-2');

        $verification = Verification::where('projet_id', $this->projetId)->first();
        $this->assertSame('confirme_en_cours', $verification->etat);
        $this->assertSame(1, substr_count((string) $verification->note, '— Source (statut)'));
        $this->assertStringContainsString('— Source (statut) : https://exemple.fr/article-2', (string) $verification->note);
        $this->assertStringNotContainsString('article-1', (string) $verification->note);
    }

    public function test_source_statut_et_source_dates_coexistent_dans_la_note(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        // Plusieurs contributions de types différents : la source des dates
        // reste collée à la ligne « Dates confirmées », celle du statut a sa
        // propre ligne — les deux restent visibles et distinctes.
        $this->actingAs($admin)->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'date_debut',
            'annee_debut_suggeree' => 2026,
            'annee_fin_suggeree' => 2028,
            'source' => 'https://exemple.fr/dates',
        ])->assertCreated();
        $this->actingAs($admin)->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'statut',
            'statut_suggere' => 'termine',
            'source' => 'https://exemple.fr/statut',
        ])->assertCreated();

        $note = (string) Verification::where('projet_id', $this->projetId)->first()->note;
        $this->assertStringContainsString('Dates confirmées : 2026–2028 — Source : https://exemple.fr/dates', $note);
        $this->assertStringContainsString("\n— Source (statut) : https://exemple.fr/statut", $note);
    }

    public function test_date_contribution_avec_note_publique(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->actingAs($admin)->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'date_debut',
            'annee_debut_suggeree' => 2026,
            'statut_suggere' => 'inconnu',
            'note' => 'Début constaté sur le site de la commune, fin inconnue.',
            'source' => 'https://exemple.fr/abc-test-ville',
        ])->assertCreated();

        $verification = Verification::where('projet_id', $this->projetId)->first();
        $this->assertSame('statut_inconnu', $verification->etat);
        $this->assertStringContainsString('Dates confirmées : 2026', (string) $verification->note);
        $this->assertStringContainsString('— Début constaté sur le site de la commune, fin inconnue.', (string) $verification->note);
    }

    public function test_modification_contribution_remplace_la_note_publique(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->actingAs($admin)->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'statut',
            'statut_suggere' => 'inconnu',
            'note' => 'Première explication.',
        ])->assertCreated();

        $contribution = Contribution::where('projet_id', $this->projetId)->first();

        // L'admin corrige la note publique : l'ancienne ligne est remplacée,
        // pas empilée.
        $this->actingAs($admin)->postJson("/api/admin/contributions/{$contribution->id}/modifier", [
            'statut_suggere' => 'inconnu',
            'note' => 'Explication corrigée.',
        ])->assertOk();

        $verification = Verification::where('projet_id', $this->projetId)->first();
        $this->assertStringContainsString('Explication corrigée.', (string) $verification->note);
        $this->assertStringNotContainsString('Première explication', (string) $verification->note);
    }

    public function test_contributeur_contribution_is_published_immediately(): void
    {
        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'note',
            'note' => 'bonjour',
        ])->assertCreated()->assertJson(['ok' => true, 'publiee' => true]);

        // Publication directe : la contribution est validee et la note
        // apparaît immédiatement sur la fiche — pas de file de modération.
        $this->assertDatabaseHas('contributions', [
            'projet_id' => $this->projetId,
            'statut' => 'validee',
        ]);
        $this->assertDatabaseHas('verifications', [
            'projet_id' => $this->projetId,
            'note' => 'bonjour',
        ]);
    }

    public function test_statut_contribution_requires_source(): void
    {
        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'statut',
            'statut_suggere' => 'termine',
        ])->assertStatus(422);

        $this->assertDatabaseCount('contributions', 0);
    }

    public function test_statut_inconnu_contribution_sans_source_est_acceptee(): void
    {
        // « Statut inconnu » : on affirme ne pas avoir pu déterminer le
        // statut, aucune source n'est exigée (ni pour le statut seul, ni
        // pour une correction de dates avec statut inconnu).
        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'statut',
            'statut_suggere' => 'inconnu',
        ])->assertCreated()->assertJson(['ok' => true, 'publiee' => true]);

        $this->assertDatabaseHas('verifications', [
            'projet_id' => $this->projetId,
            'etat' => 'statut_inconnu',
        ]);

        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'date_debut',
            'annee_debut_suggeree' => 2026,
            'statut_suggere' => 'inconnu',
        ])->assertCreated()->assertJson(['ok' => true, 'publiee' => true]);

        $this->assertDatabaseHas('projets', [
            'id' => $this->projetId,
            'annee_debut' => 2026,
        ]);
        $this->assertDatabaseHas('verifications', [
            'projet_id' => $this->projetId,
            'etat' => 'statut_inconnu',
        ]);
    }

    public function test_date_contribution_requires_source(): void
    {
        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'date_debut',
            'annee_debut_suggeree' => 2024,
        ])->assertStatus(422);

        $this->assertDatabaseCount('contributions', 0);
        $this->assertDatabaseMissing('projets', [
            'id' => $this->projetId,
            'annee_debut' => 2024,
        ]);
    }

    public function test_guest_cannot_contribute(): void
    {
        $this->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'note',
            'note' => 'bonjour',
        ])->assertUnauthorized();

        $this->assertDatabaseCount('contributions', 0);
    }

    public function test_unverified_user_cannot_contribute(): void
    {
        $unverified = User::factory()->unverified()->create();
        $unverified->assignRole('contributeur');

        $this->actingAs($unverified)->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'note',
            'note' => 'bonjour',
        ])->assertForbidden();

        $this->assertDatabaseCount('contributions', 0);
    }

    public function test_verified_user_contribution_is_created(): void
    {
        $response = $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'statut',
            'statut_suggere' => 'termine',
            'source' => 'https://exemple.fr/statut-officiel',
            'commentaire' => 'Vu sur le site officiel',
        ]);

        $response->assertCreated();
        $response->assertJson(['ok' => true]);
        $this->assertDatabaseHas('contributions', [
            'projet_id' => $this->projetId,
            'type' => 'statut',
            'statut' => 'validee',
        ]);
        $this->assertDatabaseHas('verifications', [
            'projet_id' => $this->projetId,
            'etat' => 'confirme_termine',
        ]);
    }

    public function test_contribution_rejects_invalid_type(): void
    {
        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'bidon',
        ])->assertStatus(422);
    }

    public function test_validation_messages_are_in_french(): void
    {
        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'bidon',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['type'])
            ->assertJsonPath('message', 'La valeur du champ type de correction est invalide.');
    }

    public function test_contribution_accepts_long_legacy_projet_id(): void
    {
        // Les id legacy sont des slugs : jusqu'à 1000 caractères (string(1000)),
        // bien au-delà des 120 caractères d'une ancienne validation.
        $longId = 'atlas-de-la-biodiversite-communale-pour-les-communes-de-dreffeac-severac-saint-gildas-des-bois-sainte-anne-sur-brivet-et-guenrouet';
        $this->assertGreaterThan(120, strlen($longId));

        Projet::create([
            'id' => $longId,
            'nom' => 'ABC de plusieurs communes',
            'statut' => 'en_cours',
            'source' => 'datagouv',
        ]);

        $this->actingAs($this->contributeur)->postJson('/api/contributions', [
            'projet_id' => $longId,
            'type' => 'signalement_inexistant',
            'texte' => 'Cet ABC n’existe pas, aucune source officielle ne le mentionne.',
        ])->assertCreated();
    }

    public function test_public_contributions_list_only_shows_validated(): void
    {
        Contribution::create([
            'projet_id' => $this->projetId,
            'type' => 'statut',
            'payload_json' => ['statut_suggere' => 'termine'],
            'statut' => 'en_attente',
        ]);
        Contribution::create([
            'projet_id' => $this->projetId,
            'type' => 'note',
            'payload_json' => ['note' => 'Note refusée'],
            'statut' => 'refusee',
        ]);
        Contribution::create([
            'projet_id' => $this->projetId,
            'type' => 'note',
            'payload_json' => ['note' => 'Note validée'],
            'statut' => 'validee',
        ]);

        $response = $this->getJson('/api/contributions');
        $response->assertOk();

        $rows = $response->json('contributions');
        $this->assertCount(1, $rows);
        $this->assertSame('validee', $rows[0]['statut']);
        $this->assertSame('Note validée', $rows[0]['payload_json']['note']);
    }

    public function test_contribution_unknown_projet_returns_404(): void
    {
        $this->postContribution([
            'projet_id' => 'n-existe-pas',
            'type' => 'note',
            'note' => 'bonjour',
        ])->assertNotFound();
    }

    public function test_contribution_payload_keeps_string_values(): void
    {
        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'date_debut',
            'annee_debut_suggeree' => 2019,
            'source' => 'Ville Test',
        ])->assertCreated();

        $c = Contribution::first();
        $this->assertSame('2019', $c->payload_json['annee_debut_suggeree']);
        $this->assertSame('Ville Test', $c->payload_json['source']);
    }

    public function test_admin_can_modifier_contribution(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'statut',
            'statut_suggere' => 'termine',
            'source' => 'https://exemple.fr/statut-officiel',
        ])->assertCreated();
        $id = Contribution::first()->id;

        $this->actingAs($admin)
            ->postJson("/api/admin/contributions/{$id}/modifier", [
                'statut_suggere' => 'en_cours',
                'source' => 'https://exemple.fr/statut-corrige',
            ])
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->assertDatabaseHas('contributions', [
            'id' => $id,
            'statut' => 'validee',
            'traite_par' => $admin->name,
        ]);
        $c = Contribution::find($id);
        $this->assertSame('en_cours', $c->payload_json['statut_suggere']);
        $this->assertSame('https://exemple.fr/statut-corrige', $c->payload_json['source']);
        // L'auteur d'origine reste crédité, l'effet recalculé.
        $this->assertEquals($this->contributeur->id, $c->user_id);
        $this->assertDatabaseHas('verifications', [
            'projet_id' => $this->projetId,
            'etat' => 'confirme_en_cours',
            'verifie_par' => $admin->name,
        ]);
        $this->assertDatabaseHas('audit_log', [
            'contribution_id' => $id,
            'action' => 'modifiee',
            'par_admin' => $admin->name,
        ]);
    }

    public function test_modifier_refuse_les_types_structurels(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $contribution = Contribution::create([
            'projet_id' => $this->projetId,
            'user_id' => $this->contributeur->id,
            'type' => 'commune_ajout',
            'payload_json' => ['communes' => [['code' => '34281', 'nom' => 'Saint-Mathieu']]],
            'statut' => 'validee',
        ]);

        $this->actingAs($admin)
            ->postJson("/api/admin/contributions/{$contribution->id}/modifier", [
                'communes' => [['code' => '34095']],
            ])
            ->assertStatus(422);

        // Rien n'a changé : ni le payload, ni de trace d'audit.
        $this->assertSame('34281', Contribution::find($contribution->id)->payload_json['communes'][0]['code']);
        $this->assertDatabaseMissing('audit_log', [
            'contribution_id' => $contribution->id,
            'action' => 'modifiee',
        ]);
    }

    public function test_non_admin_cannot_moderate(): void
    {
        $contributor = User::factory()->create();
        $contributor->assignRole('contributeur');

        $this->actingAs($contributor)->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'note',
            'note' => 'note de test',
        ])->assertCreated();
        $id = Contribution::first()->id;

        $this->actingAs($contributor)
            ->postJson("/api/admin/contributions/{$id}/retirer")
            ->assertForbidden();
    }

    public function test_guest_cannot_moderate(): void
    {
        $this->getJson('/api/admin/contributions')
            ->assertUnauthorized();
    }

    public function test_admin_can_retirer_contribution_publiee(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'note',
            'note' => 'envoyé par erreur',
        ])->assertCreated();
        $id = Contribution::first()->id;

        $this->actingAs($admin)
            ->postJson("/api/admin/contributions/{$id}/retirer")
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->assertDatabaseHas('contributions', ['id' => $id, 'statut' => 'retiree']);
        $this->assertDatabaseHas('audit_log', ['contribution_id' => $id, 'action' => 'retiree']);
    }

    public function test_authenticated_contribution_is_linked_to_user(): void
    {
        $user = User::factory()->create();
        $user->assignRole('contributeur');

        $this->actingAs($user)
            ->postJson('/api/contributions', [
                'projet_id' => $this->projetId,
                'type' => 'note',
                'note' => 'note identifiée',
            ])->assertCreated();

        $this->assertDatabaseHas('contributions', [
            'projet_id' => $this->projetId,
            'user_id' => $user->id,
        ]);
    }

    public function test_contribution_rate_limited_per_minute(): void
    {
        // Limiter « contributions » : 30/min par compte — la 31e est refusée.
        for ($i = 0; $i < 30; $i++) {
            $this->postContribution([
                'projet_id' => $this->projetId,
                'type' => 'note',
                'note' => "note {$i}",
            ])->assertCreated();
        }

        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'note',
            'note' => 'trop',
        ])->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_admin_page_lists_all_comptes(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $response = $this->actingAs($admin)->get('/admin/comptes');

        $response->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('comptes.data', 2));

        $emails = array_column($response->inertiaProps('comptes')['data'], 'email');
        $this->assertContains($this->contributeur->email, $emails);
        $this->assertContains($admin->email, $emails);
    }

    public function test_contributions_sont_paginees_cote_serveur(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        for ($i = 0; $i < 25; $i++) {
            Contribution::create([
                'projet_id' => $this->projetId,
                'type' => 'note',
                'payload_json' => ['note' => "note $i"],
                'statut' => 'validee',
            ]);
        }

        // Onglet par défaut : les contributions publiées.
        $page1 = $this->actingAs($admin)->get('/admin/contributions');
        $page1->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('contributions.data', 20)
                ->where('contributions.last_page', 2)
                ->where('contributions.total', 25)
                ->where('counts.validee', 25));

        $page2 = $this->actingAs($admin)->get('/admin/contributions?page=2');
        $page2->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('contributions.data', 5)
                ->where('contributions.current_page', 2));
    }

    public function test_structure_porteuse_contribution_est_appliquee_et_protegee_du_collect(): void
    {
        $response = $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'structure_porteuse',
            'structure_porteuse' => 'Communauté de communes de Test',
            'source' => 'https://exemple.fr/abc-test-ville',
        ]);

        $response->assertCreated()->assertJson(['ok' => true, 'publiee' => true]);

        $this->assertSame('Communauté de communes de Test', Projet::find($this->projetId)->structure_porteuse);
        $this->assertDatabaseHas('contributions', [
            'projet_id' => $this->projetId,
            'type' => 'structure_porteuse',
            'statut' => 'validee',
        ]);
        $this->assertDatabaseHas('audit_log', [
            'action' => 'validee',
            'par_admin' => $this->contributeur->name,
        ]);

        // La valeur humaine prime sur la source au collect suivant :
        // un upsert avec une structure différente ne l'écrase pas.
        (new ProjetRepository)->upsertProjet([
            'id' => $this->projetId,
            'nom' => 'ABC Test Ville',
            'structure_porteuse' => 'Ville Test',
            'statut' => 'en_cours',
            'source' => 'datagouv',
        ]);
        $this->assertSame('Communauté de communes de Test', Projet::find($this->projetId)->structure_porteuse);
    }

    public function test_structure_porteuse_requiert_valeur_et_source(): void
    {
        // Sans structure porteuse.
        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'structure_porteuse',
            'source' => 'https://exemple.fr/abc-test-ville',
        ])->assertStatus(422)->assertJsonValidationErrors(['structure_porteuse']);

        // Sans source (correction factuelle, comme statut/dates).
        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'structure_porteuse',
            'structure_porteuse' => 'Communauté de communes de Test',
        ])->assertStatus(422)->assertJsonValidationErrors(['source']);

        $this->assertSame('Ville Test', Projet::find($this->projetId)->structure_porteuse);
        $this->assertDatabaseMissing('contributions', ['type' => 'structure_porteuse']);
    }

    public function test_admin_peut_retirer_une_structure_porteuse_publiee(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'structure_porteuse',
            'structure_porteuse' => 'Communauté de communes de Test',
            'source' => 'https://exemple.fr/abc-test-ville',
        ])->assertCreated();

        $id = Contribution::where('type', 'structure_porteuse')->value('id');

        $this->actingAs($admin)->postJson("/api/admin/contributions/{$id}/retirer")
            ->assertOk()->assertJson(['ok' => true]);

        // Valeur d'origine restaurée, protection levée.
        $this->assertSame('Ville Test', Projet::find($this->projetId)->structure_porteuse);
        $this->assertDatabaseHas('contributions', ['id' => $id, 'statut' => 'retiree']);

        // Le collect reprend la main sur la structure porteuse.
        (new ProjetRepository)->upsertProjet([
            'id' => $this->projetId,
            'nom' => 'ABC Test Ville',
            'structure_porteuse' => 'Ville Test Source',
            'statut' => 'en_cours',
            'source' => 'datagouv',
        ]);
        $this->assertSame('Ville Test Source', Projet::find($this->projetId)->structure_porteuse);
    }

    public function test_admin_peut_modifier_une_structure_porteuse_publiee(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'structure_porteuse',
            'structure_porteuse' => 'Communauté de communes de Test',
            'source' => 'https://exemple.fr/abc-test-ville',
        ])->assertCreated();

        $id = Contribution::where('type', 'structure_porteuse')->value('id');

        $this->actingAs($admin)->postJson("/api/admin/contributions/{$id}/modifier", [
            'structure_porteuse' => 'Association porteuse de Test',
            'source' => 'https://exemple.fr/abc-test-ville-v2',
        ])->assertOk()->assertJson(['ok' => true]);

        $this->assertSame('Association porteuse de Test', Projet::find($this->projetId)->structure_porteuse);
        $this->assertDatabaseHas('audit_log', [
            'contribution_id' => $id,
            'action' => 'modifiee',
            'par_admin' => $admin->name,
        ]);
    }

    public function test_lien_javascript_refuse_canaux_inscrits(): void
    {
        // Un schéma javascript: ne doit jamais être stocké : il deviendrait
        // un href cliquable (fiche, popups, panneau de modération).
        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'lien',
            'lien' => 'javascript:alert(1)',
            'source' => 'https://exemple.fr/abc-test-ville',
        ])->assertStatus(422)->assertJsonValidationErrors('lien');

        // Une URL http(s) normale reste acceptée.
        $this->postContribution([
            'projet_id' => $this->projetId,
            'type' => 'lien',
            'lien' => 'https://exemple.fr/abc-test-ville',
            'source' => 'https://exemple.fr/abc-test-ville',
        ])->assertCreated();
    }

    public function test_retrait_refuse_tant_quune_contribution_posterieure_existe(): void
    {
        $service = app(ContributionService::class);

        // A puis B publiés sur le même projet (état partagé).
        $a = Contribution::create([
            'projet_id' => $this->projetId,
            'type' => 'statut',
            'payload_json' => ['statut_suggere' => 'termine', 'source' => 'https://exemple.fr/a'],
            'statut' => 'en_attente',
        ]);
        $service->applyContribution($a->id, 'admin');
        $b = Contribution::create([
            'projet_id' => $this->projetId,
            'type' => 'note',
            'payload_json' => ['note' => 'Note B'],
            'statut' => 'en_attente',
        ]);
        $service->applyContribution($b->id, 'admin');

        // C6 : retirer A tant que B est publiée est refusé — restaurer le
        // snapshot « avant » de A écraserait l'effet de B, qui resterait
        // « validee ».
        $result = $service->revertContribution($a->id, 'admin');
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('plus récente', $result['error']);
        $this->assertSame('validee', $a->fresh()->statut);

        // LIFO : on retire B d'abord, puis A devient retirable.
        $this->assertTrue($service->revertContribution($b->id, 'admin')['ok']);
        $this->assertTrue($service->revertContribution($a->id, 'admin')['ok']);
    }

    public function test_retrait_dune_note_ne_reecrit_pas_les_annees_a_zero(): void
    {
        // M38 : projet SANS années — le cast (int) null === 0 ne doit pas
        // écrire « annee_debut = 0 » lors du retrait.
        Projet::where('id', $this->projetId)->update(['annee_debut' => null, 'annee_fin' => null]);
        $service = app(ContributionService::class);

        $c = Contribution::create([
            'projet_id' => $this->projetId,
            'type' => 'note',
            'payload_json' => ['note' => 'Note sans dates'],
            'statut' => 'en_attente',
        ]);
        $service->applyContribution($c->id, 'admin');
        $this->assertTrue($service->revertContribution($c->id, 'admin')['ok']);

        $projet = Projet::find($this->projetId);
        $this->assertNull($projet->annee_debut);
        $this->assertNull($projet->annee_fin);
    }

    public function test_refuser_une_contribution_deja_traitee_echoue_sans_l_ecraser(): void
    {
        // C7 : re-contrôle du statut sous verrou dans ContributionAnonymeService
        // ::refuser — une validation concurrente ne peut pas être écrasée
        // par un refus tardif.
        $c = Contribution::create([
            'projet_id' => $this->projetId,
            'type' => 'statut',
            'payload_json' => ['statut_suggere' => 'termine', 'source' => 'https://exemple.fr/a'],
            'statut' => 'validee',
        ]);

        try {
            app(ContributionAnonymeService::class)->refuser($c, 'admin', ['statut_incorrect'], null);
            $this->fail('Le refus d une contribution déjà traitée doit échouer.');
        } catch (ValidationException) {
            // Attendu : re-contrôle du statut sous verrou.
        }

        $this->assertSame('validee', $c->fresh()->statut);
    }
}

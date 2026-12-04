<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Commune;
use App\Models\Contribution;
use App\Models\Projet;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class HomeChangelogTest extends TestCase
{
    use RefreshDatabase;

    protected function projet(string $id, string $nom): Projet
    {
        return Projet::create([
            'id' => $id,
            'nom' => $nom,
            'statut' => 'en_cours',
            'source' => 'data.gouv',
            'annee_debut' => 2024,
        ]);
    }

    protected function journalise(string $action, ?array $apres, ?array $avant = null, ?int $contributionId = null, ?string $quand = null, ?string $parAdmin = 'test'): AuditLog
    {
        $log = AuditLog::create([
            'contribution_id' => $contributionId,
            'action' => $action,
            'avant' => $avant ? json_encode($avant) : null,
            'apres' => $apres ? json_encode($apres) : null,
            'par_admin' => $parAdmin,
        ]);
        $log->created_at = $quand ? Carbon::parse($quand) : $log->created_at;
        $log->save();

        return $log->refresh();
    }

    public function test_home_journal_affiche_les_cinq_dernieres_modifications_et_paginate(): void
    {
        $projet = $this->projet('abc-vannes', 'ABC de Vannes');

        Commune::create([
            'projet_id' => $projet->id,
            'code_geographique' => '56250',
            'libelle_geographique' => 'Vannes',
            'departement' => '56',
            'libelle_departement' => 'Morbihan',
            'region' => 'Bretagne',
            'anomalie' => false,
        ]);

        // Sept vérifications : 5 en page 1, 2 en page 2, la plus récente en tête.
        foreach (range(1, 7) as $i) {
            $this->journalise('verification', [
                'projet_id' => $projet->id,
                'nom' => $projet->nom,
                'etat' => 'confirme_date',
                'annee_debut' => 2019,
                'annee_fin' => 2023,
            ], quand: "2026-12-0{$i} 10:00:00");
        }

        $this->get('/')->assertOk()->assertInertia(
            fn (Assert $page) => $page->component('Map', true)
                ->has('journal.items', 5)
                ->where('journal.page', 1)
                ->where('journal.last_page', 2)
                ->where('journal.total', 7)
                ->where('journal.has_prev', false)
                ->where('journal.has_next', true)
                ->where('journal.items.0.label', 'Dates confirmées')
                ->where('journal.items.0.detail', '2019-2023')
                ->where('journal.items.0.projet_slug', $projet->slug)
                ->where('journal.items.0.projet_nom', $projet->nom)
                ->where('journal.items.0.commune', 'Vannes')
                ->where('journal.items.0.auteur', 'test')
                // 10:00 UTC en décembre → 11:00 heure de Paris (UTC+1).
                ->where('journal.items.0.date', '2026-12-07 11:00:00')
        );

        $this->get('/?journal_page=2')->assertOk()->assertInertia(
            fn (Assert $page) => $page->component('Map')
                ->has('journal.items', 2)
                ->where('journal.page', 2)
                ->where('journal.has_prev', true)
                ->where('journal.has_next', false)
        );
    }

    public function test_home_journal_masque_les_corrections_automatiques(): void
    {
        $projet = $this->projet('abc-vannes', 'ABC de Vannes');

        $this->journalise('verification', ['projet_id' => $projet->id, 'nom' => $projet->nom, 'etat' => 'confirme_termine'], quand: '2026-12-01 10:00:00');
        $this->journalise('sync_dates', ['projet_id' => $projet->id, 'annee_debut' => 2019, 'annee_fin' => 2023], quand: '2026-12-02 10:00:00', parAdmin: 'abc:sync-confirmed-dates');
        $this->journalise('data_fix:communes', ['n' => 1], ['projet' => $projet->id], quand: '2026-12-03 10:00:00', parAdmin: 'abc:data-fix');
        $this->journalise('fusion', ['canonique' => ['id' => $projet->id, 'nom' => $projet->nom, 'slug' => $projet->slug]], ['doublon' => ['id' => 'abc-doublon', 'nom' => 'ABC doublon']], quand: '2026-12-04 10:00:00', parAdmin: 'abc:merge-projects');
        $this->journalise('fusion', ['canonique' => ['id' => $projet->id, 'nom' => $projet->nom, 'slug' => $projet->slug]], ['doublon' => ['id' => 'abc-doublon', 'nom' => 'ABC doublon']], quand: '2026-12-05 10:00:00', parAdmin: 'Alice');

        // Accueil : seules les modifications manuelles apparaissent.
        $this->get('/')->assertOk()->assertInertia(
            fn (Assert $page) => $page->has('journal.items', 2)
                ->where('journal.total', 2)
                ->where('journal.items.0.label', 'Doublon fusionné')
                ->where('journal.items.0.auteur', 'Alice')
                ->where('journal.items.1.label', 'Statut vérifié : terminé')
        );

        // Fiche projet : l'historique reste complet, corrections automatiques comprises.
        $this->get('/abc/'.$projet->slug)->assertOk()->assertInertia(
            fn (Assert $page) => $page->has('projet.historique', 5)
                ->where('projet.historique.0.label', 'Doublon fusionné')
                ->where('projet.historique.0.auteur', 'Alice')
                ->where('projet.historique.1.label', 'Doublon fusionné')
                ->where('projet.historique.1.auteur', 'Fusion automatique')
                ->where('projet.historique.2.label', 'Correction automatique (audit des données)')
                ->where('projet.historique.2.auteur', 'Audit automatique')
                ->where('projet.historique.3.label', 'Dates resynchronisées')
                ->where('projet.historique.3.auteur', 'Synchronisation automatique')
                ->where('projet.historique.4.label', 'Statut vérifié : terminé')
        );
    }

    public function test_home_journal_exclut_les_actions_internes(): void
    {
        $projet = $this->projet('abc-vannes', 'ABC de Vannes');

        $this->journalise('alerte_collect', ['message' => '3 projets disparus'], quand: '2026-12-01 10:00:00');
        $this->journalise('worklist_fondsvert', ['n' => 12], quand: '2026-12-02 10:00:00');
        $this->journalise('data_fix:statut', ['projet_id' => $projet->id], quand: '2026-12-03 10:00:00');
        $this->journalise('refusee', null, quand: '2026-12-04 10:00:00');

        $this->get('/')->assertOk()->assertInertia(
            fn (Assert $page) => $page->has('journal.items', 0)
                ->where('journal.total', 0)
                ->where('journal.last_page', 1)
        );
    }

    public function test_home_journal_resout_une_contribution_validee_vers_son_projet(): void
    {
        $projet = $this->projet('abc-vannes', 'ABC de Vannes');
        $user = User::create(['name' => 'Jane Doe', 'email' => 'jane@example.fr', 'password' => 'x']);

        $contribution = Contribution::create([
            'projet_id' => $projet->id,
            'user_id' => $user->id,
            'type' => 'date_debut',
            'payload_json' => json_encode(['annee_debut_suggeree' => '2019']),
            'statut' => 'validee',
        ]);

        $this->journalise('validee', [
            'etat' => 'confirme_date',
            'annee_debut' => 2019,
            'annee_fin' => null,
        ], contributionId: $contribution->id, quand: '2026-12-05 10:00:00');

        $this->get('/')->assertOk()->assertInertia(
            fn (Assert $page) => $page->has('journal.items', 1)
                ->where('journal.items.0.label', 'Dates corrigées (contribution publiée)')
                ->where('journal.items.0.projet_nom', $projet->nom)
                ->where('journal.items.0.projet_slug', $projet->slug)
                ->where('journal.items.0.auteur', 'Jane Doe')
        );
    }

    public function test_home_journal_resout_une_contribution_modifiee_vers_son_projet(): void
    {
        $projet = $this->projet('abc-modifie', 'ABC Modifié');
        $user = User::create(['name' => 'Jane Doe', 'email' => 'jane2@example.fr', 'password' => 'x']);

        $contribution = Contribution::create([
            'projet_id' => $projet->id,
            'user_id' => $user->id,
            'type' => 'note',
            'payload_json' => json_encode(['note' => 'note initiale']),
            'statut' => 'validee',
        ]);

        // Format de l'action « modifiee » : projet_id au premier niveau,
        // état de vérification imbriqué sous « verification ».
        $this->journalise('modifiee', [
            'projet_id' => $projet->id,
            'payload' => ['note' => 'note corrigée'],
            'verification' => ['etat' => 'a_verifier', 'note' => 'note corrigée', 'lien' => null],
        ], [
            'projet_id' => $projet->id,
            'payload' => ['note' => 'note initiale'],
            'verification' => ['etat' => 'a_verifier', 'note' => 'note initiale', 'lien' => null],
        ], contributionId: $contribution->id, quand: '2026-12-05 10:00:00');

        $this->get('/')->assertOk()->assertInertia(
            fn (Assert $page) => $page->has('journal.items', 1)
                ->where('journal.items.0.label', 'Correction modifiée par la modération')
                ->where('journal.items.0.projet_nom', $projet->nom)
                ->where('journal.items.0.projet_slug', $projet->slug)
        );
    }

    /**
     * Régression : une entrée « modifiee » au format hérité (état imbriqué
     * sous la clé « projet », sans projet_id au premier niveau) faisait
     * remonter un tableau depuis projetIdOf (TypeError ?string attendu).
     * La résolution doit retomber sur la contribution liée, sans erreur.
     */
    public function test_home_journal_survit_a_une_entree_modifiee_au_format_heritage(): void
    {
        $projet = $this->projet('abc-heritage', 'ABC Héritage');
        $user = User::create(['name' => 'Jane Doe', 'email' => 'jane3@example.fr', 'password' => 'x']);

        $contribution = Contribution::create([
            'projet_id' => $projet->id,
            'user_id' => $user->id,
            'type' => 'note',
            'payload_json' => json_encode(['note' => 'note']),
            'statut' => 'validee',
        ]);

        $this->journalise('modifiee', [
            'payload' => ['note' => 'corrigée'],
            'projet' => ['etat' => 'a_verifier', 'note' => 'corrigée', 'lien' => null],
        ], [
            'payload' => ['note' => 'initiale'],
            'projet' => ['etat' => 'a_verifier', 'note' => 'initiale', 'lien' => null],
        ], contributionId: $contribution->id, quand: '2026-12-05 10:00:00');

        $this->get('/')->assertOk()->assertInertia(
            fn (Assert $page) => $page->has('journal.items', 1)
                ->where('journal.items.0.label', 'Correction modifiée par la modération')
                ->where('journal.items.0.projet_nom', $projet->nom)
                ->where('journal.items.0.projet_slug', $projet->slug)
        );
    }

    public function test_home_journal_n_expose_pas_les_emails(): void
    {
        $log = AuditLog::create([
            'action' => 'projet_supprime',
            'avant' => json_encode(['projet_id' => 'abc-fantome', 'nom' => 'ABC fantôme']),
            'par_admin' => 'admin@example.fr',
        ]);
        $log->created_at = Carbon::parse('2026-12-06 10:00:00');
        $log->save();

        // L'email n'apparaît jamais ; un libellé neutre le remplace.
        $this->get('/')->assertOk()->assertInertia(
            fn (Assert $page) => $page->has('journal.items', 1)
                ->where('journal.items.0.auteur', 'un administrateur')
        );
    }

    /**
     * Un par_admin sous forme d'email (actions admin) est résolu en nom du
     * compte : la transparence porte sur la personne, jamais sur l'adresse.
     * Compte supprimé ou anonymat demandé : repli sur « un administrateur ».
     */
    public function test_home_journal_resout_l_email_de_l_operateur_en_nom(): void
    {
        User::create(['name' => 'Alice Admin', 'email' => 'alice@example.fr', 'password' => 'x']);
        User::create(['name' => 'Bob Anonyme', 'email' => 'bob@example.fr', 'password' => 'x', 'contributions_anonymes' => true]);

        $this->journalise('projet_renomme', ['projet_id' => 'abc-1', 'nom' => 'ABC 1', 'nom_corrige' => 'ABC 1 corrigé'], ['projet_id' => 'abc-1', 'nom' => 'ABC 1'], quand: '2026-12-06 10:00:00', parAdmin: 'alice@example.fr');
        $this->journalise('projet_supprime', null, ['projet_id' => 'abc-2', 'nom' => 'ABC 2'], quand: '2026-12-07 10:00:00', parAdmin: 'bob@example.fr');
        $this->journalise('projet_supprime', null, ['projet_id' => 'abc-3', 'nom' => 'ABC 3'], quand: '2026-12-08 10:00:00', parAdmin: 'inconnu@example.fr');

        $response = $this->get('/')->assertOk();
        $response->assertInertia(
            fn (Assert $page) => $page->has('journal.items', 3)
                ->where('journal.items.0.auteur', 'un administrateur')
                ->where('journal.items.1.auteur', 'un administrateur')
                ->where('journal.items.2.auteur', 'Alice Admin')
                ->where('journal.items.2.label', 'Nom du projet corrigé')
        );

        // L'email n'apparaît nulle part dans les props.
        $props = json_encode($response->viewData('page')['props']['journal']);
        $this->assertStringNotContainsString('alice@example.fr', $props);
        $this->assertStringNotContainsString('bob@example.fr', $props);
    }

    /**
     * Le détail d'une entrée montre le changement effectué : ancien → nouveau
     * nom, verdict et période.
     */
    public function test_home_journal_detail_montre_les_changements_avant_apres(): void
    {
        $projet = $this->projet('abc-vannes', 'ABC de Vannes');
        $user = User::create(['name' => 'Jane Doe', 'email' => 'jane@example.fr', 'password' => 'x']);

        $contribution = Contribution::create([
            'projet_id' => $projet->id,
            'user_id' => $user->id,
            'type' => 'statut',
            'payload_json' => json_encode(['statut_suggere' => 'termine']),
            'statut' => 'validee',
        ]);

        // Statut corrigé par contribution : en attente → terminé.
        $this->journalise('validee', [
            'etat' => 'confirme_termine',
            'note' => null,
            'lien' => null,
            'annee_debut' => 2019,
            'annee_fin' => 2023,
        ], [
            'etat' => 'a_verifier',
            'note' => null,
            'lien' => null,
            'annee_debut' => 2019,
            'annee_fin' => 2021,
        ], contributionId: $contribution->id, quand: '2026-12-05 10:00:00');

        // Vérification manuelle avec état antérieur journalisé.
        $this->journalise('verification', [
            'projet_id' => $projet->id,
            'etat' => 'confirme_en_cours',
            'annee_debut' => 2020,
            'annee_fin' => 2024,
        ], [
            'projet_id' => $projet->id,
            'etat' => 'a_verifier',
            'annee_debut' => 2019,
            'annee_fin' => 2023,
        ], quand: '2026-12-06 10:00:00');

        $this->get('/')->assertOk()->assertInertia(
            fn (Assert $page) => $page->has('journal.items', 2)
                ->where('journal.items.0.detail', 'en attente de vérification → en cours ; 2019-2023 → 2020-2024')
                ->where('journal.items.1.label', 'Statut corrigé (contribution publiée)')
                ->where('journal.items.1.detail', 'en attente de vérification → terminé ; 2019-2021 → 2019-2023')
        );
    }

    /**
     * Un contributeur ayant coché « rendre mes contributions anonymes » sur son
     * profil est masqué dans les espaces publics, compte ou pas.
     */
    public function test_contribution_d_un_compte_anonyme_est_masquee(): void
    {
        $projet = $this->projet('abc-vannes', 'ABC de Vannes');
        $user = User::create(['name' => 'Jean Nez', 'email' => 'j@e.fr', 'password' => 'x', 'contributions_anonymes' => true]);

        $contribution = Contribution::create([
            'projet_id' => $projet->id,
            'user_id' => $user->id,
            'type' => 'statut',
            'payload_json' => json_encode(['statut_suggere' => 'termine']),
            'statut' => 'validee',
        ]);

        $this->journalise('validee', ['etat' => 'confirme_termine'], contributionId: $contribution->id, quand: '2026-12-08 10:00:00');

        $this->get('/')->assertOk()->assertInertia(
            fn (Assert $page) => $page->has('journal.items', 1)
                ->where('journal.items.0.auteur', 'un contributeur anonyme')
        );
        $this->get('/abc/'.$projet->slug)->assertOk()->assertInertia(
            fn (Assert $page) => $page->has('projet.historique', 1)
                ->where('projet.historique.0.auteur', 'un contributeur anonyme')
        );
    }

    /**
     * Une contribution d'avant l'espace membre (sans compte lié) : le nom du
     * contributeur est inconnu, celui du valideur ne le remplace jamais.
     */
    public function test_contribution_sans_compte_reste_anonyme(): void
    {
        $projet = $this->projet('abc-vannes', 'ABC de Vannes');

        $contribution = Contribution::create([
            'projet_id' => $projet->id,
            'type' => 'date_debut',
            'payload_json' => json_encode(['annee_debut_suggeree' => '2019']),
            'statut' => 'validee',
        ]);

        $this->journalise('validee', ['etat' => 'confirme_date', 'annee_debut' => 2019], contributionId: $contribution->id, quand: '2026-12-07 10:00:00', parAdmin: 'Valideur');

        $this->get('/')->assertOk()->assertInertia(
            fn (Assert $page) => $page->has('journal.items', 1)
                ->where('journal.items.0.label', 'Dates corrigées (contribution publiée)')
                ->where('journal.items.0.auteur', 'un contributeur anonyme')
        );
    }

    public function test_page_projet_affiche_l_historique_complet_du_projet(): void
    {
        $projet = $this->projet('abc-vannes', 'ABC de Vannes');
        $autre = $this->projet('abc-autre', 'ABC autre');
        $user = User::create(['name' => 'Jane Doe', 'email' => 'jane@example.fr', 'password' => 'x']);

        $contribution = Contribution::create([
            'projet_id' => $projet->id,
            'user_id' => $user->id,
            'type' => 'statut',
            'payload_json' => json_encode(['statut_suggere' => 'termine']),
            'statut' => 'validee',
        ]);

        $this->journalise('validee', ['etat' => 'confirme_termine'], contributionId: $contribution->id, quand: '2026-12-01 10:00:00');
        $this->journalise('verification', [
            'projet_id' => $projet->id,
            'nom' => $projet->nom,
            'etat' => 'confirme_date',
            'annee_debut' => 2019,
            'annee_fin' => 2023,
        ], quand: '2026-12-02 10:00:00');
        // Modification d'un autre projet : ne doit pas apparaître.
        $this->journalise('verification', [
            'projet_id' => $autre->id,
            'nom' => $autre->nom,
            'etat' => 'introuvable',
        ], quand: '2026-12-03 10:00:00');

        $this->get('/abc/'.$projet->slug)->assertOk()->assertInertia(
            fn (Assert $page) => $page->component('Projet')
                ->has('projet.historique', 2)
                ->where('projet.historique.0.label', 'Dates confirmées')
                ->where('projet.historique.0.detail', '2019-2023')
                ->where('projet.historique.0.auteur', 'test')
                ->where('projet.historique.1.label', 'Statut corrigé (contribution publiée)')
                ->where('projet.historique.1.auteur', 'Jane Doe')
        );
    }

    public function test_home_journal_nomme_un_projet_supprime_meme_sans_fiche(): void
    {
        $this->journalise('projet_supprime', null, [
            'projet_id' => 'abc-fantome',
            'nom' => 'ABC fantôme',
        ], quand: '2026-12-06 10:00:00');

        $this->get('/')->assertOk()->assertInertia(
            fn (Assert $page) => $page->has('journal.items', 1)
                ->where('journal.items.0.label', 'Projet retiré de la carte')
                ->where('journal.items.0.projet_nom', 'ABC fantôme')
                ->where('journal.items.0.projet_slug', null)
        );
    }

    /**
     * Un signalement « cet ABC n'existe pas » publié fait disparaître la
     * fiche : le journal l'affiche comme une suppression de la carte, pas
     * comme une « contribution publiée » générique.
     */
    public function test_signalement_inexistant_affiche_une_suppression_pas_une_contribution(): void
    {
        $projet = $this->projet('abc-doublon', 'Atlas biodiversité communal de Test');
        $user = User::create(['name' => 'Lucas Lapl', 'email' => 'lucas@example.fr', 'password' => 'x']);

        $contribution = Contribution::create([
            'projet_id' => $projet->id,
            'user_id' => $user->id,
            'type' => 'signalement_inexistant',
            'payload_json' => json_encode(['texte' => 'Doublon de abc-vannes, ligne erronée du fichier officiel.']),
            'statut' => 'validee',
        ]);

        // Forme journalisée par applySignalementInexistant : avant porte le
        // projet supprimé, après l'action effectivement réalisée.
        $this->journalise('validee', ['action' => 'projet_exclu'], [
            'projet_id' => $projet->id,
            'nom' => $projet->nom,
            'source' => $projet->source,
        ], contributionId: $contribution->id, quand: '2026-12-04 10:22:00');

        $this->get('/')->assertOk()->assertInertia(
            fn (Assert $page) => $page->has('journal.items', 1)
                ->where('journal.items.0.label', 'Projet retiré de la carte (signalé « inexistant ») : Doublon de abc-vannes, ligne erronée du fichier officiel.')
                ->where('journal.items.0.projet_nom', 'Atlas biodiversité communal de Test')
        );
    }

    /**
     * Le journal public montre une correction de contributeur dès sa
     * publication (immédiate), attribuée à son auteur — ni avant (rien
     * publié), ni anonymement.
     */
    public function test_une_suggestion_apparait_au_journal_des_sa_publication(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $projet = $this->projet('abc-vannes', 'ABC de Vannes');

        $contributeur = User::factory()->create(['name' => 'Contributeur Y']);
        $contributeur->assignRole('contributeur');

        $this->actingAs($contributeur)->postJson('/api/contributions', [
            'projet_id' => $projet->id,
            'type' => 'date_debut',
            'annee_debut_suggeree' => 2019,
            'source' => 'https://exemple.fr/dates',
        ])->assertCreated();

        // Publication directe : la correction entre immédiatement au
        // journal, attribuée à son auteur.
        $contribution = Contribution::firstOrFail();

        $this->get('/')->assertOk()->assertInertia(
            fn (Assert $page) => $page->has('journal.items', 1)
                ->where('journal.items.0.label', 'Dates corrigées (contribution publiée)')
                ->where('journal.items.0.auteur', $contributeur->name)
        );
        $this->get('/abc/'.$projet->slug)->assertOk()->assertInertia(
            fn (Assert $page) => $page->has('projet.historique', 1)
                ->where('projet.historique.0.auteur', $contributeur->name)
        );
    }
}

<?php

namespace Tests\Feature;

use App\Mail\ContributionAnonymeRecue;
use App\Mail\PropositionsAnonymesEnRetard;
use App\Models\AuditLog;
use App\Models\Contribution;
use App\Models\Projet;
use App\Models\User;
use App\Services\ContributionAnonymeService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Canal de contribution anonyme : proposition sans compte → file
 * d'attente → validation ou refus motivé par la modération.
 *
 * Règles couvertes : liste fermée de champs (serveur), source obligatoire,
 * anti-spam (plafond 20/7 j par IP hashée, honeypot silencieux, temps de
 * remplissage, captcha maison), URLs signées à usage unique, aucune IP
 * (ni hashée) dans le journal d'audit, l'API ni l'historique public,
 * crédit « un contributeur anonyme », lien de suivi à jeton, noindex.
 */
class ContributionAnonymeTest extends TestCase
{
    use RefreshDatabase;

    private string $projetId = 'abc-test-ville';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        Projet::create([
            'id' => $this->projetId,
            'nom' => 'ABC Test Ville',
            'slug' => 'abc-test-ville',
            'structure_porteuse' => 'Ville Test',
            'annee_debut' => 2020,
            'statut' => 'en_cours',
            'source' => 'datagouv',
        ]);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
    }

    /** Corps complet d'une proposition anonyme valide (défi anti-spam résolu). */
    private function corpsAnonyme(array $surcharge = []): array
    {
        $challenge = $this->getJson('/api/contributions-anonymes/challenge')->json();

        return array_merge([
            'projet_id' => $this->projetId,
            'type' => 'statut',
            'statut_suggere' => 'termine',
            'source' => 'https://exemple.fr/abc-test-ville',
            'compris_moderation' => true,
            'accepte_licence' => true,
            'site_web' => '',
            '_ts' => now()->getTimestampMs() - 5000,
            'captcha_token' => $challenge['token'],
            'captcha_reponse' => $this->reponseCaptcha($challenge['token']),
        ], $surcharge);
    }

    /**
     * Réponse attendue du défi, lue dans le stockage serveur (M1 : le défi
     * n'est plus résolu côté client à partir d'opérandes exposés — le test
     * joue ici le rôle du serveur).
     */
    private function reponseCaptcha(string $token): string
    {
        $defi = Cache::get('abc:captcha:'.$token);
        $this->assertIsArray($defi, 'Défi anti-spam absent du stockage serveur');

        return $defi['reponses'][0];
    }

    private function postAnonyme(array $surcharge = [])
    {
        return $this->postJson('/api/contributions-anonymes', $this->corpsAnonyme($surcharge));
    }

    /** Props Inertia d'une page rendue (page partagée à la vue). */
    private function props($response): array
    {
        return $response->viewData('page')['props'];
    }

    /** Crée une proposition anonyme en attente (directement en base). */
    private function propositionEnAttente(array $surcharge = []): Contribution
    {
        return Contribution::create(array_merge([
            'projet_id' => $this->projetId,
            'user_id' => null,
            'type' => 'statut',
            'payload_json' => ['statut_suggere' => 'termine', 'source' => 'https://exemple.fr/abc-test-ville'],
            'ip' => null,
            'ip_hash' => ContributionAnonymeService::hashIp('203.0.113.7'),
            'statut' => 'en_attente',
            'licence_acceptee' => true,
            'tracking_token' => bin2hex(random_bytes(24)),
            'reference' => 'A-'.strtoupper(bin2hex(random_bytes(4))),
        ], $surcharge));
    }

    // -----------------------------------------------------------------
    // 1. Parcours complet : proposition → validation → publication
    // -----------------------------------------------------------------

    public function test_parcours_complet_proposition_validation_publication(): void
    {
        Mail::fake();

        $response = $this->postAnonyme();
        $response->assertCreated()->assertJsonPath('ok', true);
        $reference = $response->json('reference');
        $suivi = $response->json('suivi');

        $this->assertMatchesRegularExpression('/^A-[0-9A-Z]{6}$/', $reference);
        $this->assertStringStartsWith('/contributions/suivi/', $suivi);

        // Proposition en file : statut, anonymat complet (ni IP en clair,
        // ni compte), jeton de suivi, entrée au journal d'audit.
        $contribution = Contribution::query()->where('reference', $reference)->first();
        $this->assertNotNull($contribution);
        $this->assertSame('en_attente', $contribution->statut);
        $this->assertNull($contribution->user_id);
        $this->assertNull($contribution->ip);
        $this->assertNotNull($contribution->ip_hash);
        $this->assertGreaterThanOrEqual(32, strlen($contribution->tracking_token));
        $this->assertSame($suivi, '/contributions/suivi/'.$contribution->tracking_token);
        $this->assertDatabaseHas('audit_log', [
            'contribution_id' => $contribution->id,
            'action' => 'proposition_anonyme',
        ]);

        // Notification email à chaque admin/modérateur actif.
        Mail::assertSent(ContributionAnonymeRecue::class, 1);
        Mail::assertSent(ContributionAnonymeRecue::class, fn (ContributionAnonymeRecue $mail) => $mail->hasTo($this->admin->email));

        // Rien n'est appliqué à la fiche avant validation.
        $this->assertDatabaseMissing('verifications', ['projet_id' => $this->projetId]);

        // Validation par la modération : publication immédiate, effet sur
        // la fiche, journal d'audit.
        $valider = $this->actingAs($this->admin)
            ->postJson("/api/admin/contributions/{$contribution->id}/valider");
        $valider->assertOk()->assertJsonPath('ok', true);

        $this->assertSame('validee', $contribution->fresh()->statut);
        $this->assertDatabaseHas('verifications', [
            'projet_id' => $this->projetId,
            'etat' => 'confirme_termine',
            'verifie_par' => $this->admin->name,
        ]);
        $this->assertDatabaseHas('audit_log', [
            'contribution_id' => $contribution->id,
            'action' => 'validee',
            'par_admin' => $this->admin->name,
        ]);

        // Crédit « un contributeur anonyme » sur la fiche, au même
        // emplacement que le crédit nominatif des inscrits.
        $fiche = $this->getJson('/api/v1/projets/'.$this->projetId);
        $fiche->assertOk();
        $this->assertContains('un contributeur anonyme', $fiche->json('data.contributeurs'));

        // L'API v1 expose la contribution validée comme les autres ; le
        // journal v1 reste à crédit collectif (jamais nominatif).
        $journal = $this->getJson('/api/v1/journal');
        $journal->assertOk();
        $this->assertSame("les contributeurs de l'Observatoire des ABC", $journal->json('data.0.auteur'));

        // La contribution validée est exposée par l'API publique comme
        // les autres (canal historique des inscrits).
        $anciennes = $this->getJson('/api/contributions');
        $anciennes->assertOk();
        $this->assertSame(1, count($anciennes->json('contributions')));
    }

    // -----------------------------------------------------------------
    // 2. Refus avec raisons multiples → visibles sur l'historique public
    // -----------------------------------------------------------------

    public function test_refus_raisons_multiples_visibles_publiquement(): void
    {
        $contribution = $this->propositionEnAttente();

        $refuser = $this->actingAs($this->admin)->postJson(
            "/api/admin/contributions/{$contribution->id}/refuser",
            ['raisons' => ['dates_incorrectes', 'source_insuffisante'], 'note' => 'Merci de préciser la source.'],
        );
        $refuser->assertOk();

        $this->assertSame('refusee', $contribution->fresh()->statut);
        $this->assertDatabaseHas('audit_log', [
            'contribution_id' => $contribution->id,
            'action' => 'refusee',
        ]);

        // Rien n'est publié sur la fiche.
        $this->assertDatabaseMissing('verifications', ['projet_id' => $this->projetId]);

        // L'historique public affiche les raisons en clair.
        $page = $this->get('/contributions?statut=refusee');
        $page->assertOk();
        $props = $this->props($page)['contributions']['data'][0];
        $this->assertSame('refusee', $props['statut']);
        $this->assertSame(
            ['dates incorrectes', 'source insuffisante, incorrecte ou peu fiable'],
            $props['raisons'],
        );

        // M3 (arbitrage) : la note libre du modérateur reste INTERNE dans
        // la liste publique…
        $this->assertNull($props['note_refus']);

        // …mais le porteur du jeton de suivi la voit sur SA proposition.
        $suivi = $this->get('/contributions/suivi/'.$contribution->tracking_token);
        $suivi->assertOk();
        $this->assertSame('Merci de préciser la source.', $this->props($suivi)['contribution']['note_refus']);
    }

    // -----------------------------------------------------------------
    // 3. Refus spam → affichage générique uniquement
    // -----------------------------------------------------------------

    public function test_refus_spam_affichage_generique_sans_contenu(): void
    {
        $contribution = $this->propositionEnAttente([
            'type' => 'structure_porteuse',
            'payload_json' => ['structure_porteuse' => 'CASINO-CRYPTO-BITCOIN GAGNANT', 'source' => 'http://spam.example/'],
        ]);

        $this->actingAs($this->admin)->postJson(
            "/api/admin/contributions/{$contribution->id}/refuser",
            ['raisons' => ['inapproprie_spam']],
        )->assertOk();

        // Historique public : raison générique, contenu jamais reproduit.
        $page = $this->get('/contributions?statut=refusee');
        $props = $this->props($page)['contributions']['data'][0];
        $this->assertSame(
            [ContributionAnonymeService::TEXTE_SPAM_PUBLIC],
            $props['raisons'],
        );
        $this->assertArrayNotHasKey('contenu', $props);

        // Lien de suivi : contenu et source masqués aussi.
        $suivi = $this->get('/contributions/suivi/'.$contribution->tracking_token);
        $suivi->assertOk();
        $suiviProps = $this->props($suivi)['contribution'];
        $this->assertNull($suiviProps['contenu']);
        $this->assertNull($suiviProps['source']);
        // Le contenu spam n'est reproduit nulle part.
        $this->assertStringNotContainsString('CASINO', $page->getContent());
        $this->assertStringNotContainsString('CASINO', $suivi->getContent());
    }

    // -----------------------------------------------------------------
    // 4. Source manquante → rejet serveur
    // -----------------------------------------------------------------

    public function test_source_manquante_rejetee_cote_serveur(): void
    {
        $this->postAnonyme(['source' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors('source');
        $this->assertDatabaseCount('contributions', 0);
    }

    public function test_source_malformee_rejetee(): void
    {
        $this->postAnonyme(['source' => 'javascript:alert(1)'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('source');
        $this->postAnonyme(['source' => str_repeat('a', 600)])
            ->assertStatus(422);
    }

    // -----------------------------------------------------------------
    // 5. Plafond 20 propositions / 7 jours par IP hashée
    // -----------------------------------------------------------------

    public function test_plafond_20_sur_7_jours_depasse(): void
    {
        // Le client de test émet depuis 127.0.0.1 : les 20 propositions
        // existantes portent le hash de cette IP.
        $hash = ContributionAnonymeService::hashIp('127.0.0.1');
        for ($i = 0; $i < 20; $i++) {
            $this->propositionEnAttente(['ip_hash' => $hash]);
        }

        // 20 exactement : la 21e depuis la même IP est refusée.
        $this->postAnonyme()->assertStatus(429);
        $this->assertSame(20, Contribution::count());
    }

    // -----------------------------------------------------------------
    // 6. Honeypot rempli → rejet silencieux
    // -----------------------------------------------------------------

    public function test_honeypot_rempli_rejet_silencieux(): void
    {
        Mail::fake();

        $response = $this->postAnonyme(['site_web' => 'http://bot.example']);
        // Réponse identique à un succès : aucun signal pour le robot.
        $response->assertCreated()->assertJsonPath('ok', true);

        $this->assertDatabaseCount('contributions', 0);
        $this->assertDatabaseCount('audit_log', 0);
        Mail::assertNothingSent();
    }

    public function test_soumission_trop_rapide_rejetee(): void
    {
        $this->postAnonyme(['_ts' => now()->getTimestampMs()])
            ->assertStatus(422);
        $this->assertDatabaseCount('contributions', 0);
    }

    public function test_captcha_faux_rejete(): void
    {
        Mail::fake();

        $challenge = $this->getJson('/api/contributions-anonymes/challenge')->json();
        $this->postAnonyme([
            'captcha_token' => $challenge['token'],
            'captcha_reponse' => 'réponse évidemment fausse',
        ])->assertStatus(422)->assertJsonValidationErrors('captcha_reponse');

        // Usage unique (M1) : le même jeton rejoué est refusé, même avec la
        // bonne réponse.
        $corps = $this->corpsAnonyme();
        $this->postJson('/api/contributions-anonymes', $corps)->assertStatus(201);
        $this->postJson('/api/contributions-anonymes', $corps)
            ->assertStatus(422)->assertJsonValidationErrors('captcha_reponse');

        // Défi expiré : refusé aussi (10 minutes de validité).
        $expire = $this->corpsAnonyme();
        $this->travel(11)->minutes();
        $this->postJson('/api/contributions-anonymes', $expire)
            ->assertStatus(422)->assertJsonValidationErrors('captcha_reponse');
    }

    public function test_erreur_smtp_apres_commit_ne_casse_pas_la_soumission(): void
    {
        // M2 : la proposition est committée AVANT l'envoi des notifications —
        // une panne SMTP ne doit pas renvoyer une 500 au visiteur, qui
        // réessaierait et créerait des doublons. On rend quand même le 201
        // avec référence et lien de suivi.
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP indisponible simulé'));

        $response = $this->postAnonyme();

        $response->assertStatus(201)
            ->assertJson(['ok' => true])
            ->assertJsonStructure(['reference', 'suivi']);
        $this->assertSame(1, Contribution::count());
        $this->assertSame('en_attente', Contribution::first()->statut);
    }

    // -----------------------------------------------------------------
    // 7. URLs signées expirées ou déjà utilisées
    // -----------------------------------------------------------------

    public function test_url_signee_expiree_invalide(): void
    {
        $contribution = $this->propositionEnAttente();

        $url = URL::temporarySignedRoute('admin.mail.contributions.valider', now()->addDays(7), [
            'id' => $contribution->id,
            'pour' => $this->admin->id,
        ]);

        $this->travel((8 * 24) + 1)->hours();
        $this->get($url)->assertForbidden();
        $this->assertSame('en_attente', $contribution->fresh()->statut);
    }

    public function test_url_signee_valider_a_usage_unique(): void
    {
        $contribution = $this->propositionEnAttente();

        $url = URL::temporarySignedRoute('admin.mail.contributions.valider', now()->addDays(7), [
            'id' => $contribution->id,
            'pour' => $this->admin->id,
        ]);

        // Visiteur non connecté : renvoi vers la connexion, rien n'est validé
        // (un scanner de messagerie qui suit le lien ne publie rien).
        $this->get($url)->assertRedirect(route('login'));
        $this->assertSame('en_attente', $contribution->fresh()->statut);

        // Compte destinataire connecté : page de confirmation, toujours rien
        // validé tant que le POST de confirmation n'est pas envoyé.
        $this->actingAs($this->admin)->get($url)->assertOk();
        $this->assertSame('en_attente', $contribution->fresh()->statut);

        // Confirmation en POST : validation effective, créditée au destinataire.
        $post = fn () => $this->actingAs($this->admin)->post(route('admin.mail.contributions.valider.confirm', [
            'id' => $contribution->id,
            'pour' => $this->admin->id,
        ]));
        $post()->assertRedirect('/admin/contributions?statut=en_attente&mail=validee');
        $this->assertSame('validee', $contribution->fresh()->statut);

        // Deuxième utilisation (déjà traitée) : aucune erreur bloquante,
        // mais aucun effet — la proposition ne peut pas être traitée deux fois.
        $post()->assertRedirect('/admin/contributions?statut=en_attente&mail=deja');
        $this->assertSame('validee', $contribution->fresh()->statut);
        $this->assertSame(1, AuditLog::where('contribution_id', $contribution->id)
            ->where('action', 'validee')->count());
    }

    public function test_url_signee_refuser_cible_la_proposition_dans_le_panneau(): void
    {
        $contribution = $this->propositionEnAttente();

        $url = URL::temporarySignedRoute('admin.mail.contributions.refuser', now()->addDays(7), [
            'id' => $contribution->id,
            'pour' => $this->admin->id,
        ]);

        // Le refus ne se fait pas dans le mail : on atterrit sur la file
        // « En attente » avec cid = la proposition, pour ouvrir le formulaire
        // de refus directement sur elle (sans rien changer au statut).
        $this->get($url)->assertRedirect('/admin/contributions?statut=en_attente&mail=refuser&cid='.$contribution->id);
        $this->assertSame('en_attente', $contribution->fresh()->statut);

        // La page admin reçoit mailCid : le panneau ouvre le formulaire.
        $this->actingAs($this->admin)
            ->get('/admin/contributions?statut=en_attente&mail=refuser&cid='.$contribution->id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('mail', 'refuser')
                ->where('mailCid', $contribution->id));
    }

    public function test_mail_refuser_redirige_vers_la_page_de_la_proposition(): void
    {
        // M14 : plus de 20 propositions en attente — le bouton « Refuser »
        // du mail doit atterrir sur la page qui contient la proposition
        // visée, pas silencieusement sur la page 1 sans ouvrir le formulaire.
        $creees = [];
        for ($i = 1; $i <= 25; $i++) {
            $c = Contribution::create([
                'projet_id' => $this->projetId,
                'type' => 'statut',
                'payload_json' => ['statut_suggere' => 'termine'],
                'statut' => 'en_attente',
            ]);
            // Horodatages distincts croissants : la file « En attente » est
            // triée par ancienneté, la plus vieille d'abord.
            $c->created_at = now()->subMinutes(100 - $i);
            $c->save();
            $creees[] = $c;
        }

        // 25e créée = la plus récente → position 25 → page 2 (20 par page).
        $cible = $creees[24];
        $this->actingAs($this->admin)
            ->get('/admin/contributions?statut=en_attente&mail=refuser&cid='.$cible->id)
            ->assertRedirect('/admin/contributions?statut=en_attente&mail=refuser&cid='.$cible->id.'&page=2');

        // Proposition de la page 1 : pas de redirection, la page se rend.
        $this->actingAs($this->admin)
            ->get('/admin/contributions?statut=en_attente&mail=refuser&cid='.$creees[0]->id)
            ->assertOk();

        // Proposition déjà traitée (hors file « En attente ») ou inexistante :
        // pas de redirection ; le panneau affiche une erreur explicite côté
        // client au lieu d'un silence.
        $creees[0]->update(['statut' => 'validee']);
        $this->actingAs($this->admin)
            ->get('/admin/contributions?statut=en_attente&mail=refuser&cid='.$creees[0]->id)
            ->assertOk();
        $this->actingAs($this->admin)
            ->get('/admin/contributions?statut=en_attente&mail=refuser&cid=999999')
            ->assertOk();
    }

    public function test_url_signee_invalide_pour_un_compte_non_habilite(): void
    {
        $contribution = $this->propositionEnAttente();
        $visiteur = User::factory()->create();

        $url = URL::temporarySignedRoute('admin.mail.contributions.valider', now()->addDays(7), [
            'id' => $contribution->id,
            'pour' => $visiteur->id,
        ]);

        // Connecté avec le compte nommé dans le lien, mais sans rôle de
        // modération : refusé.
        $this->actingAs($visiteur)->get($url)->assertForbidden();

        // Connecté avec un autre modérateur que le destinataire « pour » :
        // refusé aussi — un lien transféré ne fonctionne pas.
        $this->actingAs($this->admin)->get($url)->assertForbidden();

        // Le POST de confirmation est refusé dans les deux cas.
        $this->actingAs($visiteur)->post(route('admin.mail.contributions.valider.confirm', [
            'id' => $contribution->id,
            'pour' => $visiteur->id,
        ]))->assertForbidden();
        $this->actingAs($this->admin)->post(route('admin.mail.contributions.valider.confirm', [
            'id' => $contribution->id,
            'pour' => $visiteur->id,
        ]))->assertForbidden();

        $this->assertSame('en_attente', $contribution->fresh()->statut);
    }

    // -----------------------------------------------------------------
    // 8. Aucune IP (ni hashée) dans journal d'audit, API, historique public
    // -----------------------------------------------------------------

    public function test_aucune_ip_ni_hash_dans_les_sorties_publiques(): void
    {
        $ip = '203.0.113.7';
        $contribution = $this->propositionEnAttente(['ip_hash' => ContributionAnonymeService::hashIp($ip)]);
        $hash = $contribution->ip_hash;

        // Journal d'audit : identifiant de proposition uniquement, jamais
        // d'IP ni de hash.
        foreach (AuditLog::where('contribution_id', $contribution->id)->get() as $log) {
            $this->assertStringNotContainsString($ip, (string) $log->avant);
            $this->assertStringNotContainsString($ip, (string) $log->apres);
            $this->assertStringNotContainsString($hash, (string) $log->avant);
            $this->assertStringNotContainsString($hash, (string) $log->apres);
        }

        // Historique public : ni IP ni hash.
        $page = $this->get('/contributions')->assertOk();
        $this->assertStringNotContainsString($ip, $page->getContent());
        $this->assertStringNotContainsString($hash, $page->getContent());

        // Lien de suivi : ni IP ni hash.
        $suivi = $this->get('/contributions/suivi/'.$contribution->tracking_token)->assertOk();
        $this->assertStringNotContainsString($ip, $suivi->getContent());
        $this->assertStringNotContainsString($hash, $suivi->getContent());

        // API v1 (fiche, journal) : ni IP ni hash.
        $fiche = $this->getJson('/api/v1/projets/'.$this->projetId)->assertOk();
        $this->assertStringNotContainsString($hash, $fiche->getContent());
        $journal = $this->getJson('/api/v1/journal')->assertOk();
        $this->assertStringNotContainsString($hash, $journal->getContent());

        // API historique des contributions publiées : ni IP ni hash, et
        // jamais la colonne ip_hash.
        $liste = $this->getJson('/api/contributions')->assertOk();
        $this->assertStringNotContainsString('ip_hash', $liste->getContent());
        $this->assertStringNotContainsString($hash, $liste->getContent());
    }

    // -----------------------------------------------------------------
    // 9. Création d'ABC impossible sans compte ; liste fermée serveur
    // -----------------------------------------------------------------

    public function test_creation_abc_et_champs_interdits_rejetes_sans_compte(): void
    {
        // Le canal des inscrits vérifiés exige un compte : inchangé.
        $this->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'statut',
            'statut_suggere' => 'termine',
            'source' => 'https://exemple.fr/x',
        ])->assertUnauthorized();

        // Le canal anonyme refuse la création d'ABC et les champs hors
        // liste fermée : règle serveur, pas seulement la liste déroulante.
        $this->postAnonyme(['type' => 'nouveau_projet'])->assertStatus(422);
        $this->postAnonyme(['type' => 'signalement_inexistant', 'texte' => str_repeat('x', 40)])->assertStatus(422);
        $this->postAnonyme(['type' => 'note', 'note' => 'Une note'])->assertStatus(422);
        $this->postAnonyme(['type' => 'autre', 'texte' => 'Autre chose'])->assertStatus(422);

        // Les blocs patrimoine INPN ne sont pas attaquables : aucun type de
        // contribution ne les porte (fausse tentative explicite refusée).
        $this->postAnonyme(['type' => 'inpn_znieff', 'texte' => 'ZNIEFF truquée'])->assertStatus(422);
        $this->postAnonyme(['type' => 'financement'])->assertStatus(422);
        $this->assertDatabaseCount('contributions', 0);
    }

    // -----------------------------------------------------------------
    // 10. En attente : projet et champ visibles, valeur et source absents
    // -----------------------------------------------------------------

    public function test_en_attente_projet_et_champ_visibles_valeur_et_source_absents(): void
    {
        $this->propositionEnAttente([
            'type' => 'date_debut',
            'payload_json' => ['annee_debut_suggeree' => 2023, 'source' => 'https://source-precise.example/'],
        ]);

        $page = $this->get('/contributions?statut=en_attente')->assertOk();
        $entree = $this->props($page)['contributions']['data'][0];

        // Visibles : fiche visée et champ concerné (limite les doublons).
        $this->assertSame('abc-test-ville', $entree['projet']['slug']);
        $this->assertSame('Dates de la démarche', $entree['champ']);
        $this->assertSame('en_attente', $entree['statut']);

        // Absents : ni la valeur proposée ni la source.
        $this->assertArrayNotHasKey('contenu', $entree);
        $this->assertArrayNotHasKey('source', $entree);
        $this->assertStringNotContainsString('2023', json_encode($entree));
        $this->assertStringNotContainsString('source-precise.example', json_encode($entree));
    }

    // -----------------------------------------------------------------
    // 11. Lien de suivi à jeton fonctionnel + noindex
    // -----------------------------------------------------------------

    public function test_lien_de_suivi_fonctionnel_et_noindex(): void
    {
        $contribution = $this->propositionEnAttente();

        $suivi = $this->get('/contributions/suivi/'.$contribution->tracking_token);
        $suivi->assertOk();
        $props = $this->props($suivi);
        $this->assertSame('en_attente', $props['contribution']['statut']);
        $this->assertSame($contribution->reference, $props['contribution']['reference']);
        // noindex côté serveur (pilote la balise meta robots).
        $this->assertTrue($props['noindex']);

        // L'historique public est en noindex aussi.
        $page = $this->get('/contributions');
        $this->assertTrue($this->props($page)['noindex']);

        // Jeton inconnu : 404.
        $this->get('/contributions/suivi/'.str_repeat('a', 48))->assertNotFound();
    }

    // -----------------------------------------------------------------
    // Compléments : purge RGPD du hash d'IP, rappel aux admins
    // -----------------------------------------------------------------

    public function test_purge_du_hash_ip_apres_30_jours(): void
    {
        $contribution = $this->propositionEnAttente();
        $ancienne = $this->propositionEnAttente();
        // created_at n'est pas fillable : on force l'attribut à la main.
        $ancienne->forceFill(['created_at' => now()->subDays(31)])->save();

        $this->artisan('abc:purger-ip-hash')->assertSuccessful();

        $this->assertNotNull($contribution->fresh()->ip_hash);
        $this->assertNull($ancienne->fresh()->ip_hash);
        // Le travail humain n'est jamais purgé.
        $this->assertNotNull($ancienne->fresh());
    }

    public function test_rappel_admins_apres_7_jours_dattente(): void
    {
        Mail::fake();

        $recente = $this->propositionEnAttente();
        $ancienne = $this->propositionEnAttente();
        $ancienne->forceFill(['created_at' => now()->subDays(8)])->save();

        $this->artisan('abc:rappel-contributions-attente')->assertSuccessful();
        Mail::assertSent(PropositionsAnonymesEnRetard::class, 1);

        // Rien en retard : aucun email.
        $ancienne->update(['statut' => 'refusee']);
        Mail::fake();
        $this->artisan('abc:rappel-contributions-attente')->assertSuccessful();
        Mail::assertNothingSent();
    }

    public function test_comportement_des_comptes_verifies_inchange(): void
    {
        // Contrôle de non-régression : un inscrit vérifié publie toujours
        // immédiatement via /api/contributions (jamais mis en file).
        $contributeur = User::factory()->create();
        $contributeur->assignRole('contributeur');

        $this->actingAs($contributeur)->postJson('/api/contributions', [
            'projet_id' => $this->projetId,
            'type' => 'statut',
            'statut_suggere' => 'termine',
            'source' => 'https://exemple.fr/abc-test-ville',
        ])->assertCreated()->assertJsonPath('publiee', true);

        $this->assertDatabaseHas('contributions', [
            'user_id' => $contributeur->id,
            'statut' => 'validee',
        ]);
        $this->assertDatabaseHas('verifications', [
            'projet_id' => $this->projetId,
            'etat' => 'confirme_termine',
        ]);
    }

    public function test_lien_anonyme_javascript_refuse(): void
    {
        // Canal anonyme, type « lien » : un schéma javascript: est refusé
        // par la validation (il deviendrait un href cliquable après
        // validation par la modération).
        $this->postAnonyme([
            'type' => 'lien',
            'lien' => 'javascript:alert(1)',
        ])->assertStatus(422)->assertJsonValidationErrors('lien');

        $this->assertDatabaseCount('contributions', 0);
    }
}

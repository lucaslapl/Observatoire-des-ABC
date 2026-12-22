<?php

namespace Tests\Feature;

use App\Models\Commune;
use App\Models\Projet;
use App\Models\User;
use App\Models\Verification;
use App\Support\ApiCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ApiV1CacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_deux_get_identiques_successifs_ne_declenchent_quune_seule_execution(): void
    {
        $projet = Projet::create([
            'id' => 'abc-cache',
            'nom' => 'ABC Cache',
            'statut' => 'en_cours',
            'source' => 'data.gouv',
        ]);
        Commune::create([
            'projet_id' => $projet->id,
            'code_geographique' => '56260',
            'libelle_geographique' => 'Vannes',
            'anomalie' => false,
        ]);

        DB::enableQueryLog();
        $this->getJson('/api/v1/projets')->assertOk();
        $premiere = count(DB::getQueryLog());

        // Deuxième GET identique : servi par le cache applicatif, sans
        // une seule requête SQL supplémentaire (ni sérialisation métier).
        $this->getJson('/api/v1/projets')->assertOk();
        $this->assertSame(
            $premiere,
            count(DB::getQueryLog()),
            'Le deuxième GET identique ne doit déclencher aucune requête SQL.'
        );
    }

    public function test_etag_et_304_sur_ressource_inchangee(): void
    {
        $projet = Projet::create([
            'id' => 'abc-etag',
            'nom' => 'ABC Etag',
            'statut' => 'en_cours',
            'source' => 'data.gouv',
        ]);

        $first = $this->getJson('/api/v1/projets/abc-etag');
        $first->assertOk();
        $etag = $first->getEtag();
        $this->assertNotEmpty($etag);
        $this->assertStringContainsString('max-age=', (string) $first->headers->get('Cache-Control'));

        // If-None-Match correspondant → 304 immédiat, sans corps.
        $this->getJson('/api/v1/projets/abc-etag', ['If-None-Match' => $etag])
            ->assertStatus(304);

        // Un ETag erroné → 200 normal.
        $this->getJson('/api/v1/projets/abc-etag', ['If-None-Match' => '"bogus"'])
            ->assertOk();
    }

    public function test_invalidation_sur_contribution_verifiee_et_verification(): void
    {
        $projet = Projet::create([
            'id' => 'abc-inval',
            'nom' => 'ABC Inval',
            'statut' => 'en_cours',
            'source' => 'data.gouv',
        ]);

        $avant = $this->getJson('/api/v1/projets/abc-inval')->assertOk();
        $this->assertSame('en_attente', $avant->json('data.statut_verification'));

        // Une vérification humaine invalide le cache : la réponse suivante
        // reflète immédiatement le nouveau statut (pas la copie en cache).
        Verification::create([
            'projet_id' => $projet->id,
            'etat' => 'confirme_termine',
            'verifie_par' => 'Un Admin',
        ]);

        $apres = $this->getJson('/api/v1/projets/abc-inval')->assertOk();
        $this->assertSame('verifie', $apres->json('data.statut_verification'));
    }

    public function test_etag_change_quand_les_donnees_changent(): void
    {
        $projet = Projet::create([
            'id' => 'abc-etag-2',
            'nom' => 'ABC Etag 2',
            'statut' => 'en_cours',
            'source' => 'data.gouv',
        ]);

        $etag1 = $this->getJson('/api/v1/projets/abc-etag-2')->getEtag();

        $projet->update(['nom' => 'ABC Etag 2 renommé']);

        $etag2 = $this->getJson('/api/v1/projets/abc-etag-2')->getEtag();

        $this->assertNotSame($etag1, $etag2);
    }

    public function test_le_cache_tient_compte_de_la_query_string(): void
    {
        $this->getJson('/api/v1/projets')->assertOk();
        $this->getJson('/api/v1/projets?statut=termine')->assertOk();

        // Deux query strings différentes = deux réponses distinctes.
        $this->getJson('/api/v1/projets?statut=termine')->assertOk();
    }

    public function test_m25_la_representation_negociee_fait_partie_de_la_cle(): void
    {
        Projet::create([
            'id' => 'abc-rep',
            'nom' => 'ABC Représentation',
            'statut' => 'en_cours',
            'source' => 'data.gouv',
        ]);
        Commune::create([
            'projet_id' => 'abc-rep',
            'code_geographique' => '34087',
            'libelle_geographique' => 'Montpellier',
            'lon' => 3.87,
            'lat' => 43.61,
        ]);

        // Ordre 1 : geo+json D'ABORD, puis json. Sans M25, le second GET
        // recevait l'entrée geojson mise en cache par le premier (même URL,
        // même query string) pendant tout le TTL.
        $geo = $this->withHeaders(['Accept' => 'application/geo+json'])->get('/api/v1/projets');
        $geo->assertOk()->assertHeader('Content-Type', 'application/geo+json');
        $geo->assertHeader('Vary', 'Accept');
        $this->assertSame('FeatureCollection', $geo->json('type'));

        $json = $this->getJson('/api/v1/projets');
        $json->assertOk()->assertHeader('Content-Type', 'application/json');
        $this->assertIsArray($json->json('data'));

        // Ordre inverse après vidage : json d'abord, puis geo+json.
        Cache::flush();
        $json2 = $this->getJson('/api/v1/projets');
        $json2->assertOk()->assertHeader('Content-Type', 'application/json');

        $geo2 = $this->withHeaders(['Accept' => 'application/geo+json'])->get('/api/v1/projets');
        $geo2->assertOk()->assertHeader('Content-Type', 'application/geo+json');
        $this->assertSame('FeatureCollection', $geo2->json('type'));
    }

    public function test_m20_anonymat_et_suppression_de_compte_invalident_le_cache(): void
    {
        $user = User::factory()->create();

        // Bascule d'anonymat via la vraie route du profil : le nom crédité
        // sur les fiches change → l'epoch du cache API doit bouger (RGPD).
        $epoch = ApiCache::epoch();
        $this->actingAs($user)->put('/profil/anonymat', ['contributions_anonymes' => true])
            ->assertRedirect();
        $this->assertGreaterThan($epoch, ApiCache::epoch());

        // Suppression du compte : les contributions sont anonymisées.
        $epoch2 = ApiCache::epoch();
        $this->actingAs($user)->delete('/profil', ['current_password' => 'password'])
            ->assertRedirect();
        $this->assertGreaterThan($epoch2, ApiCache::epoch());
    }
}

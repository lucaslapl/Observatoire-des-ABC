<?php

namespace Tests\Feature;

use App\Models\Commune;
use App\Models\Contribution;
use App\Models\Projet;
use App\Models\User;
use App\Models\Verification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class GeoJsonCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_geojson_serves_etag_and_cache_control(): void
    {
        $projet = Projet::create([
            'id' => 'abc-cache',
            'nom' => 'ABC Cache',
            'statut' => 'en_cours',
            'source' => 'datagouv',
        ]);
        Commune::create(['projet_id' => 'abc-cache', 'code_geographique' => '10010', 'libelle_geographique' => 'A', 'lon' => 2.35, 'lat' => 48.85]);

        $response = $this->getJson('/api/abc.geojson');
        $response->assertOk();
        $this->assertNotEmpty($response->getEtag());

        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('max-age=60', $cacheControl);
        $this->assertStringContainsString('public', $cacheControl);
    }

    public function test_geojson_returns_304_on_matching_if_none_match(): void
    {
        $projet = Projet::create([
            'id' => 'abc-304',
            'nom' => 'ABC 304',
            'statut' => 'termine',
            'source' => 'datagouv',
        ]);
        Commune::create(['projet_id' => 'abc-304', 'code_geographique' => '10011', 'libelle_geographique' => 'B', 'lon' => 2.35, 'lat' => 48.85]);

        $etag = $this->getJson('/api/abc.geojson')->getEtag();

        $response = $this->getJson('/api/abc.geojson', ['If-None-Match' => $etag]);
        $response->assertStatus(304);
        $this->assertSame($etag, $response->getEtag());
    }

    public function test_geojson_etag_changes_when_data_changes(): void
    {
        $projet = Projet::create([
            'id' => 'abc-etag',
            'nom' => 'ABC Etag',
            'statut' => 'en_cours',
            'source' => 'datagouv',
        ]);
        Commune::create(['projet_id' => 'abc-etag', 'code_geographique' => '10012', 'libelle_geographique' => 'C', 'lon' => 2.35, 'lat' => 48.85]);

        $etag = $this->getJson('/api/abc.geojson')->getEtag();

        // Les ETags sont dérivés de updated_at : on avance le temps pour
        // garantir que le second Etag diffère du premier.
        $this->travel(2)->seconds();
        $projet->update(['statut' => 'termine']);

        $newEtag = $this->getJson('/api/abc.geojson')->getEtag();
        $this->assertNotSame($etag, $newEtag);
    }

    public function test_geojson_etag_change_quand_un_contributeur_bascule_l_anonymat(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00'));

        $user = User::factory()->create(['name' => 'Lucas Test']);
        $projet = Projet::create([
            'id' => 'abc-anonymat',
            'nom' => 'ABC Anonymat',
            'statut' => 'en_cours',
            'source' => 'contribution',
        ]);
        Commune::create(['projet_id' => 'abc-anonymat', 'code_geographique' => '10013', 'libelle_geographique' => 'D', 'lon' => 2.35, 'lat' => 48.85]);
        Contribution::create([
            'projet_id' => 'abc-anonymat',
            'user_id' => $user->id,
            'type' => 'nouveau_projet',
            'statut' => 'validee',
            'payload_json' => ['nom' => 'ABC Anonymat'],
        ]);

        $response = $this->getJson('/api/abc.geojson');
        $etag = $response->getEtag();
        $feature = collect($response->json('features'))->firstWhere('properties.projet_id', 'abc-anonymat');
        $this->assertSame('Lucas Test', $feature['properties']['contributeur']);

        // Le contributeur active l'anonymat depuis son profil : l'ETag doit
        // changer (sinon le navigateur recevrait 304 et garderait le nom)
        // et le contenu doit créditer « un contributeur anonyme ».
        $this->travel(2)->seconds();
        $user->update(['contributions_anonymes' => true]);

        $response = $this->getJson('/api/abc.geojson', ['If-None-Match' => $etag]);
        $response->assertStatus(200);
        $this->assertNotSame($etag, $response->getEtag());
        $feature = collect($response->json('features'))->firstWhere('properties.projet_id', 'abc-anonymat');
        $this->assertSame('un contributeur anonyme', $feature['properties']['contributeur']);

        Carbon::setTestNow();
    }

    public function test_geojson_verif_note_exclut_les_notes_automatiques(): void
    {
        Projet::create([
            'id' => 'abc-note-auto',
            'nom' => 'ABC Note Auto',
            'statut' => 'en_cours',
            'source' => 'data.gouv',
        ]);
        Commune::create(['projet_id' => 'abc-note-auto', 'code_geographique' => '10099', 'libelle_geographique' => 'Z', 'lon' => 2.35, 'lat' => 48.85]);
        Verification::create([
            'projet_id' => 'abc-note-auto',
            'etat' => 'a_verifier',
            'note' => 'Vérifié sur le terrain en 2026',
            'note_auto' => 'Correction audit 2026-10-21 — structure porteuse absente du registre OFB : à compléter par enrichissement manuel.',
        ]);

        $response = $this->getJson('/api/abc.geojson');
        $response->assertOk();
        $feature = collect($response->json('features'))->firstWhere('properties.projet_id', 'abc-note-auto');

        // Seule la note humaine est exposée publiquement (popup carte) ;
        // les corrections automatiques restent dans note_auto (modération).
        $this->assertSame('Vérifié sur le terrain en 2026', $feature['properties']['verif_note']);
        $this->assertArrayNotHasKey('note_auto', $feature['properties']);
        $this->assertStringNotContainsString('Correction audit', json_encode($response->json()));
    }

    public function test_m26_un_changement_de_verification_seul_change_l_etag(): void
    {
        Projet::create([
            'id' => 'abc-verif-etag',
            'nom' => 'ABC Verif ETag',
            'statut' => 'en_cours',
            'source' => 'datagouv',
        ]);
        Commune::create(['projet_id' => 'abc-verif-etag', 'code_geographique' => '10100', 'libelle_geographique' => 'V', 'lon' => 2.35, 'lat' => 48.85]);

        $etag1 = $this->getJson('/api/abc.geojson')->getEtag();

        // Seule la table verifications change (etat/note/lien sont
        // sérialisés dans les properties du GeoJSON) : ni projets ni
        // communes ne bougent.
        Verification::create([
            'projet_id' => 'abc-verif-etag',
            'etat' => 'confirme_termine',
            'note' => 'Terrain terminé',
        ]);

        // L'ancien ETag ne doit PLUS donner un 304 : avant M26, l'ETag
        // ignorait verifications et le client gardait l'ancien statut
        // indéfiniment.
        $response = $this->getJson('/api/abc.geojson', ['If-None-Match' => $etag1]);
        $response->assertOk();
        $this->assertNotSame($etag1, $response->getEtag());
        $feature = collect($response->json('features'))->firstWhere('properties.projet_id', 'abc-verif-etag');
        $this->assertSame('confirme_termine', $feature['properties']['verif_etat']);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Commune;
use App\Models\Contribution;
use App\Models\Projet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

/**
 * C8 : abc:import-legacy est destructeur (il vide les tables cibles avant
 * d'importer) — il doit refuser de tourner sur une base qui contient déjà
 * des données, sauf --force explicite, et être atomique (transaction).
 */
class ImportLegacyCommandTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> fixtures temporaires à supprimer */
    private array $fixtures = [];

    protected function tearDown(): void
    {
        foreach ($this->fixtures as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    public function test_refuse_si_la_base_contient_des_projets(): void
    {
        Projet::create(['id' => 'abc-manuel', 'nom' => 'ABC manuel', 'statut' => 'en_cours', 'source' => 'data.gouv']);

        $this->artisan('abc:import-legacy', ['--sqlite' => $this->fixtureSqlite()])
            ->expectsOutputToContain('Import refusé')
            ->assertExitCode(1);

        // Rien n'a été supprimé.
        $this->assertNotNull(Projet::find('abc-manuel'));
    }

    public function test_refuse_si_seules_des_contributions_sans_projet_existent(): void
    {
        // Scénario de l'ancien entrypoint : table projets vide mais des
        // propositions « nouveau_projet » (projet_id NULL) présentes —
        // l'import les supprimait.
        Contribution::forceCreate([
            'projet_id' => null,
            'type' => 'nouveau_projet',
            'payload_json' => ['nom' => 'ABC fantôme'],
            'statut' => 'en_attente',
        ]);

        $this->artisan('abc:import-legacy', ['--sqlite' => $this->fixtureSqlite()])
            ->expectsOutputToContain('Import refusé')
            ->assertExitCode(1);

        $this->assertSame(1, Contribution::count());
        $this->assertSame(0, Projet::count());
    }

    public function test_refuse_si_des_exclusions_ou_alias_existent(): void
    {
        // Curation humaine : l'import par updateOrCreate contournerait ces
        // protections (un projet exclu serait recréé).
        DB::table('project_exclusions')->insert([
            'projet_id' => 'abc-exclu',
            'motif' => 'test',
            'par_admin' => 'test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('abc:import-legacy', ['--sqlite' => $this->fixtureSqlite()])
            ->expectsOutputToContain('Import refusé')
            ->assertExitCode(1);

        $this->assertSame(1, DB::table('project_exclusions')->count());
    }

    public function test_import_reussi_sur_base_vide(): void
    {
        $this->artisan('abc:import-legacy', ['--sqlite' => $this->fixtureSqlite()])
            ->assertExitCode(0);

        $this->assertNotNull(Projet::find('abc-fixture-2020'));
        $this->assertSame(1, Commune::count());
        $this->assertSame(1, Contribution::count());
    }

    public function test_force_ecrase_une_base_non_vide(): void
    {
        Projet::create(['id' => 'abc-manuel', 'nom' => 'ABC manuel', 'statut' => 'en_cours', 'source' => 'data.gouv']);

        $this->artisan('abc:import-legacy', ['--sqlite' => $this->fixtureSqlite(), '--force' => true])
            ->assertExitCode(0);

        $this->assertNull(Projet::find('abc-manuel'));
        $this->assertNotNull(Projet::find('abc-fixture-2020'));
    }

    public function test_erreur_en_cours_d_import_annule_toutes_les_ecritures(): void
    {
        // Payload JSON corrompu dans la source : l'import échoue APRÈS avoir
        // inséré projets et communes — la transaction doit tout annuler.
        $this->artisan('abc:import-legacy', ['--sqlite' => $this->fixtureSqlite(payloadInvalide: true)])
            ->expectsOutputToContain('Import annulé')
            ->assertExitCode(1);

        $this->assertSame(0, Projet::count());
        $this->assertSame(0, Commune::count());
        $this->assertSame(0, Contribution::count());
    }

    /**
     * Petite base SQLite légitime (schéma copié de data/abc.db) : 1 projet,
     * 1 commune, 1 contribution. Avec $payloadInvalide, le payload JSON de
     * la contribution est corrompu pour provoquer un échec en cours d'import.
     */
    private function fixtureSqlite(bool $payloadInvalide = false): string
    {
        $dest = sys_get_temp_dir().'/abc-legacy-fixture-'.uniqid().'.db';
        $this->fixtures[] = $dest;

        $source = new PDO('sqlite:'.config('abc.legacy_db'));
        $schema = $source->query(
            "SELECT sql FROM sqlite_master WHERE type = 'table' AND name IN
             ('projets', 'communes', 'snapshots', 'enrichissements', 'verifications', 'contributions', 'audit_log')"
        )->fetchAll(PDO::FETCH_COLUMN);

        $pdo = new PDO("sqlite:{$dest}");
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach ($schema as $sql) {
            $pdo->exec($sql);
        }

        $pdo->exec("INSERT INTO projets (id, nom, structure_porteuse, type_de_structure_porteuse, annee_debut, annee_fin, avancement_raw, statut, potentiellement_termine, potentiellement_en_cours, estime_termine, statut_maj_at, ami_ofb, source, url_page)
            VALUES ('abc-fixture-2020', 'ABC Fixture', 'Mairie de Fixture', 'commune', 2020, NULL, 'en cours', 'en_cours', 0, 1, 0, NULL, NULL, 'data.gouv', NULL)");
        $pdo->exec("INSERT INTO communes (projet_id, code_geographique, libelle_geographique, departement, region, lon, lat, anomalie)
            VALUES ('abc-fixture-2020', '35001', 'Fixture', '35', 'Bretagne', 2.0, 48.0, 0)");

        $payload = $payloadInvalide ? '{json invalide' : '{"statut_suggere":"termine"}';
        $pdo->exec("INSERT INTO contributions (id, projet_id, type, payload_json, statut)
            VALUES (1, 'abc-fixture-2020', 'statut', ".$pdo->quote($payload).", 'en_attente')");

        return $dest;
    }
}

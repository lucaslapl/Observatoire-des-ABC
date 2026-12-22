<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * M33 : la migration d'auto-réparation des slugs doit tenir son contrat —
 * rétro-remplir les slugs nuls ET vides, dédupliquer les doublons, et
 * recréer l'index unique s'il manque (avant : seul le cas « colonne
 * absente » posait l'index, et le backfill ignorait les chaînes vides).
 */
class MigrationSlugRepairTest extends TestCase
{
    use RefreshDatabase;

    public function test_m33_repare_slugs_vides_nuls_doublons_et_index(): void
    {
        // État dégradé simulé : index unique retiré, slugs vides, nuls et
        // dupliqués (inserts en query builder : le hook saving du modèle
        // remplirait les slugs vides à la création).
        Schema::table('projets', fn ($table) => $table->dropUnique(['slug']));

        $now = now();
        DB::table('projets')->insert([
            ['id' => 'abc-m33-a', 'nom' => 'ABC Alpha', 'slug' => '', 'statut' => 'en_cours', 'source' => 'datagouv', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 'abc-m33-b', 'nom' => 'ABC Beta', 'slug' => null, 'statut' => 'en_cours', 'source' => 'datagouv', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 'abc-m33-c', 'nom' => 'ABC Alpha', 'slug' => 'abc-alpha', 'statut' => 'en_cours', 'source' => 'datagouv', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 'abc-m33-d', 'nom' => 'ABC Alpha bis', 'slug' => 'abc-alpha', 'statut' => 'en_cours', 'source' => 'datagouv', 'created_at' => $now, 'updated_at' => $now],
        ]);

        $migration = include database_path('migrations/2026_08_18_000001_ensure_projets_slug.php');
        $migration->up();

        // 1. Index unique recréé.
        $indexUnique = collect(Schema::getIndexes('projets'))->contains(
            fn (array $i) => ($i['unique'] ?? false) && array_values($i['columns'] ?? []) === ['slug']
        );
        $this->assertTrue($indexUnique, 'l’index unique sur slug doit être recréé');

        // 2. Plus aucun slug nul ou vide.
        $this->assertSame(0, DB::table('projets')->whereNull('slug')->orWhere('slug', '')->count());

        // 3. Plus aucun doublon : 4 projets, 4 slugs distincts.
        $this->assertSame(4, DB::table('projets')->distinct()->count('slug'));

        // 4. Le premier projet garde son slug, le second est re-slugifié
        // depuis SON nom (« ABC Alpha bis » → abc-alpha-bis, libre).
        $this->assertSame('abc-alpha', DB::table('projets')->where('id', 'abc-m33-c')->value('slug'));
        $this->assertSame('abc-alpha-bis', DB::table('projets')->where('id', 'abc-m33-d')->value('slug'));

        // 5. Idempotence : rejouer la migration ne change rien.
        $migration->up();
        $this->assertSame(4, DB::table('projets')->distinct()->count('slug'));
        $this->assertSame('abc-alpha-bis', DB::table('projets')->where('id', 'abc-m33-d')->value('slug'));
    }

    public function test_m33_colonne_absente_creee_avec_index(): void
    {
        // Cas « colonne jamais ajoutée » (hébergement provisionné à la main).
        Schema::table('projets', fn ($table) => $table->dropUnique(['slug']));
        Schema::table('projets', fn ($table) => $table->dropColumn('slug'));

        DB::table('projets')->insert([
            'id' => 'abc-m33-e', 'nom' => 'ABC Sans Colonne', 'statut' => 'en_cours',
            'source' => 'datagouv', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $migration = include database_path('migrations/2026_08_18_000001_ensure_projets_slug.php');
        $migration->up();

        $this->assertTrue(Schema::hasColumn('projets', 'slug'));
        $this->assertSame('abc-sans-colonne', DB::table('projets')->where('id', 'abc-m33-e')->value('slug'));
        $indexUnique = collect(Schema::getIndexes('projets'))->contains(
            fn (array $i) => ($i['unique'] ?? false) && array_values($i['columns'] ?? []) === ['slug']
        );
        $this->assertTrue($indexUnique);
    }
}

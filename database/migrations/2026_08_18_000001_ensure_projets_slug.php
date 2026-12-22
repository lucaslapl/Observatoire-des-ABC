<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Auto-réparation de `projets.slug`.
 *
 * Sur certains hébergements (Plesk provisionné via abc:export-deploy) la
 * colonne `slug` n'a jamais été ajoutée, ou est restée vide : les routes
 * /abc/{slug} et le sitemap renvoient alors une erreur 500 et les pages
 * de landing génèrent des liens /abc/null.
 *
 * Cette migration est idempotente : elle ajoute la colonne si elle manque,
 * rétro-remplit les slugs nuls OU VIDES, déduplique les slugs en double,
 * puis recrée l'index unique s'il manque (M33 : avant, seule la création de
 * la colonne posait l'index, et le backfill ignorait les chaînes vides —
 * le commentaire promettait « nuls/vides » sans le faire).
 *
 * Ordre impératif : backfill + dédup AVANT la pose de la contrainte unique,
 * sinon sa création échoue sur les doublons existants.
 *
 * Le calcul de slug est LOCAL à cette migration (projets uniquement) :
 * elle s'exécute avant la création de project_aliases sur une base legacy,
 * et Projet::makeUniqueSlug (conscient des alias depuis M29) interrogerait
 * une table absente.
 */
return new class extends Migration
{
    /** Vrai si cette migration a elle-même créé la colonne (à nettoyer en down()). */
    private bool $addedColumn = false;

    /** Vrai si cette migration a elle-même posé l'index unique. */
    private bool $addedIndex = false;

    public function up(): void
    {
        if (! Schema::hasTable('projets')) {
            return;
        }

        if (! Schema::hasColumn('projets', 'slug')) {
            Schema::table('projets', function (Blueprint $table) {
                $table->string('slug', 255)->nullable()->after('id');
            });
            $this->addedColumn = true;
        }

        $this->backfill();
        $this->dedupliquer();

        if (! $this->indexUniqueSlugExiste()) {
            Schema::table('projets', function (Blueprint $table) {
                $table->unique('slug');
            });
            $this->addedIndex = true;
        }
    }

    public function down(): void
    {
        // Ne retire la colonne que si cette migration l'a créée. Sinon elle
        // provient de la migration 2026_08_17_100003, dont le down() s'en
        // charge — évite le double drop de l'index en rollback (RefreshDatabase).
        if ($this->addedIndex) {
            Schema::table('projets', function (Blueprint $table) {
                $table->dropUnique(['slug']);
            });
        }

        if (! $this->addedColumn) {
            return;
        }

        Schema::table('projets', function (Blueprint $table) {
            $table->dropColumn('slug');
        });
    }

    /**
     * Rétro-remplit les slugs NULS **et VIDES** (M33) via le query builder
     * (aucun événement de modèle, pas de récursion sur le hook saving).
     */
    private function backfill(): void
    {
        $vides = DB::table('projets')->whereNull('slug')->orWhere('slug', '')->get(['id', 'nom']);

        foreach ($vides as $projet) {
            $slug = $this->slugUniqueLocal((string) $projet->nom, (string) $projet->id);
            DB::table('projets')->where('id', $projet->id)->update(['slug' => $slug]);
        }
    }

    /**
     * M33 : déduplique les slugs partagés par plusieurs projets (index unique
     * absent). Le premier (id le plus petit, ordre déterministe) garde son
     * slug ; les autres sont re-slugifiés avec suffixe.
     */
    private function dedupliquer(): void
    {
        $doublons = DB::table('projets')
            ->select('slug')
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->groupBy('slug')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('slug');

        foreach ($doublons as $slug) {
            $projets = DB::table('projets')->where('slug', $slug)->orderBy('id')->get(['id', 'nom']);

            foreach ($projets->slice(1) as $projet) {
                $nouveau = $this->slugUniqueLocal((string) $projet->nom, (string) $projet->id);
                DB::table('projets')->where('id', $projet->id)->update(['slug' => $nouveau]);
            }
        }
    }

    private function indexUniqueSlugExiste(): bool
    {
        foreach (Schema::getIndexes('projets') as $index) {
            if (($index['unique'] ?? false) && array_values($index['columns'] ?? []) === ['slug']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Slug unique local (projets uniquement, sans project_aliases — voir la
     * doc de classe) : même algorithme que Projet::makeUniqueSlug.
     */
    private function slugUniqueLocal(string $nom, string $ignoreId): string
    {
        $base = Str::slug($nom);
        if ($base === '' || $base === '/') {
            $base = 'abc';
        }

        $slug = $base;
        $n = 2;
        while (DB::table('projets')->where('slug', $slug)->where('id', '!=', $ignoreId)->exists()) {
            $slug = $base.'-'.$n++;
        }

        return $slug;
    }
};

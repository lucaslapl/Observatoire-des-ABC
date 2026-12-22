<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * M23 : les validations applicatives autorisent des contenus plus longs
     * que les colonnes PostgreSQL (varchar(255)) — un commentaire de 300
     * caractères passait la validation puis échouait à l'INSERT (500).
     *
     * Alignement colonne / validation :
     * - projets.structure_porteuse : varchar(255) → varchar(300) (max:300) ;
     * - projets.url_page           : varchar(255) → varchar(500) (lien max:500) ;
     * - verifications.lien         : varchar(255) → varchar(500) (max:500) ;
     * - contributions.commentaire  : varchar(255) → text (max:500 à 2000
     *   selon les canaux).
     *
     * SQLite (tests) n'applique pas la longueur des varchar : no-op.
     * SQL brut par pilote : ->change() n'est pas portable partout.
     */
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE projets ALTER COLUMN structure_porteuse TYPE varchar(300)');
            DB::statement('ALTER TABLE projets ALTER COLUMN url_page TYPE varchar(500)');
            DB::statement('ALTER TABLE verifications ALTER COLUMN lien TYPE varchar(500)');
            DB::statement('ALTER TABLE contributions ALTER COLUMN commentaire TYPE text');
        } elseif ($driver === 'mysql') {
            DB::statement('ALTER TABLE projets MODIFY structure_porteuse VARCHAR(300) NULL');
            DB::statement('ALTER TABLE projets MODIFY url_page VARCHAR(500) NULL');
            DB::statement('ALTER TABLE verifications MODIFY lien VARCHAR(500) NULL');
            DB::statement('ALTER TABLE contributions MODIFY commentaire TEXT NULL');
        }
        // sqlite : les longueurs varchar ne sont pas contraintes, rien à faire.
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE contributions ALTER COLUMN commentaire TYPE varchar(255)');
            DB::statement('ALTER TABLE verifications ALTER COLUMN lien TYPE varchar(255)');
            DB::statement('ALTER TABLE projets ALTER COLUMN url_page TYPE varchar(255)');
            DB::statement('ALTER TABLE projets ALTER COLUMN structure_porteuse TYPE varchar(255)');
        } elseif ($driver === 'mysql') {
            DB::statement('ALTER TABLE contributions MODIFY commentaire VARCHAR(255) NULL');
            DB::statement('ALTER TABLE verifications MODIFY lien VARCHAR(255) NULL');
            DB::statement('ALTER TABLE projets MODIFY url_page VARCHAR(255) NULL');
            DB::statement('ALTER TABLE projets MODIFY structure_porteuse VARCHAR(255) NULL');
        }
    }
};

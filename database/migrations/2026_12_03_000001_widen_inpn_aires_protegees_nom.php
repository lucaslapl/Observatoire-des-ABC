<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Référentiel ENP-PatriNat (octobre 2026) : certains noms d'aires dépassent
 * 255 caractères (max constaté : 701). Élargissement à 1000. SQLite ne
 * vérifiant pas la longueur des varchar, l'opération ne concerne que
 * PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE inpn_aires_protegees ALTER COLUMN nom TYPE varchar(1000)');
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE inpn_aires_protegees ALTER COLUMN nom TYPE varchar(255)');
        }
    }
};

<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dump SQL data-only en pur PHP (sans pg_dump, donc sans proc_open) :
 * utilisé par abc:export-deploy (import Plesk sans PostGIS) et comme
 * fallback de la sauvegarde quand l'hébergeur désactive proc_open.
 * Colonne `geom` exclue. Les séquences PostgreSQL sont réinitialisées
 * (setval) après les INSERT d'IDs explicites, sinon la prochaine insertion
 * après restauration entre en collision avec les IDs importés.
 */
class SqlDumpService
{
    /** Ordre d'insertion respecté (clés étrangères) + tables runtime exclues. */
    private array $tables = [
        'users',
        'roles',
        'permissions',
        'model_has_permissions',
        'role_has_permissions',
        'model_has_roles',
        'projets',
        'project_aliases',
        'financements',
        'communes',
        'snapshots',
        'enrichissements',
        'verifications',
        'contributions',
        'audit_log',
        'actualites',
        'project_exclusions',
        'doublon_decisions',
        'geo_cache',
    ];

    /**
     * Tables INPN (abc:export-inpn) : parents avant enfants pour les
     * INSERT, enfants avant parents pour les DELETE.
     */
    private array $inpnTables = [
        'inpn_imports',
        'inpn_znieff',
        'inpn_znieff_communes',
        'inpn_znieff_especes',
        'inpn_natura_sites',
        'inpn_natura_communes',
        'inpn_natura_habitats',
        'inpn_natura_especes',
        'inpn_natura_docob',
        'inpn_aires_protegees',
        'inpn_aires_protegees_communes',
    ];

    /**
     * Dump portable des tables INPN : contrairement à dump(), le fichier
     * DESTINE À REMPLACER les données existantes en production — chaque
     * table est vidée (ordre inverse des FK) avant les INSERT.
     *
     * @return array<string, int> lignes écrites par table
     */
    public function dumpInpn(string $out): array
    {
        if (! is_dir(dirname($out))) {
            mkdir(dirname($out), 0777, true);
        }

        $handle = fopen($out, 'w');
        fwrite($handle, '-- Export portable INPN (sans PostGIS) — '.now()->toDateTimeString()."\n");
        fwrite($handle, "SET client_encoding = 'UTF8';\nSET statement_timeout = 0;\nBEGIN;\n\n");

        foreach (array_reverse($this->inpnTables) as $table) {
            fwrite($handle, "DELETE FROM \"{$table}\";\n");
        }
        fwrite($handle, "\n");

        $counts = [];
        foreach ($this->inpnTables as $table) {
            $counts[$table] = $this->dumpTable($handle, $table);
            fwrite($handle, "\n");
        }

        $this->writeSequenceResets($handle, $this->inpnTables);

        fwrite($handle, "COMMIT;\n");
        fclose($handle);

        return $counts;
    }

    /**
     * @param  array<string>|null  $tables  tables à dumper (défaut : toutes)
     * @return array<string, int> lignes écrites par table
     */
    public function dump(string $out, ?array $tables = null): array
    {
        if (! is_dir(dirname($out))) {
            mkdir(dirname($out), 0777, true);
        }

        $handle = fopen($out, 'w');
        fwrite($handle, '-- Export portable (sans PostGIS) — '.now()->toDateTimeString()."\n");
        fwrite($handle, "SET client_encoding = 'UTF8';\nSET statement_timeout = 0;\nBEGIN;\n\n");

        $tables = $tables ?? $this->tables;

        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = $this->dumpTable($handle, $table);
            fwrite($handle, "\n");
        }

        $this->writeSequenceResets($handle, $tables);

        fwrite($handle, "COMMIT;\n");
        fclose($handle);

        return $counts;
    }

    /**
     * Réinitialise les séquences PostgreSQL après la réinsertion d'IDs
     * explicites : sans setval, la séquence reste à sa valeur d'origine et la
     * prochaine insertion (inscription, contribution…) viole la contrainte
     * d'unicité. Uniquement sous PostgreSQL — SQLite n'a pas de séquences et
     * le fichier est de toute façon destiné à un import PostgreSQL.
     */
    private function writeSequenceResets($handle, array $tables): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $serials = $this->serialColumns($tables);
        if ($serials === []) {
            return;
        }

        fwrite($handle, "-- Réinitialisation des séquences (IDs explicites réinsérés)\n");
        foreach ($serials as $table => $column) {
            fwrite($handle, $this->sequenceResetSql($table, $column).";\n");
        }
        fwrite($handle, "\n");
    }

    /**
     * Colonnes auto-incrémentées (défaut nextval) des tables données.
     *
     * @param  array<int, string>  $tables
     * @return array<string, string> table => colonne
     */
    private function serialColumns(array $tables): array
    {
        if ($tables === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($tables), '?'));
        $rows = DB::select(
            "SELECT table_name, column_name FROM information_schema.columns
             WHERE table_schema = current_schema()
               AND column_default LIKE 'nextval%'
               AND table_name IN ({$placeholders})",
            array_values($tables),
        );

        $map = [];
        foreach ($rows as $r) {
            $map[$r->table_name] = $r->column_name;
        }

        return $map;
    }

    /**
     * Relevé setval : table vide → prochain ID = 1 (is_called = false) ;
     * table remplie → prochain ID = max+1.
     */
    public function sequenceResetSql(string $table, string $column): string
    {
        return sprintf(
            'SELECT setval(pg_get_serial_sequence(\'%s\', \'%s\'), COALESCE(MAX("%s"), 1), MAX("%s") IS NOT NULL) FROM "%s"',
            $table,
            $column,
            $column,
            $column,
            $table,
        );
    }

    private function dumpTable($handle, string $table): int
    {
        $columns = Schema::getColumnListing($table);
        if ($table === 'communes') {
            $columns = array_values(array_diff($columns, ['geom']));
        }

        $cols = implode(', ', array_map(fn ($c) => "\"{$c}\"", $columns));
        $batch = [];
        $count = 0;

        // Curseur (pas de ->get()) : les tables INPN atteignent plusieurs
        // millions de lignes, qui ne tiennent pas en mémoire hydratée.
        foreach (DB::table($table)->select($columns)->cursor() as $row) {
            $values = [];
            foreach ($columns as $c) {
                $values[] = $this->sqlValue($row->{$c});
            }
            $batch[] = '('.implode(', ', $values).')';
            $count++;

            if (count($batch) >= 500) {
                $this->writeBatch($handle, $table, $cols, $batch);
                $batch = [];
            }
        }
        if ($batch) {
            $this->writeBatch($handle, $table, $cols, $batch);
        }

        return $count;
    }

    private function writeBatch($handle, string $table, string $cols, array $batch): void
    {
        fwrite($handle, "INSERT INTO \"{$table}\" ({$cols}) VALUES\n".implode(",\n", $batch).";\n");
    }

    private function sqlValue(mixed $v): string
    {
        if ($v === null) {
            return 'NULL';
        }
        // booléens PostgreSQL (PDO renvoie 't'/'f')
        if ($v === true || $v === 't') {
            return 'true';
        }
        if ($v === false || $v === 'f') {
            return 'false';
        }

        return "'".str_replace("'", "''", (string) $v)."'";
    }
}

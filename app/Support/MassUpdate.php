<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * UPDATE en masse (M42) : des dizaines de milliers de lignes mises à jour
 * en quelques requêtes au lieu d'une par ligne (dénormalisation du
 * géocodage sur `communes`, recalcul des anomalies).
 *
 * Deux implémentations selon le driver, car PDO_pgsql envoie TOUS les
 * paramètres en texte : un CASE ne peut alors pas inférer le type des
 * colonnes cibles (« column is of type boolean but expression is of type
 * text ») — piège invisible sous SQLite, qui est dynamiquement typé.
 *
 * - PostgreSQL : UPDATE ... FROM jsonb_to_recordset, les types étant
 *   déclarés dans la définition du record (fournis par l'appelant via
 *   $types) ;
 * - SQLite (tests) : CASE par colonne + IN multi-colonnes, découpé en
 *   paquets bornés par la limite de variables liées (999).
 *
 * Les noms de table/colonnes/types sont fournis par le code appelant
 * (jamais par une entrée utilisateur) et ne sont donc pas échappés.
 */
class MassUpdate
{
    /**
     * @param  array<int, string>  $cles  colonnes formant la clé (WHERE)
     * @param  array<int, string>  $colonnes  colonnes mises à jour (SET)
     * @param  array<int, array<string, mixed>>  $lignes  une ligne = valeurs
     *                                                    indexées par nom de colonne (clés + colonnes)
     * @param  array<string, string>  $types  colonne => type SQL, utilisé
     *                                        par la branche PostgreSQL (ex. 'anomalie' => 'boolean')
     * @return int nombre de lignes affectées (somme des paquets)
     */
    public static function executer(string $table, array $cles, array $colonnes, array $lignes, array $types = []): int
    {
        if ($lignes === [] || $colonnes === [] || $cles === []) {
            return 0;
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            return self::executerPgsql($table, $cles, $colonnes, $lignes, $types);
        }

        return self::executerCase($table, $cles, $colonnes, $lignes);
    }

    /**
     * Branche PostgreSQL : une écriture par paquet via jsonb_to_recordset.
     * Les booléens partent en JSON true/false (pas en 0/1, que le recordset
     * ne convertirait pas en boolean).
     *
     * @param  array<int, string>  $cles
     * @param  array<int, string>  $colonnes
     * @param  array<int, array<string, mixed>>  $lignes
     * @param  array<string, string>  $types
     */
    private static function executerPgsql(string $table, array $cles, array $colonnes, array $lignes, array $types): int
    {
        $champs = array_merge($cles, $colonnes);
        $definition = implode(', ', array_map(
            fn (string $c) => $c.' '.($types[$c] ?? 'text'),
            $champs,
        ));
        $set = implode(', ', array_map(fn (string $c) => $c.' = x.'.$c, $colonnes));
        $join = implode(' AND ', array_map(fn (string $c) => $table.'.'.$c.' = x.'.$c, $cles));

        $affectees = 0;
        foreach (array_chunk($lignes, 500) as $paquet) {
            $json = json_encode(array_map(
                fn (array $ligne) => array_intersect_key($ligne, array_flip($champs)),
                $paquet,
            ), JSON_THROW_ON_ERROR);

            $affectees += DB::update(
                "UPDATE {$table} SET {$set}"
                ." FROM jsonb_to_recordset(?::jsonb) AS x({$definition})"
                ." WHERE {$join}",
                [$json],
            );
        }

        return $affectees;
    }

    /**
     * Branche SQLite (tests) : CASE par colonne, clés dans un IN
     * multi-colonnes, paquets bornés sous la limite de 999 variables.
     *
     * @param  array<int, string>  $cles
     * @param  array<int, string>  $colonnes
     * @param  array<int, array<string, mixed>>  $lignes
     */
    private static function executerCase(string $table, array $cles, array $colonnes, array $lignes): int
    {
        // Variables liées par ligne : colonnes × (clés + 1 valeur) + clés du
        // WHERE. Paquet borné sous la limite SQLite de 999, avec marge.
        $parLigne = count($colonnes) * (count($cles) + 1) + count($cles);
        $taille = max(1, min(100, intdiv(900, $parLigne)));

        $affectees = 0;
        foreach (array_chunk($lignes, $taille) as $paquet) {
            $affectees += self::paquetCase($table, $cles, $colonnes, $paquet);
        }

        return $affectees;
    }

    /**
     * @param  array<int, string>  $cles
     * @param  array<int, string>  $colonnes
     * @param  array<int, array<string, mixed>>  $lignes
     */
    private static function paquetCase(string $table, array $cles, array $colonnes, array $lignes): int
    {
        $set = [];
        $bindings = [];

        foreach ($colonnes as $col) {
            $whens = [];
            foreach ($lignes as $ligne) {
                $cond = [];
                foreach ($cles as $cle) {
                    $cond[] = $cle.' = ?';
                    $bindings[] = self::normaliser($ligne[$cle] ?? null);
                }
                $whens[] = 'WHEN '.implode(' AND ', $cond).' THEN ?';
                $bindings[] = self::normaliser($ligne[$col] ?? null);
            }
            // Sans ELSE : NULL pour toute ligne non listée — le WHERE ci-dessous
            // restreint l'UPDATE aux seules clés listées.
            $set[] = $col.' = CASE '.implode(' ', $whens).' END';
        }

        $inKeys = [];
        foreach ($lignes as $ligne) {
            $inKeys[] = '('.implode(', ', array_fill(0, count($cles), '?')).')';
            foreach ($cles as $cle) {
                $bindings[] = self::normaliser($ligne[$cle] ?? null);
            }
        }

        $sql = 'UPDATE '.$table.' SET '.implode(', ', $set)
            .' WHERE ('.implode(', ', $cles).') IN ('.implode(', ', $inKeys).')';

        return DB::update($sql, $bindings);
    }

    /**
     * SQLite stocke les booléens en 0/1 : normalisation explicite pour la
     * branche CASE (Laravel fait de même dans Connection::prepareBindings).
     */
    private static function normaliser(mixed $valeur): mixed
    {
        return is_bool($valeur) ? (int) $valeur : $valeur;
    }
}

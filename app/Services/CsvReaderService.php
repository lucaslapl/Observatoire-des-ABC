<?php

namespace App\Services;

use League\Csv\Reader;
use RuntimeException;

/**
 * Lecture CSV tolérante.
 *
 * `league/csv` est strict : il rejette les fichiers mal quotés
 * (ex. `"PETR '"Pays de la Jeune Loire'"'`). On tente d'abord league/csv,
 * puis on retombe sur un parseur de repli qui reproduit le comportement
 * `csv-parse` (relax_quotes, relax_column_count, skip_records_with_error).
 */
class CsvReaderService
{
    /**
     * @return array<int, array<string, string>> lignes sous forme de tableaux associatifs
     */
    public function read(string $file, string $delimiter = ';', bool $forceTolerant = false): array
    {
        $text = file_get_contents($file);
        if ($text === false) {
            throw new RuntimeException("Impossible de lire le fichier CSV : {$file}");
        }

        // BOM UTF-8
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }

        if (! $forceTolerant) {
            $rows = $this->tryLeagueCsv($text, $delimiter);
            if ($rows !== null) {
                return $rows;
            }
        }

        return $this->parseTolerant($text, $delimiter);
    }

    /**
     * Lecture CSV en flux (générateur) : pour les fichiers de plusieurs
     * millions de lignes (référentiels INPN) que `read()` ne peut pas
     * charger en mémoire. Gère le BOM UTF-8 et les champs multi-lignes
     * quotés ; les lignes au nombre de colonnes différent sont ignorées,
     * comme dans `read()`.
     *
     * @return \Generator<int, array<string, string>>
     */
    public function iterate(string $file, string $delimiter = ';'): \Generator
    {
        $handle = fopen($file, 'r');
        if ($handle === false) {
            throw new RuntimeException("Impossible de lire le fichier CSV : {$file}");
        }

        $header = fgetcsv($handle, 0, $delimiter);
        if ($header === false) {
            fclose($handle);

            return; // fichier vide — yield aucune ligne
        }

        $header[0] = (string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
        $header = array_map(fn ($h) => trim((string) $h), $header);

        try {
            while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
                if ($row === [null]) { // ligne vide
                    continue;
                }
                if (count($row) !== count($header)) {
                    continue; // skip_records_with_error
                }
                yield array_combine($header, $row);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Tente league/csv ; retourne null si le fichier n'est pas strictement valide.
     */
    private function tryLeagueCsv(string $text, string $delimiter): ?array
    {
        try {
            $reader = Reader::createFromString($text);
            $reader->setDelimiter($delimiter);
            $reader->setHeaderOffset(0);
            $records = [];
            foreach ($reader->getRecords() as $record) {
                $records[] = $record;
            }

            return $records;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Seuil au-delà duquel le parseur de repli REFUSE le fichier (C16) :
     * plus de la moitié des lignes de données ignorées (colonnes
     * incohérentes), c'est un problème structurel (mauvais délimiteur,
     * encodage, fichier tronqué…). Mieux vaut bloquer le collect que
     * d'ingérer silencieusement un fichier à moitié vide — des projets
     * absents des sources provoqueraient des suppressions « stale » en
     * cascade.
     */
    public const TAUX_IGNORE_MAX = 0.5;

    /**
     * Parseur de repli inspiré de csv-parse (relax_quotes / relax_column_count /
     * skip_records_with_error), réécrit en une passe sur le texte complet
     * (C16) :
     * - un guillemet n'ouvre un champ quoté qu'EN DÉBUT DE CHAMP : une
     *   apostrophe dans « L'Arbre » reste un caractère littéral (l'ancien
     *   parseur ouvrait un guillemet n'importe où et cassait la ligne) ;
     * - les champs quotés multi-lignes sont assemblés (l'ancien parseur
     *   découpait les lignes PHYSIQUES avant de gérer les guillemets) ;
     * - les lignes au nombre de colonnes différent sont ignorées, et au-delà
     *   de TAUX_IGNORE_MAX le fichier est refusé (RuntimeException).
     *
     * @return array<int, array<string, string>>
     */
    private function parseTolerant(string $text, string $delimiter): array
    {
        $header = null;
        $out = [];
        $fields = [];
        $field = '';
        $inQuotes = false;
        $quoteChar = '';
        $total = 0;
        $ignores = 0;
        $len = strlen($text);

        for ($i = 0; $i < $len; $i++) {
            $ch = $text[$i];

            if ($inQuotes) {
                if ($ch === $quoteChar) {
                    if ($i + 1 < $len && $text[$i + 1] === $quoteChar) {
                        $field .= $quoteChar; // guillemet doublé = échappé
                        $i++;
                    } else {
                        $inQuotes = false;
                    }
                } else {
                    // Y compris les sauts de ligne : champ multi-lignes quoté.
                    $field .= $ch;
                }

                continue;
            }

            // Guillemet ouvrant UNIQUEMENT en début de champ (C16).
            if (($ch === '"' || $ch === "'") && $field === '') {
                $inQuotes = true;
                $quoteChar = $ch;

                continue;
            }

            if ($ch === $delimiter) {
                $fields[] = $field;
                $field = '';

                continue;
            }

            if ($ch === "\n" || $ch === "\r") {
                if ($ch === "\r" && $i + 1 < $len && $text[$i + 1] === "\n") {
                    $i++; // \r\n
                }
                $r = $this->terminerRecordTolerant($fields, $field, $header, $out, $total, $ignores);
                [$header, $out, $total, $ignores] = [$r['header'], $r['out'], $r['total'], $r['ignores']];
                $fields = [];
                $field = '';

                continue;
            }

            $field .= $ch;
        }

        // Dernier record sans saut de ligne final.
        if ($field !== '' || $fields !== []) {
            $r = $this->terminerRecordTolerant($fields, $field, $header, $out, $total, $ignores);
            [$header, $out, $total, $ignores] = [$r['header'], $r['out'], $r['total'], $r['ignores']];
        }

        if ($header === null) {
            return [];
        }

        if ($total > 0 && $ignores / $total > self::TAUX_IGNORE_MAX) {
            throw new RuntimeException(
                "CSV refusé : {$ignores}/{$total} lignes ignorées (nombre de colonnes incohérent) "
                .'dans le parseur de repli — fichier structurellement invalide, import bloqué '
                .'(C16 : éviter les suppressions « stale » en cascade sur un fichier à moitié lu).'
            );
        }

        return $out;
    }

    /**
     * Finalise un record du parseur de repli : ligne vide ignorée sans
     * compter, première ligne = en-tête, nombre de colonnes incohérent =
     * ignoré (compté), sinon ligne associative ajoutée à la sortie.
     *
     * @param  array<int, string>  $fields
     * @param  array<int, string>|null  $header
     * @param  array<int, array<string, string>>  $out
     * @return array{header: array<int, string>|null, out: array<int, array<string, string>>, total: int, ignores: int}
     */
    private function terminerRecordTolerant(array $fields, string $field, ?array $header, array $out, int $total, int $ignores): array
    {
        $fields[] = $field;

        $nonVide = false;
        foreach ($fields as $f) {
            if (trim($f) !== '') {
                $nonVide = true;
                break;
            }
        }

        if (! $nonVide) {
            return ['header' => $header, 'out' => $out, 'total' => $total, 'ignores' => $ignores];
        }

        if ($header === null) {
            return ['header' => array_map(fn ($h) => trim($h), $fields), 'out' => $out, 'total' => $total, 'ignores' => $ignores];
        }

        $total++;
        if (count($fields) !== count($header)) {
            return ['header' => $header, 'out' => $out, 'total' => $total, 'ignores' => $ignores + 1];
        }

        $out[] = array_combine($header, $fields);

        return ['header' => $header, 'out' => $out, 'total' => $total, 'ignores' => $ignores];
    }
}

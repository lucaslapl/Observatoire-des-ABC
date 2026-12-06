<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Sérialisation des horodatages destinés à l'affichage (props Inertia).
 *
 * L'application tourne en UTC (config app.timezone) mais le front interprète
 * une chaîne sans fuseau comme l'heure locale du navigateur, et le rendu SSR
 * (Node) tourne en UTC : on émet donc les heures en fuseau de Paris, sous
 * forme naive « Y-m-d H:i:s », pour un affichage identique en SSR et côté
 * client, et correct pour le public du site (l'Hexagone et les
 * départements d'outre-mer). Les dates « jour » seules restent en toDateString().
 */
class LocalTime
{
    public const TZ = 'Europe/Paris';

    /**
     * Formate un horodatage (Carbon ou chaîne DB UTC) en heure de Paris,
     * p. ex. « 2026-01-15 14:30:00 ».
     */
    public static function heure(Carbon|string|null $date): ?string
    {
        if ($date === null || $date === '') {
            return null;
        }

        $dt = $date instanceof Carbon ? $date->copy() : Carbon::parse($date);

        return $dt->setTimezone(self::TZ)->toDateTimeString();
    }
}

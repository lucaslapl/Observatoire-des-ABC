<?php

namespace App\Console\Commands;

use App\Mail\PropositionsAnonymesEnRetard;
use App\Services\ContributionAnonymeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * Rappel automatique aux admins et modérateurs : propositions anonymes
 * en attente depuis plus de 7 jours. Le contributeur n'a aucun moyen
 * d'être relancé (aucune donnée de contact collectée) : la file ne doit
 * pas dormir.
 */
class RappelContributionsAttenteCommand extends Command
{
    protected $signature = 'abc:rappel-contributions-attente';

    protected $description = 'Rappelle aux admins les propositions anonymes en attente depuis plus de 7 jours';

    public function handle(ContributionAnonymeService $service): int
    {
        $enRetard = $service->enAttenteDepuis(7);
        if ($enRetard === []) {
            $this->line('Aucune proposition anonyme en attente depuis plus de 7 jours.');

            return self::SUCCESS;
        }

        $moderateurs = $service->moderateursActifs();
        foreach ($moderateurs as $user) {
            Mail::to($user->email)->send(new PropositionsAnonymesEnRetard($enRetard));
        }

        $this->line(count($enRetard).' proposition(s) en retard, '
            .count($moderateurs).' admin/modérateur(s) notifié(s).');

        return self::SUCCESS;
    }
}

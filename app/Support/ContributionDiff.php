<?php

namespace App\Support;

use App\Models\Commune;
use App\Models\Contribution;
use App\Models\Projet;
use App\Models\Verification;
use App\Services\ContributionService;

/**
 * Diff « valeur actuelle → valeur proposée » d'une contribution en
 * attente : partagé par la file de modération (panneau admin) et le
 * mail de notification. La valeur actuelle est lue sur la fiche au
 * moment du rendu (elle a pu changer depuis la proposition).
 */
class ContributionDiff
{
    /**
     * @return array<int, array{champ: string, actuel: ?string, propose: string}>
     */
    public static function lignes(Contribution $c): array
    {
        $payload = ContributionService::payloadArray($c);
        $verification = Verification::query()->where('projet_id', $c->projet_id)->first();
        $projet = Projet::query()->find($c->projet_id);

        $lignes = match ($c->type) {
            'statut' => [[
                'champ' => 'Statut',
                'actuel' => self::statutActuel($verification, $projet),
                'propose' => self::statutSuggere((string) ($payload['statut_suggere'] ?? '')),
            ]],
            'date_debut' => [[
                'champ' => 'Années de début / fin',
                'actuel' => self::periode($projet?->annee_debut, $projet?->annee_fin),
                'propose' => self::periode(
                    isset($payload['annee_debut_suggeree']) ? (int) $payload['annee_debut_suggeree'] : null,
                    isset($payload['annee_fin_suggeree']) ? (int) $payload['annee_fin_suggeree'] : null,
                ) ?? '—',
            ]],
            'structure_porteuse' => [[
                'champ' => 'Structure porteuse',
                'actuel' => $projet?->structure_porteuse ?: '—',
                'propose' => (string) ($payload['structure_porteuse'] ?? '—'),
            ]],
            'lien' => [[
                'champ' => 'Lien officiel',
                'actuel' => $verification?->lien ?: '—',
                'propose' => (string) ($payload['lien'] ?? '—'),
            ]],
            'commune_ajout' => [[
                'champ' => 'Communes à ajouter',
                'actuel' => self::nbCommunes($c),
                'propose' => self::nomsCommunes(array_column($payload['communes'] ?? [], 'nom', 'code')),
            ]],
            'commune_retrait' => [[
                'champ' => 'Communes à retirer',
                'actuel' => self::nbCommunes($c),
                'propose' => self::nomsCommunes(array_fill_keys(array_map('strval', $payload['codes'] ?? []), null)),
            ]],
            default => [[
                'champ' => (string) $c->type,
                'actuel' => null,
                'propose' => '—',
            ]],
        };

        // Les types « statut », « date_debut » et « structure_porteuse » portent
        // une source proposée : l'afficher, sinon la modération ne voit que
        // l'ancienne source de la fiche (verdict actuel) et valide à l'aveugle.
        $sourceProposee = trim((string) ($payload['source'] ?? ''));
        if (in_array($c->type, ['statut', 'date_debut', 'structure_porteuse'], true) && $sourceProposee !== '') {
            $lignes[] = [
                'champ' => 'Source',
                'actuel' => $verification?->lien ?: '—',
                'propose' => $sourceProposee,
            ];
        }

        return $lignes;
    }

    private static function statutActuel(?Verification $v, ?Projet $p): string
    {
        if ($v?->etat && $v->etat !== 'a_verifier') {
            return self::ETATS[(string) $v->etat] ?? (string) $v->etat;
        }

        if ($p === null) {
            return '—';
        }

        return self::ETATS_PROJET[$p->statut] ?? '—';
    }

    private static function statutSuggere(string $s): string
    {
        return self::ETATS_PROJET[$s] ?? $s;
    }

    private static function periode(mixed $debut, mixed $fin): ?string
    {
        if ($debut === null && $fin === null) {
            return null;
        }

        return $fin === null ? "depuis {$debut}" : "{$debut}–{$fin}";
    }

    private static function nbCommunes(Contribution $c): string
    {
        $n = Commune::query()->where('projet_id', $c->projet_id)->count();

        return "{$n} commune(s) au périmètre actuel";
    }

    /**
     * @param  array<string, string|null>  $communes  code => nom
     */
    private static function nomsCommunes(array $communes): string
    {
        if ($communes === []) {
            return '—';
        }

        return implode(', ', array_map(
            fn (string $code, ?string $nom) => ($nom !== null && $nom !== '' ? $nom : '')." ({$code})",
            array_keys($communes),
            $communes,
        ));
    }

    private const ETATS = [
        'confirme_termine' => 'terminé (vérifié)',
        'confirme_en_cours' => 'en cours (vérifié)',
        'toujours_a_venir' => 'à venir (vérifié)',
        'confirme_date' => 'dates confirmées',
        'statut_inconnu' => 'statut inconnu (vérifié)',
        'introuvable' => 'introuvable',
        'douteux' => 'douteux',
        'a_verifier' => 'en attente de vérification',
    ];

    private const ETATS_PROJET = [
        'termine' => 'terminé',
        'en_cours' => 'en cours',
        'a_venir' => 'va débuter',
        'va_debuter' => 'va débuter',
        'inconnu' => 'statut inconnu',
    ];
}

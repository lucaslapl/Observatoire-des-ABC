<?php

namespace App\Http\Controllers;

use App\Models\Commune;
use App\Models\Contribution;
use App\Models\Projet;
use App\Services\ContributionAnonymeService;
use App\Services\ContributionService;
use App\Support\LocalTime;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Historique public des contributions : toutes les propositions (anonymes
 * et d'inscrits), récentes d'abord, filtrables par statut et par
 * commune/projet, pagination serveur. Pages noindex : elles ne rejoignent
 * pas le sitemap.
 *
 * Disclosivité par statut :
 * - « en attente » : le projet visé et le champ concerné sont visibles
 *   (pour limiter les propositions en doublon), mais ni la valeur
 *   proposée ni la source ne sont exposées ;
 * - « refusée » : champ, date et raisons affichés, contenu limité au
 *   strict nécessaire ;
 * - « publiée » : date, fiche et champ, source, contributeur.
 *
 * Le refus « contenu inapproprié / spam » n'est jamais reproduit :
 * affichage générique uniquement. Aucune IP (ni hashée) ne sort jamais
 * de la table sur ces pages.
 */
class ContributionHistoriqueController extends Controller
{
    private const PER_PAGE = 20;

    private const TYPES = [
        'statut' => 'Statut de la démarche',
        'date_debut' => 'Dates de la démarche',
        'structure_porteuse' => 'Porteur de la démarche',
        'commune_ajout' => 'Périmètre / communes (ajout)',
        'commune_retrait' => 'Périmètre / communes (retrait)',
        'lien' => 'Lien vers la page officielle',
        'note' => 'Note',
        'autre' => 'Autre information',
        'nouveau_projet' => 'Proposition de nouvel ABC',
        'signalement_inexistant' => 'Signalement « ABC inexistant »',
    ];

    public function index(Request $request): Response
    {
        $statut = (string) $request->query('statut', 'toutes');
        if (! in_array($statut, ['toutes', 'en_attente', 'validee', 'refusee'], true)) {
            $statut = 'toutes';
        }
        $projet = trim((string) $request->query('projet', ''));
        $commune = strtoupper(trim((string) $request->query('commune', '')));

        $query = Contribution::query()
            ->leftJoin('projets', 'projets.id', '=', 'contributions.projet_id')
            ->select([
                'contributions.id', 'contributions.projet_id', 'contributions.user_id',
                'contributions.type', 'contributions.statut', 'contributions.payload_json',
                'contributions.raisons_refus_json', 'contributions.note_admin',
                'contributions.created_at',
                'projets.nom as projet_nom', 'projets.slug as projet_slug',
            ])
            ->whereNotIn('contributions.statut', ['annulee'])
            // M22 : une contribution enregistrée avec accepte_licence=false
            // n'est jamais exposée publiquement (payload, commentaire) —
            // la base légale de rediffusion (Licence Ouverte 2.0) doit avoir
            // été acceptée, ou la case absente pour les clients anciens.
            ->where(fn ($q) => $q
                ->whereNull('contributions.licence_acceptee')
                ->orWhere('contributions.licence_acceptee', true))
            ->orderByDesc('contributions.created_at')
            ->orderByDesc('contributions.id');

        if ($statut !== 'toutes') {
            $query->where('contributions.statut', $statut);
        }
        if ($projet !== '') {
            $query->where(fn ($q) => $q
                ->where('contributions.projet_id', $projet)
                ->orWhere('projets.slug', $projet));
        }
        if ($commune !== '') {
            $query->whereIn('contributions.projet_id', Commune::query()
                ->where('code_geographique', $commune)
                ->select('projet_id'));
        }

        $rows = $query->paginate(self::PER_PAGE)->withQueryString();

        $rows->through(fn (Contribution $c) => $this->entree($c));

        return Inertia::render('ContributionsHistorique', [
            'contributions' => $rows,
            'statut' => $statut,
            'projet' => $projet !== '' ? $projet : null,
            'commune' => $commune !== '' ? $commune : null,
            // Pages noindex : le prop pilote la balise meta robots du <Seo>.
            'noindex' => true,
        ]);
    }

    /**
     * Lien de suivi individuel à jeton : accessible sans compte, montre
     * la proposition avec son statut et ses raisons de refus.
     */
    public function suivi(string $token): Response
    {
        $contribution = Contribution::query()
            ->where('tracking_token', $token)
            ->first();

        abort_if($contribution === null, 404);

        $entree = $this->entree($contribution, suivi: true);
        $entree['reference'] = $contribution->reference;
        $entree['commentaire'] = $contribution->commentaire;

        return Inertia::render('ContributionSuivi', [
            'contribution' => $entree,
            'noindex' => true,
        ]);
    }

    /**
     * Une entrée de l'historique public, avec la disclosivité par statut
     * (voir la doc de la classe). En mode suivi, la valeur proposée est
     * montrée au porteur du lien : c'est sa proposition, le jeton est
     * aléatoire et suffisamment long.
     *
     * @return array<string, mixed>
     */
    private function entree(Contribution $c, bool $suivi = false): array
    {
        $spam = ContributionAnonymeService::estRefusSpam($c->raisons_refus_json);
        $payload = ContributionService::payloadArray($c);
        $user = $c->user;

        $entree = [
            'date' => LocalTime::heure($c->created_at),
            'champ' => self::TYPES[$c->type] ?? $c->type,
            'type' => $c->type,
            'statut' => $c->statut,
            'projet' => $c->projet_id !== null ? [
                'nom' => $c->projet_nom ?? Projet::query()->whereKey($c->projet_id)->value('nom'),
                'slug' => $c->projet_slug ?? Projet::query()->whereKey($c->projet_id)->value('slug'),
            ] : null,
            'contributeur' => ! $user || $user->contributions_anonymes
                ? 'un contributeur anonyme'
                : $user->name,
            // Raisons de refus affichées telles quelles ; le spam n'est
            // jamais reproduit, affichage générique uniquement.
            'raisons' => $c->statut === 'refusee'
                ? ContributionAnonymeService::raisonsPubliques($c->raisons_refus_json)
                : null,
            // M3 (arbitrage) : note_admin reste INTERNE dans la liste
            // publique, mais le porteur du jeton de suivi — l'auteur de la
            // proposition — voit la note libre du modérateur sur SA
            // proposition (page de suivi uniquement, jeton aléatoire de
            // 48 caractères).
            'note_refus' => $suivi && $c->statut === 'refusee' ? $c->note_admin : null,
        ];

        // « Publiée » : la correction est déjà sur la fiche, la source et
        // le contenu sont publics. « En attente » : ni la valeur proposée
        // ni la source ne sont exposées. « Refusée » : contenu limité au
        // strict nécessaire (raisons), sauf pour le porteur du jeton de
        // suivi — sa proposition, son jeton.
        if ($c->statut === 'validee') {
            $entree['source'] = (string) ($payload['source'] ?? null);
            $entree['contenu'] = $this->contenu($c);
        } elseif ($suivi) {
            $entree['source'] = $spam ? null : (string) ($payload['source'] ?? null);
            $entree['contenu'] = $spam ? null : $this->contenu($c);
        }

        return $entree;
    }

    /**
     * Valeur proposée, résumée en une ligne lisible par type.
     */
    private function contenu(Contribution $c): ?string
    {
        $payload = ContributionService::payloadArray($c);

        return match ($c->type) {
            'statut' => (string) ($payload['statut_suggere'] ?? ''),
            'date_debut' => trim((
                isset($payload['annee_debut_suggeree']) ? (string) $payload['annee_debut_suggeree'] : ''
            ).'–'.(
                isset($payload['annee_fin_suggeree']) ? (string) $payload['annee_fin_suggeree'] : ''
            ), '– '),
            'structure_porteuse' => (string) ($payload['structure_porteuse'] ?? ''),
            'lien' => (string) ($payload['lien'] ?? ''),
            'commune_ajout' => implode(', ', array_map(
                fn (array $x) => ($x['nom'] ?? '') !== '' ? (string) $x['nom'] : (string) $x['code'],
                array_values($payload['communes'] ?? []),
            )) ?: null,
            'commune_retrait' => implode(', ', array_map('strval', $payload['codes'] ?? [])) ?: null,
            default => (string) ($payload['texte'] ?? ($payload['note'] ?? '')) ?: null,
        };
    }
}

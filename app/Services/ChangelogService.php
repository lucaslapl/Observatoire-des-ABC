<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Commune;
use App\Models\Contribution;
use App\Models\Projet;
use App\Models\User;
use App\Support\LocalTime;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Journal public des modifications visibles sur la carte, alimenté par
 * `audit_log`. Seules les actions qui changent ce que le site montre sont
 * publiées : les actions internes (alertes de collecte, worklist, data_fix,
 * contributions refusées ou annulées…) restent invisibles.
 */
class ChangelogService
{
    /**
     * Actions de l'audit qui modifient les données publiées, affichées dans
     * l'historique complet d'une fiche projet.
     */
    private const ACTIONS_FICHE = ['verification', 'validee', 'retiree', 'modifiee', 'fusion', 'sync_dates', 'projet_supprime', 'projet_renomme'];

    /**
     * Actions affichées sur l'accueil : les corrections automatiques (audit
     * data_fix, synchronisation des dates) n'y figurent pas — elles restent
     * visibles dans l'historique des fiches concernées.
     */
    private const ACTIONS_ACCUEIL = ['verification', 'validee', 'retiree', 'modifiee', 'fusion', 'projet_supprime', 'projet_renomme'];

    /** Libellés des acteurs non humains (commandes artisan journalisées). */
    private const COMMANDES = [
        'abc:sync-confirmed-dates' => 'Synchronisation automatique',
        'abc:data-fix' => 'Audit automatique',
        'abc:merge-projects' => 'Fusion automatique',
    ];

    /** Libellés courts des verdicts, pour les diffs « avant → après ». */
    private const ETATS_COURTS = [
        'confirme_termine' => 'terminé',
        'confirme_en_cours' => 'en cours',
        'toujours_a_venir' => 'à venir',
        'confirme_date' => 'dates confirmées',
        'statut_inconnu' => 'statut inconnu',
        'introuvable' => 'introuvable',
        'douteux' => 'douteux',
        'a_verifier' => 'en attente de vérification',
    ];

    /** Libellés des verdicts de vérification manuelle. */
    private const VERDICTS = [
        'confirme_termine' => 'Statut vérifié : terminé',
        'confirme_en_cours' => 'Statut vérifié : en cours',
        'toujours_a_venir' => 'Statut vérifié : va débuter',
        'confirme_date' => 'Dates confirmées',
        'statut_inconnu' => 'Statut constaté : inconnu',
        'introuvable' => 'Projet introuvable à la vérification',
        'douteux' => 'Données jugées incertaines',
        'a_verifier' => 'Remis en attente de vérification',
    ];

    /** Libellés des contributions publiques, par type de correction. */
    private const CONTRIBUTIONS = [
        'statut' => 'Statut corrigé (contribution publiée)',
        'date_debut' => 'Dates corrigées (contribution publiée)',
        'structure_porteuse' => 'Structure porteuse renseignée (contribution publiée)',
        'note' => 'Note de vérification ajoutée (contribution publiée)',
        'lien' => 'Lien source ajouté (contribution publiée)',
        'autre' => 'Contribution publiée',
        'nouveau_projet' => 'Nouvel ABC ajouté (contribution publiée)',
        'commune_ajout' => 'Commune(s) ajoutée(s) au périmètre (contribution publiée)',
        'commune_retrait' => 'Commune(s) retirée(s) du périmètre (contribution publiée)',
        'signalement_inexistant' => 'Projet retiré de la carte (signalé « inexistant »)',
    ];

    public function paginate(int $perPage = 5): array
    {
        /** @var LengthAwarePaginator<AuditLog> $paginator */
        $paginator = AuditLog::query()
            ->whereIn('action', self::ACTIONS_ACCUEIL)
            // Seules les modifications effectuées par une personne figurent
            // dans la liste : tout ce qui vient d'une commande artisan (ex.
            // fusions « abc:merge-projects ») reste dans l'historique des
            // fiches projet.
            ->where(fn ($q) => $q->whereNull('par_admin')->orWhere('par_admin', 'not like', 'abc:%'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'journal_page');

        $page = $paginator->currentPage();
        $lastPage = max(1, $paginator->lastPage());

        return [
            'items' => $this->mapRows($paginator->getCollection(), avecCommunes: true),
            'page' => $page,
            'last_page' => $lastPage,
            'total' => $paginator->total(),
            'has_prev' => $page > 1,
            'has_next' => $page < $lastPage,
        ];
    }

    /**
     * Historique complet d'un projet, le plus récent en premier : ce que
     * un visiteur peut reconstituer de l'évolution de la fiche.
     *
     * @param  bool  $anonymiser  true (API publique v1) : aucun nom de
     *                            contributeur ni d'opérateur, crédit collectif.
     * @return array<int, array<string, mixed>>
     */
    public function pourProjet(string $projetId, bool $anonymiser = false): array
    {
        $rows = AuditLog::query()
            ->where(function ($q) {
                $q->whereIn('action', self::ACTIONS_FICHE)
                    ->orWhere('action', 'like', 'data_fix:%');
            })
            ->where(function ($q) use ($projetId) {
                $q->where('apres', 'like', '%"projet_id":"'.$projetId.'"%')
                    ->orWhere('avant', 'like', '%"projet_id":"'.$projetId.'"%')
                    ->orWhere('avant', 'like', '%"projet":"'.$projetId.'"%')
                    ->orWhere('apres', 'like', '%"canonique":{"id":"'.$projetId.'"%')
                    ->orWhereIn('contribution_id', Contribution::query()->where('projet_id', $projetId)->select('id'));
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        // Le LIKE attrape des faux positifs (doublon fusionné : le doublon
        // contient l'id, pas le canonique) : on affine via projetIdOf.
        $contributions = $this->contributionsOf($rows);
        $auteurs = $this->auteursHumains($rows);

        return $rows
            ->filter(fn (AuditLog $row) => $this->projetIdOf($row, $contributions) === $projetId)
            ->map(fn (AuditLog $row) => $this->entry($row, $contributions, collect(), null, $anonymiser, $auteurs))
            ->values()
            ->all();
    }

    /**
     * Journal public intégral pour l'API v1 : les mêmes entrées que
     * l'historique des fiches (ACTIONS_FICHE), dans le même ordre (le plus
     * récent d'abord), paginé par curseur. Les auteurs sont anonymisés :
     * crédit collectif, jamais nominatif.
     *
     * @return array{items: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function paginateApi(int $perPage): array
    {
        /** @var CursorPaginator<AuditLog> $paginator */
        $paginator = AuditLog::query()
            ->whereIn('action', self::ACTIONS_FICHE)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate($perPage);

        /** @var Collection<int, AuditLog> $rows */
        $rows = $paginator->getCollection();
        $contributions = $this->contributionsOf($rows);

        $projetIds = $rows
            ->map(fn (AuditLog $row) => $this->projetIdOf($row, $contributions))
            ->values();

        $items = $this->mapRows($rows, avecCommunes: true, anonymiser: true);
        foreach ($items as $i => $item) {
            $items[$i]['projet_id'] = $projetIds[$i] ?? null;
        }

        return [
            'items' => $items,
            'meta' => [
                'per_page' => $perPage,
                'next_cursor' => $paginator->nextCursor()?->encode(),
                'prev_cursor' => $paginator->previousCursor()?->encode(),
                'next_page_url' => $paginator->nextPageUrl(),
            ],
        ];
    }

    /**
     * @param  Collection<int, AuditLog>  $rows
     * @param  bool  $anonymiser  true (API v1) : crédit collectif des auteurs
     * @return array<int, array<string, mixed>>
     */
    private function mapRows(Collection $rows, bool $avecCommunes = false, bool $anonymiser = false): array
    {
        $contributions = $this->contributionsOf($rows);

        $projetIds = $rows
            ->map(fn (AuditLog $row) => $this->projetIdOf($row, $contributions))
            ->filter()
            ->unique()
            ->values();
        $projets = Projet::query()
            ->whereIn('id', $projetIds)
            ->get(['id', 'nom', 'nom_corrige', 'slug'])
            ->keyBy('id');

        // Commune principale de chaque projet (+ le nombre d'autres communes).
        $communes = $avecCommunes ? $this->communesOf($projetIds->all()) : null;
        $auteurs = $this->auteursHumains($rows);

        return $rows
            ->map(fn (AuditLog $row) => $this->entry($row, $contributions, $projets, $communes, $anonymiser, $auteurs))
            ->values()
            ->all();
    }

    /**
     * Résout les opérateurs humains désignés par leur email (par_admin des
     * actions admin) en nom affiché : email => nom, ou null quand le compte
     * a demandé l'anonymat ou n'existe plus. Un seul requête groupée.
     *
     * @param  Collection<int, AuditLog>  $rows
     * @return array<string, string|null>
     */
    private function auteursHumains(Collection $rows): array
    {
        $emails = $rows
            ->pluck('par_admin')
            ->filter(fn ($par) => is_string($par) && str_contains($par, '@'))
            ->unique()
            ->values()
            ->all();

        if ($emails === []) {
            return [];
        }

        return User::query()
            ->whereIn('email', $emails)
            ->get(['email', 'name', 'contributions_anonymes'])
            ->mapWithKeys(fn (User $u) => [$u->email => $u->contributions_anonymes ? null : $u->name])
            ->all();
    }

    /**
     * Libellé de la commune principale par projet, ex. « Vannes + 2 autres ».
     *
     * @param  array<int, string>  $projetIds
     * @return array<string, ?string>
     */
    private function communesOf(array $projetIds): array
    {
        return Commune::query()
            ->whereIn('projet_id', $projetIds)
            ->orderBy('libelle_geographique')
            ->get(['projet_id', 'libelle_geographique'])
            ->groupBy('projet_id')
            ->map(function (Collection $groupe) {
                $libelle = $groupe->first()?->libelle_geographique;

                return $groupe->count() > 1 ? "{$libelle} + ".($groupe->count() - 1).' autres' : $libelle;
            })
            ->all();
    }

    /**
     * @param  Collection<int, AuditLog>  $rows
     * @return Collection<int, Contribution>
     */
    private function contributionsOf(Collection $rows): Collection
    {
        return Contribution::query()
            ->whereIn('id', $rows->pluck('contribution_id')->filter()->unique()->values())
            ->with('user:id,name,contributions_anonymes')
            ->get(['id', 'projet_id', 'type', 'user_id', 'payload_json'])
            ->keyBy('id');
    }

    /**
     * @param  Collection<int, Contribution>  $contributions
     * @param  Collection<string, Projet>|Collection<int, Projet>  $projets
     * @param  array<string, ?string>|null  $communes
     * @param  array<string, string|null>  $auteurs  email => nom résolu (voir auteursHumains)
     * @return array<string, mixed>
     */
    private function entry(AuditLog $row, Collection $contributions, Collection $projets, ?array $communes = null, bool $anonymiser = false, array $auteurs = []): array
    {
        $avant = json_decode($row->avant ?? 'null', true) ?: [];
        $apres = json_decode($row->apres ?? 'null', true) ?: [];
        $contribution = $row->contribution_id ? $contributions->get($row->contribution_id) : null;

        $projetId = $this->projetIdOf($row, $contributions);
        $projet = $projetId ? $projets->get($projetId) : null;

        // Nom du projet : la fiche si elle existe encore, sinon le nom
        // figé dans le journal (fiche supprimée, ou fusion vers un canonique).
        $nom = $projet !== null ? $projet->nom_affiche : null;
        $nom ??= $apres['nom'] ?? $avant['nom'] ?? $apres['canonique']['nom'] ?? null;

        return [
            'date' => LocalTime::heure($row->created_at),
            'label' => $this->label($row->action, $apres, $contribution),
            'detail' => $this->detail($row->action, $apres, $avant),
            'auteur' => $this->auteur($row, $contribution, $anonymiser, $auteurs),
            'commune' => $communes[$projetId] ?? null,
            'projet_nom' => $nom,
            'projet_slug' => $projet?->slug,
        ];
    }

    /**
     * Auteur de la modification : le contributeur pour une suggestion
     * publique, l'opérateur sinon. Les emails ne sont jamais exposés
     * publiquement : un par_admin sous forme d'email est résolu en nom du
     * compte correspondant (transparence sur les actions de modération) ;
     * si le compte n'existe plus ou a demandé l'anonymat, on retombe sur
     * « un administrateur ».
     *
     * En mode anonymiser (API publique v1), aucun nom n'est exposé : les
     * contributeurs sont crédités collectivement, les opérateurs humains
     * regroupés sous « l'équipe de l'Observatoire des ABC » ; seuls les
     * libellés des traitements automatiques (abc:…) restent lisibles.
     *
     * @param  array<string, string|null>  $auteurs  email => nom résolu (voir auteursHumains)
     */
    private function auteur(AuditLog $row, ?Contribution $contribution, bool $anonymiser = false, array $auteurs = []): ?string
    {
        if ($row->action === 'validee') {
            if ($anonymiser) {
                return "les contributeurs de l'Observatoire des ABC";
            }

            // Les contributions antérieures à l'espace membre n'ont pas de
            // compte lié : le nom du contributeur n'existe pas dans les
            // données, on n'affiche jamais celui du valideur à la place.
            // Un contributeur ayant demandé l'anonymat est masqué de même.
            $user = $contribution?->user;

            return ! $user || $user->contributions_anonymes ? 'un contributeur anonyme' : $user->name;
        }

        $par = $row->par_admin;

        if (! $par) {
            return null;
        }

        // Les emails ne sont jamais exposés publiquement : on affiche le
        // nom du compte correspondant, jamais l'adresse.
        if (str_contains($par, '@')) {
            if ($anonymiser) {
                return "l'équipe de l'Observatoire des ABC";
            }

            return $auteurs[$par] ?? 'un administrateur';
        }

        // API v1 : le nom d'un opérateur humain n'est jamais exposé.
        if ($anonymiser && ! str_starts_with($par, 'abc:')) {
            return "l'équipe de l'Observatoire des ABC";
        }

        return self::COMMANDES[$par] ?? (str_starts_with($par, 'abc:') ? 'Traitement automatique' : $par);
    }

    /**
     * Identifiant du projet concerné, selon la forme de l'entrée :
     * verdict de vérification (projet_id dans apres/avant), contribution
     * (via contributions.projet_id), fusion (canonique) ou suppression
     * (avant.projet_id).
     *
     * @param  Collection<int, Contribution>  $contributions
     */
    private function projetIdOf(AuditLog $row, Collection $contributions): ?string
    {
        $apres = json_decode($row->apres ?? 'null', true) ?: [];
        $avant = json_decode($row->avant ?? 'null', true) ?: [];

        $id = $apres['projet_id']
            ?? $apres['canonique']['id']
            ?? $avant['projet_id']
            ?? $avant['projet']
            ?? null;

        // Certains formats d'audit (action « modifiee ») portent des
        // sous-objets sous des clés voisines : seul un identifiant
        // réellement sous forme de chaîne est retenu, sinon on retombe
        // sur la contribution liée.
        return is_string($id) ? $id
            : ($row->contribution_id ? $contributions->get($row->contribution_id)?->projet_id : null);
    }

    private function label(string $action, array $apres, ?Contribution $contribution): string
    {
        if ($action === 'verification') {
            return self::VERDICTS[$apres['etat'] ?? ''] ?? 'Vérification manuelle';
        }

        if ($action === 'validee') {
            $type = $contribution instanceof Contribution ? (string) $contribution->type : 'autre';
            $label = self::CONTRIBUTIONS[$type] ?? self::CONTRIBUTIONS['autre'];

            // Signalement « cet ABC n'existe pas » : la justification saisie
            // lors du signalement accompagne la suppression dans le journal.
            if ($type === 'signalement_inexistant' && $contribution instanceof Contribution) {
                $motif = trim((string) (ContributionService::payloadArray($contribution)['texte'] ?? ''));
                if ($motif !== '') {
                    $label .= ' : '.$motif;
                }
            }

            return $label;
        }

        if (str_starts_with($action, 'data_fix:')) {
            return 'Correction automatique (audit des données)';
        }

        return [
            'retiree' => 'Correction retirée',
            'modifiee' => 'Correction modifiée par la modération',
            'fusion' => 'Doublon fusionné',
            'sync_dates' => 'Dates resynchronisées',
            'projet_supprime' => 'Projet retiré de la carte',
            'projet_renomme' => 'Nom du projet corrigé',
        ][$action] ?? 'Mise à jour';
    }

    /**
     * Détail du changement effectué, pour la transparence : valeur avant →
     * valeur après quand le journal la porte (renommage, statut, période),
     * sinon la valeur atteinte seule (ex. « 2019-2023 »).
     *
     * @param  array<string, mixed>  $apres
     * @param  array<string, mixed>  $avant
     */
    private function detail(string $action, array $apres, array $avant): ?string
    {
        if ($action === 'projet_renomme') {
            $ancien = $avant['nom_corrige'] ?? $avant['nom'] ?? null;
            $nouveau = $apres['nom_corrige'] ?? $apres['nom'] ?? null;

            if (! $ancien || ! $nouveau || $ancien === $nouveau) {
                return null;
            }

            return "« {$ancien} » → « {$nouveau} »";
        }

        if (in_array($action, ['verification', 'sync_dates'], true)) {
            return $this->diffEtatEtDates($avant, $apres);
        }

        // Contributions (validee / modifiee / retiree) : l'état de la fiche
        // est journalisé en clair, ou imbriqué sous « verification » (voire
        // « projet » pour les plus anciennes entrées « modifiee »).
        if (in_array($action, ['validee', 'modifiee', 'retiree'], true)) {
            return $this->diffEtatEtDates($this->etatJournal($avant, $action), $this->etatJournal($apres, $action));
        }

        return null;
    }

    /**
     * Extrait l'état de vérification journalisé selon la forme de l'entrée :
     * à plat pour les contributions appliquées/retirées, imbriqué sous
     * « verification » (ou « projet » en format hérité) pour « modifiee ».
     *
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>
     */
    private function etatJournal(array $json, string $action): array
    {
        if ($action === 'modifiee') {
            $imbrique = $json['verification'] ?? $json['projet'] ?? null;

            return is_array($imbrique) ? $imbrique : $json;
        }

        return $json;
    }

    /**
     * Diff « avant → après » du verdict et de la période : « en attente de
     * vérification → terminé », « 2019-2023 → 2020-2024 ». Quand le journal
     * ne porte pas l'état antérieur, seule la valeur atteinte est montrée.
     *
     * @param  array<string, mixed>  $avant
     * @param  array<string, mixed>  $apres
     */
    private function diffEtatEtDates(array $avant, array $apres): ?string
    {
        $parties = [];

        $etatAvant = $avant['etat'] ?? null;
        $etatApres = $apres['etat'] ?? null;
        if ($etatAvant !== null && $etatApres !== null && $etatAvant !== $etatApres) {
            $parties[] = $this->etatCourt($etatAvant).' → '.$this->etatCourt($etatApres);
        }

        $periodeAvant = $this->periode($avant['annee_debut'] ?? null, $avant['annee_fin'] ?? null);
        $periodeApres = $this->periode($apres['annee_debut'] ?? null, $apres['annee_fin'] ?? null);
        if ($periodeApres !== null && $periodeAvant !== $periodeApres) {
            $parties[] = $periodeAvant !== null ? "{$periodeAvant} → {$periodeApres}" : $periodeApres;
        }

        return $parties === [] ? null : implode(' ; ', $parties);
    }

    /**
     * Formatte une période, ex. « 2019-2023 », « depuis 2019 », « jusqu'à 2023 ».
     */
    private function periode(mixed $debut, mixed $fin): ?string
    {
        if ($debut === null && $fin === null) {
            return null;
        }

        return $debut === null
            ? "jusqu'à {$fin}"
            : ($fin === null ? "depuis {$debut}" : "{$debut}-{$fin}");
    }

    private function etatCourt(mixed $etat): string
    {
        if (! is_string($etat)) {
            return '—';
        }

        return self::ETATS_COURTS[$etat] ?? $etat;
    }
}

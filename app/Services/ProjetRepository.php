<?php

namespace App\Services;

use App\Models\Commune;
use App\Models\Contribution;
use App\Models\ProjectAlias;
use App\Models\ProjectExclusion;
use App\Models\Projet;
use App\Models\Snapshot;
use App\Models\Verification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Upsert d'un projet + ses communes + snapshot (port de upsertProjet /
 * recordSnapshot côté Node).
 */
class ProjetRepository
{
    /** Ids exclus, chargés une fois par collect (mémoire). */
    private static ?array $excludedIds = null;

    /** Ids alias (projets fusionnés), chargés une fois par collect (mémoire). */
    private static ?array $aliasedIds = null;

    /** Ids vus dans les sources pendant le collect courant (mémoire). */
    private static array $ingestedIds = [];

    /** Ids créés pendant le collect courant (mémoire) : contrôle post-collect. */
    private static array $createdIds = [];

    /**
     * Démarre une nouvelle fenêtre de collect : vide les ids ingérés.
     * À appeler avant les collectors.
     */
    public static function resetIngested(): void
    {
        self::$ingestedIds = [];
        self::$createdIds = [];
    }

    /**
     * Ids créés depuis resetIngested() (contrôle post-collect : le pipeline
     * ne doit jamais créer en silence un doublon ou une masse de projets).
     *
     * @return array<int, string>
     */
    public static function createdIds(): array
    {
        return array_keys(self::$createdIds);
    }

    /**
     * Ids vus dans les sources depuis resetIngested().
     *
     * @return array<int, string>
     */
    public static function ingestedIds(): array
    {
        return array_keys(self::$ingestedIds);
    }

    /**
     * Marque un projet comme présent dans la source courante — même s'il
     * n'est pas ré-upserté (ex. wayback : apporte seulement les projets
     * inconnus, mais les projets existants restent vus dans la source).
     */
    public function markIngested(string $id): void
    {
        self::$ingestedIds[$id] = true;
    }

    public static function refreshExclusions(): void
    {
        self::$excludedIds = ProjectExclusion::query()->pluck('projet_id')->all();
        self::$aliasedIds = ProjectAlias::query()->pluck('alias_project_id')->all();
    }

    /**
     * Id d'un projet fusionné (alias) : il ne doit jamais être recréé par
     * un collect, sous peine d'annuler la fusion.
     */
    public function isAliased(string $id): bool
    {
        if (self::$aliasedIds === null) {
            $this->refreshExclusions();
        }

        return in_array($id, self::$aliasedIds ?? [], true);
    }

    public function isExcluded(string $id): bool
    {
        if (self::$excludedIds === null) {
            self::$excludedIds = ProjectExclusion::query()->pluck('projet_id')->all();
        }

        return in_array($id, self::$excludedIds, true);
    }

    public function upsertProjet(array $p): void
    {
        $this->markIngested($p['id']);

        if ($this->isExcluded($p['id'])) {
            return;
        }

        if ($this->isAliased($p['id'])) {
            return;
        }

        $data = [
            'nom' => $p['nom'],
            'structure_porteuse' => $p['structure_porteuse'] ?? null,
            'type_de_structure_porteuse' => $p['type_de_structure_porteuse'] ?? null,
            'annee_debut' => $p['annee_debut'] ?? null,
            'avancement_raw' => $p['avancement_raw'] ?? null,
            'statut' => $p['statut'],
            'ami_ofb' => $p['ami_ofb'] ?? null,
            'source' => $p['source'],
            'url_page' => $p['url_page'] ?? null,
        ];

        DB::transaction(function () use ($p, $data): void {
            $projet = Projet::find($p['id']);
            if ($projet) {
                if ($this->hasConfirmedDates($p['id'])) {
                    // Dates confirmées par un humain (contribution validée ou
                    // verdict de vérification) : la source ne doit pas les
                    // écraser. Une correction se fait par une nouvelle
                    // contribution ou un nouveau verdict.
                    unset($data['annee_debut']);
                }
                if ($this->hasStructurePorteuseHumaine($p['id'])) {
                    // Idem pour la structure porteuse renseignée manuellement
                    // (registre OFB incomplet) : la source ne l'écrase pas.
                    unset($data['structure_porteuse'], $data['type_de_structure_porteuse']);
                }
                $projet->fill($data);
                $projet->save();
            } else {
                $projet = Projet::create(['id' => $p['id']] + $data);
                self::$createdIds[$p['id']] = true;
            }

            // Lignes source dédoublonnées par code (1re occurrence conservée,
            // équivalent d'INSERT OR IGNORE).
            $rows = [];
            $seen = [];
            foreach ($p['communes'] ?? [] as $c) {
                $code = (string) $c['code_geographique'];
                if (isset($seen[$code])) {
                    continue;
                }
                $seen[$code] = true;
                $rows[] = [
                    'projet_id' => $p['id'],
                    'code_geographique' => $c['code_geographique'],
                    'libelle_geographique' => $c['libelle_geographique'] ?? null,
                    'epci' => $c['epci'] ?? null,
                    'libelle_epci' => $c['libelle_epci'] ?? null,
                    'departement' => $c['departement'] ?? null,
                    'libelle_departement' => $c['libelle_departement'] ?? null,
                    'region' => $c['region'] ?? null,
                    'libelle_pnr' => $c['libelle_pnr'] ?? null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            $this->syncCommunes($p['id'], $rows);
        });
    }

    /**
     * Synchronise les communes d'un projet avec la source SANS effacer le
     * travail humain (invariant n°1) :
     * - une commune ajoutée par une contribution « commune_ajout » validée
     *   survit au collect même si elle est absente de la source ;
     * - une commune retirée par une contribution « commune_retrait » validée
     *   n'est pas réinsérée même si elle figure encore dans la source ;
     * - les autres communes suivent la source via un UPSERT sur la clé
     *   primaire (projet_id, code_geographique) : les coordonnées géocodées
     *   (lon/lat…) ne sont plus effacées à chaque collect comme avec
     *   l'ancien delete + insert.
     * En cas d'ajout puis de retrait (ou l'inverse), la contribution
     * validée la plus récente prime. Le retrait de la contribution (statut
     * « retiree ») lève la protection et rend la main à la source, comme
     * pour les dates et la structure porteuse.
     *
     * @param  array<int, array<string, mixed>>  $rows  lignes source dédoublonnées
     */
    protected function syncCommunes(string $projetId, array $rows): void
    {
        $sourceCodes = array_values(array_map(
            static fn (array $r): string => (string) $r['code_geographique'],
            $rows,
        ));

        // Codes ajoutés / retirés par l'humain (contributions validées, dans
        // l'ordre chronologique : la plus récente prime). Attention : les
        // codes INSEE numériques deviennent des clés ENTIÈRES dans un
        // tableau PHP — on les reconvertit en chaîne à chaque usage.
        $ajoutes = []; // code => libellé fourni par le contributeur
        $retires = []; // code => true
        $contributions = Contribution::where('projet_id', $projetId)
            ->where('statut', 'validee')
            ->whereIn('type', ['commune_ajout', 'commune_retrait'])
            ->orderBy('id')
            ->get();
        foreach ($contributions as $c) {
            $payload = ContributionService::payloadArray($c);
            if ($c->type === 'commune_ajout') {
                foreach ((array) ($payload['communes'] ?? []) as $entree) {
                    $code = is_array($entree) ? (string) ($entree['code'] ?? '') : (string) $entree;
                    if ($code === '') {
                        continue;
                    }
                    $ajoutes[$code] = is_array($entree) ? ($entree['nom'] ?? null) : null;
                    unset($retires[$code]);
                }
            } else {
                foreach ((array) ($payload['codes'] ?? []) as $code) {
                    $code = (string) $code;
                    if ($code === '') {
                        continue;
                    }
                    $retires[$code] = true;
                    unset($ajoutes[$code]);
                }
            }
        }
        $codesAjoutes = array_map('strval', array_keys($ajoutes));
        $codesRetires = array_map('strval', array_keys($retires));

        // 1. Les retraits humains priment sur la source : suppression même
        //    si la commune y figure encore.
        if ($codesRetires !== []) {
            Commune::where('projet_id', $projetId)
                ->whereIn('code_geographique', $codesRetires)
                ->delete();
        }

        // 2. Les communes absentes de la source disparaissent, SAUF celles
        //    ajoutées par l'humain.
        $conserver = array_values(array_unique(array_merge($sourceCodes, $codesAjoutes)));
        $query = Commune::where('projet_id', $projetId);
        if ($conserver === []) {
            $query->delete();
        } else {
            $query->whereNotIn('code_geographique', $conserver)->delete();
        }

        // 3. Upsert des lignes source (hors codes retirés par l'humain) sur
        //    la clé primaire composite : seules les colonnes source sont
        //    mises à jour, les colonnes géocodées sont préservées.
        $rowsSource = array_values(array_filter(
            $rows,
            static fn (array $r): bool => ! in_array((string) $r['code_geographique'], $codesRetires, true),
        ));
        if ($rowsSource !== []) {
            Commune::upsert(
                $rowsSource,
                ['projet_id', 'code_geographique'],
                ['libelle_geographique', 'epci', 'libelle_epci', 'departement', 'libelle_departement', 'region', 'libelle_pnr', 'updated_at'],
            );
        }

        // 4. Filet de sécurité : une commune ajoutée par l'humain, absente
        //    de la source et de la base (cas limite), est recréée avec le
        //    libellé fourni par le contributeur.
        $presentes = Commune::where('projet_id', $projetId)->pluck('code_geographique')->all();
        foreach ($ajoutes as $code => $nom) {
            $code = (string) $code;
            if (! in_array($code, $sourceCodes, true) && ! in_array($code, $presentes, true)) {
                Commune::insert([[
                    'projet_id' => $projetId,
                    'code_geographique' => $code,
                    'libelle_geographique' => $nom,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]]);
            }
        }
    }

    /**
     * Des dates ont été confirmées par un humain : soit une contribution de
     * dates (type date_debut) validée, soit un verdict de vérification
     * (« confirme_date » ou ligne « Dates confirmées : … » dans la note).
     * Ces valeurs humaines doivent survivre aux collects suivants. Le
     * retrait de la contribution (statut retiree) retire la protection
     * correspondante et rend la main à la source.
     */
    protected function hasConfirmedDates(string $projetId): bool
    {
        return Contribution::query()
            ->where('projet_id', $projetId)
            ->where('type', 'date_debut')
            ->where('statut', 'validee')
            ->exists()
            || Verification::query()
                ->where('projet_id', $projetId)
                ->where(fn ($q) => $q
                    ->where('etat', 'confirme_date')
                    ->orWhere('note', 'LIKE', '%Dates confirmées%'))
                ->exists();
    }

    /**
     * Une structure porteuse a été renseignée par un humain : soit une
     * contribution de type structure_porteuse validée, soit un verdict de
     * vérification portant la ligne « Structure porteuse confirmée : … »
     * dans note_auto. La valeur humaine doit survivre aux collects
     * suivants. Le retrait de la contribution (statut retiree) lève la
     * protection et rend la main à la source.
     */
    protected function hasStructurePorteuseHumaine(string $projetId): bool
    {
        return Contribution::query()
            ->where('projet_id', $projetId)
            ->where('type', 'structure_porteuse')
            ->where('statut', 'validee')
            ->exists()
            || Verification::query()
                ->where('projet_id', $projetId)
                ->where('note_auto', 'LIKE', '%'.Verification::MARQUEUR_STRUCTURE_CONFIRMEE.'%')
                ->exists();
    }

    public function recordSnapshot(string $snapshotDate, string $projetId, string $avancement, string $source): void
    {
        if ($this->isExcluded($projetId)) {
            return;
        }

        if ($this->isAliased($projetId)) {
            return;
        }

        // Date passée en Carbon : la clé de recherche doit se sérialiser
        // exactement comme la valeur stockée (SQLite compare les dates en
        // texte, '2026-10-22' ≠ '2026-10-22 00:00:00' — un re-collect le
        // même jour violait sinon la clé primaire composite).
        Snapshot::updateOrCreate(
            ['snapshot_date' => Carbon::parse($snapshotDate), 'projet_id' => $projetId],
            ['avancement' => $avancement, 'source' => $source],
        );
    }
}

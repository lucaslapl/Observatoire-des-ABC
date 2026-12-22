<?php

namespace App\Services;

use App\Models\Commune;
use App\Models\Contribution;
use App\Models\Projet;
use App\Models\Verification;
use Illuminate\Support\Str;

/**
 * Statistiques d'ensemble (port de /api/meta et /api/stats).
 */
class StatsService
{
    public function __construct(
        private RegionService $regions,
        private DepartementService $departements,
        private SourceRevisionService $revisions,
    ) {}

    /**
     * Expression SQL du statut affiché : le verdict de vérification l'emporte
     * sur le statut calculé (même règle que la carte et les fiches), pour que
     * les compteurs de l'accueil correspondent à ce qui est affiché.
     */
    private function statutAffichageSql(): string
    {
        $cases = '';
        foreach (StatusService::VERIFICATION_STATUT as $etat => $statut) {
            $cases .= "WHEN verifications.etat = '{$etat}' THEN '{$statut}' ";
        }

        return "COALESCE(CASE {$cases}END, projets.statut)";
    }

    public function meta(): array
    {
        // Une seule requête groupée remplace cinq COUNT(*) sur `projets`
        // (la forme de la sortie reste strictement identique : parité API).
        $rows = Projet::query()
            ->leftJoin('verifications', 'verifications.projet_id', '=', 'projets.id')
            ->selectRaw(
                $this->statutAffichageSql().' as statut_affichage, '
                .'COUNT(*) as n, '
                .'SUM(CASE WHEN projets.potentiellement_termine THEN 1 ELSE 0 END) as pt, '
                .'SUM(CASE WHEN projets.potentiellement_en_cours THEN 1 ELSE 0 END) as pec, '
                .'SUM(CASE WHEN projets.estime_termine THEN 1 ELSE 0 END) as et, '
                ."SUM(CASE WHEN projets.source = 'wayback' THEN 1 ELSE 0 END) as wayback"
            )
            ->groupBy('statut_affichage')
            ->orderBy('statut_affichage')
            ->get();

        return [
            // M36 : date de la révision réellement ingérée si persistée,
            // sinon date pinnée de config (structure inchangée, parité API).
            'sources' => $this->revisions->dates(),
            'stats' => $rows
                ->map(fn ($r) => ['statut' => $r->statut_affichage, 'n' => (int) $r->n])
                ->values()
                ->all(),
            'countProjets' => (int) $rows->sum('n'),
            // Communes couvertes distinctes (hors anomalies), mêmes règles
            // que les chiffres des pages À propos / Méthodologie.
            'countCommunes' => Commune::where('anomalie', false)->distinct()->count('code_geographique'),
            'countPotentiellementTermines' => (int) $rows->sum('pt'),
            'countPotentiellementEnCours' => (int) $rows->sum('pec'),
            'countDonnees2022' => (int) $rows->sum('wayback'),
            'countEstimes' => (int) $rows->sum('et'),
            'countVerifies' => Verification::where('etat', '!=', 'a_verifier')->count(),
            'countAnomalies' => Commune::where('anomalie', true)->count(),
            'countNonLocalises' => Projet::query()
                ->whereDoesntHave('communes', fn ($q) => $q
                    ->whereNotNull('lon')
                    ->whereNotNull('lat')
                    ->where(fn ($q2) => $q2->where('lon', '!=', 0)->orWhere('lat', '!=', 0)))
                ->count(),
            // Publications directes (modération a posteriori) : activité
            // de contribution sur les 7 derniers jours.
            'countContributions7j' => Contribution::query()
                ->where('statut', 'validee')
                ->where('created_at', '>=', now()->subDays(7))
                ->count(),
        ];
    }

    public function stats(): array
    {
        return Projet::query()
            ->leftJoin('verifications', 'verifications.projet_id', '=', 'projets.id')
            ->selectRaw($this->statutAffichageSql().' as statut_affichage, COUNT(*) as n')
            ->groupBy('statut_affichage')
            ->orderBy('statut_affichage')
            ->get()
            ->map(fn ($r) => ['statut' => $r->statut_affichage, 'n' => (int) $r->n])
            ->values()
            ->all();
    }

    /**
     * Index du territoire : régions et départements présents dans les données,
     * avec nombre de projets distincts. Sert au maillage interne (SEO).
     *
     * @return array{regions: array<int, array{slug:string,label:string,n:int}>, departements: array<int, array{code:string,label:string,n:int}>}
     */
    public function index(): array
    {
        $regionRows = Commune::query()
            ->whereNotNull('region')
            ->selectRaw('region, COUNT(DISTINCT projet_id) as n')
            ->groupBy('region')
            ->get();

        $regions = [];
        foreach ($regionRows as $row) {
            $label = $this->regions->label($row->region);
            if (! $label) {
                continue;
            }
            $slug = Str::slug($label);
            $regions[$slug] ??= ['slug' => $slug, 'label' => $label, 'n' => 0];
            $regions[$slug]['n'] += (int) $row->n;
        }
        uasort($regions, fn ($a, $b) => strcmp($a['label'], $b['label']));

        $departements = Commune::query()
            ->whereNotNull('departement')
            ->selectRaw('departement, MAX(libelle_departement) as libelle, COUNT(DISTINCT projet_id) as n')
            ->groupBy('departement')
            ->orderBy('departement')
            ->get()
            ->map(fn ($d) => [
                'code' => mb_strtolower((string) $d->departement),
                // Libellé canonique du référentiel : les libellés des
                // sources varient (« Rhône » / « Rhone »).
                'label' => $this->departements->label($d->departement)
                    ?: ($d->libelle ?: (string) $d->departement),
                'n' => (int) $d->n,
            ])
            ->values()
            ->all();

        return [
            'regions' => array_values($regions),
            'departements' => $departements,
        ];
    }
}

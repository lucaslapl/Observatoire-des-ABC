<?php

namespace App\Http\Controllers;

use App\Models\Actualite;
use App\Models\Commune;
use App\Models\ProjectAlias;
use App\Models\Projet;
use App\Models\Verification;
use App\Services\ChangelogService;
use App\Services\LandingService;
use App\Services\MarkdownService;
use App\Services\PatrimoineEcologiqueService;
use App\Services\StatsService;
use App\Services\VerificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PageController extends Controller
{
    public function __construct(
        private StatsService $stats,
        private VerificationService $verifications,
        private LandingService $landing,
        private ChangelogService $changelog,
        private MarkdownService $markdown,
        private PatrimoineEcologiqueService $patrimoine,
    ) {}

    public function index(): Response
    {
        return Inertia::render('Map', [
            'meta' => $this->stats->meta(),
            'index' => $this->stats->index(),
            'journal' => $this->changelog->paginate(),
            'dernieresActualites' => $this->publishedActualites(3, 160),
            'isAdmin' => auth()->check() && auth()->user()->hasRole('admin'),
        ]);
    }

    public function carte(): Response
    {
        return Inertia::render('Carte', [
            'meta' => $this->stats->meta(),
            'isAdmin' => auth()->check() && auth()->user()->hasRole('admin'),
        ]);
    }

    public function verify(Request $request): Response
    {
        $props = $this->verifications->list(true) + [
            'candidats' => $this->verifications->candidatsFondsVert(),
        ];

        // M3 : note_auto (notes automatiques du collect : « Doublon
        // suspect », « année absente du registre »…) est une note INTERNE —
        // le modèle Verification la désigne « jamais affichée publiquement ».
        // /verify étant une worklist publique, on retire la donnée des props
        // pour tout visiteur sans rôle admin/modérateur (le client conditionne
        // déjà l'affichage, mais la donnée ne doit pas voyager).
        $user = $request->user();
        if (! $user || ! $user->hasAnyRole(['admin', 'moderateur'])) {
            $props['projets'] = array_map(
                fn (array $p) => array_diff_key($p, ['note_auto' => true]),
                $props['projets'],
            );
        }

        return Inertia::render('Verify', $props);
    }

    /**
     * Page projet, résolue par slug. Un slug absent de `projets` mais présent
     * dans `project_aliases` (projet fusionné) redirige en 301 vers la page
     * du projet canonique : les URLs historiques ne deviennent jamais des 404.
     */
    public function projet(string $slug): Response|RedirectResponse
    {
        $projet = Projet::where('slug', $slug)->first();

        if (! $projet) {
            $alias = ProjectAlias::where('alias_slug', $slug)->first();
            if ($alias && ($canonique = Projet::find($alias->project_id))) {
                return redirect()->to('/abc/'.$canonique->slug, 301);
            }
            abort(404);
        }

        return Inertia::render('Projet', [
            'projet' => $this->landing->projet($projet),
            // Comptages INPN sur le périmètre (communes non écartées) :
            // annoncent la page dédiée ci-dessous quand il y a du patrimoine.
            'patrimoine_resume' => $this->patrimoine->resumePerimetre($this->codesPerimetre($projet)),
        ]);
    }

    /**
     * Page dédiée « patrimoine écologique du périmètre » d'un ABC
     * (/abc/{slug}/patrimoine) : ZNIEFF, sites Natura 2000 et aires
     * protégées touchant les communes du périmètre. Même résolution
     * d'alias que la fiche projet (301 vers le projet canonique).
     */
    public function projetPatrimoine(string $slug): Response|RedirectResponse
    {
        $projet = Projet::where('slug', $slug)->first();

        if (! $projet) {
            $alias = ProjectAlias::where('alias_slug', $slug)->first();
            if ($alias && ($canonique = Projet::find($alias->project_id))) {
                return redirect()->to('/abc/'.$canonique->slug.'/patrimoine', 301);
            }
            abort(404);
        }

        $projet->loadMissing('communes');

        $regionLabel = $projet->communes
            ->map(fn ($c) => $this->landing->regionLabel($c->region))
            ->filter()
            ->countBy()
            ->sortDesc()
            ->keys()
            ->first();

        return Inertia::render('ProjetPatrimoine', [
            'projet' => [
                'nom' => $projet->nom_affiche,
                'slug' => $projet->slug,
                'region_label' => $regionLabel,
                'region_slug' => $regionLabel ? $this->landing->regionSlug($regionLabel) : null,
                'nb_communes' => $projet->communes->count(),
                'nb_communes_ecartees' => $projet->communes->where('anomalie', true)->count(),
            ],
            'patrimoine' => $this->patrimoine->pourPerimetre(
                $this->codesPerimetre($projet),
                $this->paramPage('znieff'),
                $this->paramPage('natura'),
                $this->paramPage('aires'),
            ),
        ]);
    }

    /**
     * Page courante d'une section paginée de /abc/{slug}/patrimoine
     * (?znieff=N&natura=M&aires=K) : entier >= 1, borné par le service.
     */
    private function paramPage(string $param): int
    {
        return max(1, (int) request()->query($param, '1'));
    }

    /**
     * Codes INSEE des communes du périmètre retenues pour le patrimoine
     * INPN : les communes « anomalie » (association douteuse) sont écartées,
     * comme pour la démographie de la fiche.
     *
     * @return array<int, string>
     */
    private function codesPerimetre(Projet $projet): array
    {
        return $projet->communes
            ->where('anomalie', false)
            ->pluck('code_geographique')
            ->unique()
            ->values()
            ->all();
    }

    public function commune(string $code): Response
    {
        return Inertia::render('Commune', [
            'commune' => $this->landing->commune($code),
            'patrimoine' => $this->patrimoine->pourCommune($code),
        ]);
    }

    public function departement(string $code): Response|RedirectResponse
    {
        // Une seule forme canonique (minuscules) : la casse demandée
        // (/departement/56A) redirige vers la forme indexée.
        $norm = mb_strtolower($code);
        if ($code !== $norm) {
            return redirect()->to(route('departement.show', ['code' => $norm]), 301);
        }

        return Inertia::render('Departement', [
            'departement' => $this->landing->departement($code),
        ]);
    }

    public function region(string $slug): Response
    {
        return Inertia::render('Region', [
            'region' => $this->landing->region($slug),
        ]);
    }

    public function actualite(Actualite $actualite): Response
    {
        return Inertia::render('Actualite', [
            'actualite' => $this->landing->actualite($actualite),
        ]);
    }

    public function aPropos(): Response
    {
        $meta = $this->stats->meta();

        return Inertia::render('APropos', [
            'chiffres' => [
                'projets' => $meta['countProjets'],
                'communes' => Commune::query()->where('anomalie', false)->distinct()->count('code_geographique'),
                'verifies' => $meta['countVerifies'],
            ],
        ]);
    }

    public function methodologie(): Response
    {
        $meta = $this->stats->meta();

        return Inertia::render('Methodologie', [
            'chiffres' => [
                'projets' => $meta['countProjets'],
                'communes' => Commune::query()->where('anomalie', false)->distinct()->count('code_geographique'),
                'verifies' => $meta['countVerifies'],
                'doublons_fusionnes' => ProjectAlias::count(),
                'en_verification' => Verification::where('etat', 'a_verifier')->count(),
            ],
        ]);
    }

    public function faq(): Response
    {
        return Inertia::render('Faq');
    }

    public function mentionsLegales(): Response
    {
        return Inertia::render('MentionsLegales');
    }

    public function confidentialite(): Response
    {
        return Inertia::render('Confidentialite');
    }

    /**
     * Page publique « API & conditions d'utilisation » : endpoints v1,
     * licence LO 2.0, crédit attendu, limites d'usage et versionnement.
     */
    public function api(): Response
    {
        return Inertia::render('Api');
    }

    public function actualites(): Response
    {
        return Inertia::render('Actualites', ['actualites' => $this->publishedActualites()]);
    }

    /**
     * Actualités publiées (date passée ou absente), les plus récentes d'abord.
     * La liste publique n'affiche qu'un extrait en texte brut : le Markdown
     * brut ne doit jamais fuiter dans les pages index.
     *
     * @return array<int, array{id: int, titre: string, slug: string, extrait: string, date_publication: string|null}>
     */
    private function publishedActualites(?int $limit = null, int $extrait = 300): array
    {
        return Actualite::query()
            ->where('statut', 'publie')
            ->where(fn ($q) => $q->whereNull('date_publication')->orWhere('date_publication', '<=', now()))
            ->orderByDesc('date_publication')
            ->when($limit, fn ($q) => $q->limit($limit))
            ->get(['id', 'titre', 'slug', 'contenu', 'date_publication'])
            ->map(fn (Actualite $a) => [
                'id' => $a->id,
                'titre' => $a->titre,
                'slug' => $a->slug,
                'extrait' => $this->markdown->toText($a->contenu, $extrait),
                'date_publication' => $a->date_publication?->toDateString(),
            ])
            ->values()
            ->all();
    }

    public function diag(): array
    {
        return [
            'adminState' => config('abc.admin.password') ? 'hash' : 'absent',
            'envFilePresent' => file_exists(base_path('.env')),
            'root' => base_path(),
            'dbDefault' => config('database.default'),
        ];
    }
}

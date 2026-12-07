<?php

namespace App\Services;

use App\Models\Actualite;
use App\Models\Commune;
use App\Models\Contribution;
use App\Models\Projet;
use App\Support\LocalTime;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class LandingService
{
    public function __construct(
        private RegionService $regions,
        private DepartementService $departements,
        private StatusService $status,
        private NomService $noms,
        private ChangelogService $changelog,
        private MarkdownService $markdown,
    ) {}

    public const STATUTS =
        ['a_venir' => 'Va débuter', 'en_cours' => 'En cours', 'termine' => 'Terminé', 'inconnu' => 'Statut inconnu'];

    public const SOURCES =
        ['data.gouv' => 'Registre OFB', 'wayback' => 'Registre OFB (archives 2022)', 'fondsvert-p113-2024' => 'Fonds vert 2024', 'fondsvert-p113-2025' => 'Fonds vert 2025', 'contribution' => 'Contribution'];

    /**
     * Auteur de la proposition d'un ABC source « contribution » : le nom du
     * compte lieur, ou « un contributeur anonyme » s'il n'existe plus ou a
     * demandé l'anonymat de ses contributions.
     */
    private function contributeurDuProjet(Projet $projet): ?string
    {
        if ($projet->source !== 'contribution') {
            return null;
        }

        $contribution = Contribution::query()
            ->where('projet_id', $projet->id)
            ->where('type', 'nouveau_projet')
            ->with('user:id,name,contributions_anonymes')
            ->first(['id', 'user_id']);

        $user = $contribution?->user;

        return ! $user || $user->contributions_anonymes
            ? 'un contributeur anonyme'
            : $user->name;
    }

    /**
     * Auteurs des corrections publiées appliquées à cette fiche, tous
     * types confondus hors « nouveau_projet » (la proposition d'un ABC
     * est créditée à part, via `contributeur`). Le nom du compte, ou
     * « un contributeur anonyme » s'il n'existe plus ou a demandé
     * l'anonymat de ses contributions. Les corrections retirées par la
     * modération (statut « retiree ») ne sont pas créditées.
     *
     * @return array<int, string>
     */
    private function contributeursDuProjet(Projet $projet): array
    {
        return Contribution::query()
            ->where('projet_id', $projet->id)
            ->where('statut', 'validee')
            ->where('type', '!=', 'nouveau_projet')
            ->with('user:id,name,contributions_anonymes')
            ->get(['id', 'user_id'])
            ->map(fn (Contribution $c) => ! $c->user || $c->user->contributions_anonymes
                ? 'un contributeur anonyme'
                : $c->user->name)
            ->unique()
            ->values()
            ->all();
    }

    public function statutLabel(?string $statut): string
    {
        return self::STATUTS[$statut] ?? (! $statut ? 'Statut inconnu' : Str::headline($statut));
    }

    public function sourceLabel(?string $source): string
    {
        return self::SOURCES[$source] ?? ($source ?: '—');
    }

    public function regionLabel(?string $value): ?string
    {
        return $this->regions->normalizeToLabel($value);
    }

    public function regionSlug(?string $value): ?string
    {
        $label = $this->regionLabel($value);

        return $label ? $this->regions->slug($label) : null;
    }

    /**
     * Fiche projet (page /abc/{slug}).
     */
    public function projet(Projet $projet): array
    {
        $projet->loadMissing(['communes' => fn ($q) => $q->orderBy('libelle_geographique')], 'enrichissement', 'verification');

        $communes = $projet->communes
            ->map(fn (Commune $c) => $this->communeListing($c, includeProjet: false))
            ->values()
            ->all();

        $regionLabel = $projet->communes
            ->map(fn ($c) => $this->regionLabel($c->region))
            ->filter()
            ->countBy()
            ->sortDesc()
            ->keys()
            ->first();

        // Département majoritaire du périmètre (même logique que la région
        // majoritaire) : badge d'entête de la fiche, fil d'Ariane (niveau
        // département) et SEO. Deux champs seulement, la liste complète des
        // communes porte déjà le détail par commune.
        // Le décompte ne passe JAMAIS les codes par des clés de tableau :
        // PHP y convertirait '49' en 49 et '01' en 1 — le code département
        // doit rester une chaîne (routes /departement/{code}, '2a', '971'…).
        $codesDept = $projet->communes
            ->filter(fn (Commune $c) => ! $c->anomalie)
            ->map(fn (Commune $c) => $this->departementOf($c))
            ->filter()
            ->values();
        $deptCode = $codesDept
            ->unique()
            ->map(fn (string $code) => ['code' => $code, 'n' => $codesDept->filter(fn (string $c) => $c === $code)->count()])
            ->sort(fn (array $a, array $b) => $b['n'] <=> $a['n'] ?: strcmp($a['code'], $b['code']))
            ->first()['code'] ?? null;
        $deptLabel = collect($communes)
            ->firstWhere('departement_code', $deptCode)['departement_label'] ?? null;

        // PNR couvrant au moins une commune du périmètre (colonne libelle_pnr
        // de la source data.gouv, souvent vide). Le libellé est porté par
        // chaque ligne commune : on déduplique pour la fiche.
        $pnrs = $projet->communes
            ->pluck('libelle_pnr')
            ->filter(fn (?string $v) => $v !== null && trim($v) !== '')
            ->map(fn (string $v) => trim($v))
            ->unique()
            ->sort()
            ->values()
            ->all();

        // Démographie du périmètre (populations légales INSEE et superficie
        // IGN Admin Express via geo.api.gouv.fr,
        // dénormalisée sur les lignes communes par le géocodage). Les communes
        // écartées (anomalie) ne comptent pas. Périmètre mono-commune :
        // population, superficie et densité ; multi-communes : population
        // totale approximative (somme), la densité n'ayant pas de sens.
        $demographie = $this->demographiePerimetre($projet->communes);

        $verification = $projet->verification
            ? [
                'etat' => $projet->verification->etat,
                'label' => $this->verdictLabel($projet->verification->etat),
                'note' => $projet->verification->note,
                'lien' => $projet->verification->lien,
                'verifieLe' => LocalTime::heure($projet->verification->verifie_le),
            ]
            : null;

        // Statut affiché : le verdict de vérification prime sur le statut
        // calculé, comme sur la carte (GeoJsonService::statut_affichage).
        $statutVerifie = $this->status->statutDepuisVerification($projet->verification?->etat);
        $statutAffiche = $statutVerifie ?? $projet->statut;

        return [
            'id' => $projet->id,
            'nom' => $this->noms->projet($projet->nom_affiche, $projet->structure_porteuse),
            'slug' => $projet->slug,
            'structure_porteuse' => $this->noms->structurePorteuse($projet->structure_porteuse),
            'type_de_structure_porteuse' => $projet->type_de_structure_porteuse,
            'annee_debut' => $projet->annee_debut,
            'annee_fin' => $projet->annee_fin,
            'statut' => $statutAffiche,
            'statut_label' => $this->statutLabel($statutAffiche),
            // Vrai quand le statut affiché vient d'une vérification manuelle ;
            // faux quand il reprend tel quel la source d'origine (registre,
            // Fonds vert, archives 2022).
            'statut_verifie' => $statutVerifie !== null,
            'source' => $projet->source,
            'source_label' => $this->sourceLabel($projet->source),
            // Auteur d'un ABC issu d'une proposition (source « contribution ») :
            // le nom du compte, masqué s'il a demandé l'anonymat — même règle
            // que la carte (GeoJsonService) et le journal (ChangelogService).
            // Null pour les fiches issues des sources officielles.
            'contributeur' => $this->contributeurDuProjet($projet),
            // Auteurs des corrections publiées appliquées à la fiche
            // (statut, dates, note, lien, communes) : mêmes noms que ceux
            // affichés dans l'historique, portés aussi hors de la seule
            // section « Historique des modifications ».
            'contributeurs' => $this->contributeursDuProjet($projet),
            'url_page' => $projet->url_page,
            'ami_ofb' => $projet->ami_ofb,
            'potentiellement_termine' => (bool) $projet->potentiellement_termine,
            'potentiellement_en_cours' => (bool) $projet->potentiellement_en_cours,
            'estime_termine' => (bool) $projet->estime_termine,
            'donnees_2022' => $projet->source === 'wayback',
            'description' => $projet->enrichissement?->description,
            'verification' => $verification,
            'communes' => $communes,
            'communes_anomalies' => $projet->communes->where('anomalie', true)->count(),
            'demographie' => $demographie,
            // Projets ABC voisins (au moins une commune à moins de
            // abc.voisinage_km du périmètre). Null quand aucune commune du
            // périmètre n'est géocodée : la section n'a alors pas de sens.
            'voisinage_km' => (float) config('abc.voisinage_km'),
            'voisins' => $this->projetsVoisins($projet, $projet->communes),
            'pnrs' => $pnrs,
            'region_label' => $regionLabel,
            'region_slug' => $regionLabel ? $this->regions->slug($regionLabel) : null,
            'departement' => ['code' => $deptCode, 'label' => $deptLabel ?: $this->departements->label($deptCode)],
            // Historique public des modifications apportées à cette fiche
            // (vérifications, contributions validées, fusions…), le plus
            // récent en premier.
            'historique' => $this->changelog->pourProjet($projet->id),
        ];
    }

    /**
     * Page commune (/commune/{code_geographique}).
     */
    public function commune(string $code): array
    {
        // On liste les projets même quand l'association est marquée « anomalie » :
        // la carte les affiche (points rouges) et la page doit refléter ces données.
        $rows = Commune::query()
            ->with('projet:id,nom,nom_corrige,slug,statut,annee_debut,source', 'projet.verification:projet_id,etat')
            ->where('code_geographique', $code)
            ->orderBy('projet_id')
            ->get();

        if ($rows->isEmpty()) {
            abort(404);
        }

        $libelle = $this->firstNonEmpty($rows, 'libelle_geographique');
        // Code département : colonne `departement` si renseignée, sinon
        // préfixe du code INSEE (certaines sources laissent la colonne
        // vide — ex. Louviers 27375). Libellé : référentiel canonique
        // d'abord, libellé de la source en secours.
        $departementCode = $this->firstNonEmpty($rows, 'departement')
            ?? $this->departements->codeDepuisInsee($code);
        $departementLabel = $this->departements->label($departementCode)
            ?? $this->firstNonEmpty($rows, 'libelle_departement');
        $regionLabel = $rows->map(fn ($c) => $this->regionLabel($c->region))->filter()->first();

        $epcis = Commune::query()
            ->where('code_geographique', $code)
            ->whereNotNull('libelle_epci')
            ->distinct()
            ->orderBy('libelle_epci')
            ->limit(5)
            ->pluck('libelle_epci')
            ->all();

        $projets = $rows
            ->groupBy('projet_id')
            ->map(function (Collection $communes) {
                /** @var Commune $first */
                $first = $communes->first();
                $p = $first->projet;

                // Statut affiché : le verdict de vérification prime sur le
                // statut calculé, comme sur la carte.
                $statutAffiche = $p
                    ? ($this->status->statutDepuisVerification($p->verification?->etat) ?? $p->statut)
                    : null;

                return [
                    'projet_id' => $first->projet_id,
                    'nom' => $p ? $this->noms->projet($p->nom_affiche, $p->structure_porteuse) : null,
                    'slug' => $p?->slug,
                    'statut' => $statutAffiche,
                    'statut_label' => $p ? $this->statutLabel($statutAffiche) : null,
                    'annee_debut' => $p?->annee_debut,
                    'source_label' => $p ? $this->sourceLabel($p->source) : null,
                    'anomalie' => (bool) $communes->where('anomalie', true)->count(),
                ];
            })
            ->values()
            ->all();

        return [
            'code' => $code,
            'libelle' => $libelle,
            'departement' => ['code' => $departementCode ? mb_strtolower((string) $departementCode) : null, 'label' => $departementLabel],
            'region' => ['label' => $regionLabel, 'slug' => $regionLabel ? $this->regions->slug($regionLabel) : null],
            'epcis' => $epcis,
            'demographie' => $this->demographieCommune($rows),
            'n_projets' => count($projets),
            'projets' => $projets,
        ];
    }

    /**
     * Page département (/departement/{code}).
     */
    public function departement(string $code): array
    {
        $norm = mb_strtolower($code);
        $len = strlen($norm);
        // Certaines lignes n'ont pas de colonne `departement` (ex. datée 2025) :
        // on les rattrape via le préfixe du code INSEE (2 chiffres métropole/Corse,
        // 3 chiffres outre-mer), tout en gardant la colonne comme source de vérité.
        $rows = Commune::query()
            ->with('projet:id,nom,nom_corrige,slug,statut,annee_debut,source', 'projet.verification:projet_id,etat')
            ->where(fn ($q) => $q
                ->whereRaw('LOWER(SUBSTR(code_geographique, 1, ?)) = ?', [$len, $norm])
                ->orWhereRaw('LOWER(departement) = ?', [$norm]))
            ->get();

        if ($rows->isEmpty()) {
            abort(404);
        }

        $label = $this->departements->label($norm)
            ?? $this->firstNonEmpty($rows, 'libelle_departement');
        $regionLabels = $rows->map(fn ($c) => $this->regionLabel($c->region))->filter()->unique()->sort()->values();

        $communes = $rows
            ->filter(fn ($c) => $c->anomalie === false)
            ->groupBy('code_geographique')
            ->map(function (Collection $cs) {
                $first = $cs->first();

                return [
                    'code' => $first->code_geographique,
                    'libelle' => $first->libelle_geographique ?: $first->code_geographique,
                    'n' => $cs->pluck('projet_id')->unique()->count(),
                ];
            })
            ->values()
            ->all();

        $projets = $rows
            ->filter(fn ($c) => $c->anomalie === false)
            ->groupBy('projet_id')
            ->map(function (Collection $cs) {
                $first = $cs->first();
                $p = $first->projet;
                // Statut affiché : le verdict de vérification prime sur le
                // statut calculé, comme sur la carte.
                $statutAffiche = $p
                    ? ($this->status->statutDepuisVerification($p->verification?->etat) ?? $p->statut)
                    : null;

                return [
                    'projet_id' => $first->projet_id,
                    'nom' => $p ? $this->noms->projet($p->nom_affiche, $p->structure_porteuse) : null,
                    'slug' => $p?->slug,
                    'statut_label' => $p ? $this->statutLabel($statutAffiche) : null,
                    'statut' => $statutAffiche,
                    'annee_debut' => $p?->annee_debut,
                    'commune_principale' => $first->libelle_geographique,
                    'source_label' => $p ? $this->sourceLabel($p->source) : null,
                ];
            })
            ->values()
            ->all();

        // Les ABC d'une même commune principale se suivent, le plus récent
        // en premier : une commune qui refait un ABC (Vitré 2010 puis 2026)
        // se lit d'un coup d'œil — et un doublon suspect aussi.
        usort($projets, function ($a, $b) {
            return strcmp((string) $a['commune_principale'], (string) $b['commune_principale'])
                ?: (($b['annee_debut'] ?? 0) <=> ($a['annee_debut'] ?? 0));
        });

        return [
            'code' => $norm,
            'label' => $label ?: $norm,
            'regions' => $regionLabels->map(fn ($l) => ['label' => $l, 'slug' => $this->regions->slug($l)])->values()->all(),
            'n_communes' => count($communes),
            'n_projets' => count($projets),
            'communes' => $communes,
            'projets' => $projets,
        ];
    }

    /**
     * Page région (/region/{slug}).
     */
    public function region(string $slug): array
    {
        $label = $this->regions->resolveBySlug($slug);
        if (! $label) {
            abort(404);
        }

        $values = Commune::query()
            ->whereNotNull('region')
            ->distinct()
            ->pluck('region')
            ->filter(fn ($v) => $this->regionLabel($v) === $label)
            ->all();

        $rows = Commune::query()
            ->whereIn('region', $values)
            ->get();

        $departements = $rows
            ->filter(fn ($c) => $c->anomalie === false)
            ->groupBy(fn ($c) => $this->departementOf($c))
            ->map(function (Collection $cs) {
                $first = $cs->first();
                $dept = $this->departementOf($first);

                return [
                    'code' => $dept,
                    'label' => $this->departements->label($dept)
                        ?: $first->libelle_departement
                        ?: ($dept ?: '—'),
                    'n' => $cs->pluck('projet_id')->unique()->count(),
                ];
            })
            ->values()
            ->all();

        usort($departements, fn ($a, $b) => strcmp((string) $a['label'], (string) $b['label']));

        return [
            'label' => $label,
            'slug' => $slug,
            'n_departements' => count($departements),
            'n_projets' => $rows->where('anomalie', false)->pluck('projet_id')->unique()->count(),
            'n_communes' => $rows->where('anomalie', false)->pluck('code_geographique')->unique()->count(),
            'departements' => $departements,
        ];
    }

    /**
     * Article d'actualité publié.
     */
    public function actualite(Actualite $actualite): array
    {
        if ($actualite->statut !== 'publie'
            || ($actualite->date_publication && $actualite->date_publication->gt(now()))) {
            abort(404);
        }

        return [
            'id' => $actualite->id,
            'titre' => $actualite->titre,
            'slug' => $actualite->slug,
            // Le contenu est stocké en Markdown : le HTML rendu côté serveur
            // (HTML brut échappé par MarkdownService) est le seul exposé à
            // la page publique.
            'contenu_html' => $this->markdown->toHtml($actualite->contenu),
            'extrait' => $this->markdown->toText($actualite->contenu, 160),
            'date_publication' => $actualite->date_publication?->toDateString(),
            'auteur' => $actualite->auteur?->name,
        ];
    }

    private function firstNonEmpty(Collection $rows, string $field): ?string
    {
        foreach ($rows as $row) {
            if (! empty($row->{$field})) {
                return (string) $row->{$field};
            }
        }

        return null;
    }

    /**
     * Projets ABC voisins du périmètre : projets dont au moins une commune
     * géocodée (hors anomalie) est à moins de `abc.voisinage_km` km d'une
     * commune géocodée (hors anomalie) du projet courant, groupés par
     * projet (distance de la commune la plus proche), triés par distance.
     *
     * Pré-filtre bounding box en SQL puis distance haversine en PHP :
     * portable sur PostgreSQL sans PostGIS (hébergement mutualisé) comme
     * sur le SQLite des tests — la table `communes` est assez petite pour
     * qu'aucun index spatial ne soit nécessaire. Retourne null si aucune
     * commune du périmètre n'est géocodée.
     *
     * @param  Collection<int, Commune>  $communes
     * @return array<int, array{projet_id: string, nom: string|null, slug: string|null, commune: string, code: string, distance_km: float}>|null
     */
    private function projetsVoisins(Projet $projet, Collection $communes): ?array
    {
        $rayon = (float) config('abc.voisinage_km');

        $refs = $communes
            ->filter(fn (Commune $c) => ! $c->anomalie
                && $c->lat !== null && $c->lon !== null
                && ((float) $c->lat !== 0.0 || (float) $c->lon !== 0.0));

        if ($refs->isEmpty()) {
            return null;
        }

        // Degrés couverts par le rayon : ~111,32 km par degré de latitude ;
        // un degré de longitude se raccourcit avec cos(latitude).
        $latDelta = $rayon / 111.32;
        $cosLat = max(0.01, cos(deg2rad((float) $refs->max(fn (Commune $c) => abs((float) $c->lat)))));
        $lonDelta = $rayon / (111.32 * $cosLat);

        $candidats = Commune::query()
            ->where('projet_id', '!=', $projet->id)
            ->where('anomalie', false)
            ->whereNotNull('lat')
            ->whereNotNull('lon')
            ->whereBetween('lat', [(float) $refs->min('lat') - $latDelta, (float) $refs->max('lat') + $latDelta])
            ->whereBetween('lon', [(float) $refs->min('lon') - $lonDelta, (float) $refs->max('lon') + $lonDelta])
            ->get(['projet_id', 'code_geographique', 'libelle_geographique', 'lat', 'lon']);

        $voisins = [];
        foreach ($candidats as $c) {
            $distance = INF;
            foreach ($refs as $ref) {
                $distance = min($distance, $this->distanceKm((float) $ref->lat, (float) $ref->lon, (float) $c->lat, (float) $c->lon));
            }
            if ($distance > $rayon) {
                continue;
            }
            if (! isset($voisins[$c->projet_id]) || $distance < $voisins[$c->projet_id]['distance_km']) {
                $voisins[$c->projet_id] = [
                    'commune' => $c->libelle_geographique ?: $c->code_geographique,
                    'code' => $c->code_geographique,
                    'distance_km' => $distance,
                ];
            }
        }

        if ($voisins === []) {
            return [];
        }

        $projets = Projet::query()
            ->whereIn('id', array_keys($voisins))
            ->get(['id', 'nom', 'slug'])
            ->keyBy('id');

        $result = [];
        foreach ($voisins as $projetId => $voisin) {
            $projetVoisin = $projets->get($projetId);
            $result[] = [
                'projet_id' => $projetId,
                'nom' => $projetVoisin ? $this->noms->projet($projetVoisin->nom_affiche) : null,
                'slug' => $projetVoisin?->slug,
                'commune' => $voisin['commune'],
                'code' => $voisin['code'],
                'distance_km' => round($voisin['distance_km'], 1),
            ];
        }

        usort($result, fn (array $a, array $b) => $a['distance_km'] <=> $b['distance_km']);

        return $result;
    }

    /**
     * Distance orthodromique (km) entre deux points WGS84 (haversine).
     */
    private function distanceKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;

        return 6371.0 * 2 * asin(min(1.0, sqrt($a)));
    }

    /**
     * Code département normalisé d'une ligne commune : colonne `departement`
     * si renseignée, sinon dérivé du préfixe du code INSEE (`code_geographique`).
     */
    private function departementOf(Commune $c): ?string
    {
        if (! empty($c->departement)) {
            return mb_strtolower((string) $c->departement);
        }

        return $this->departements->codeDepuisInsee($c->code_geographique);
    }

    private function verdictLabel(string $etat): string
    {
        return [
            'confirme_termine' => '✓ Vérifié : Terminé',
            'confirme_en_cours' => '✓ Vérifié : En cours',
            'toujours_a_venir' => '✓ Vérifié : Va débuter',
            'confirme_date' => '✓ Vérifié : Date confirmée',
            'statut_inconnu' => '✓ Vérifié : statut inconnu',
            'introuvable' => '⚠ Vérifié : introuvable',
            'douteux' => '⚠ Vérifié : incertain',
        ][$etat] ?? 'À vérifier';
    }

    /**
     * Démographie du périmètre d'un projet (populations légales INSEE,
     * superficie IGN, dénormalisée sur les lignes communes par le géocodage).
     * Null quand
     * aucune commune du périmètre n'a de donnée (outre-mer, code inconnu).
     */
    private function demographiePerimetre(Collection $communes): ?array
    {
        $valables = $communes->filter(fn (Commune $c) => ! $c->anomalie);
        $avecPopulation = $valables->filter(fn (Commune $c) => $c->population !== null);

        if ($avecPopulation->isEmpty()) {
            return null;
        }

        $mono = $valables->count() === 1;
        /** @var Commune $unique */
        $unique = $valables->first();
        $surface = $mono ? $unique->surface_km2 : null;

        return [
            'population_totale' => (int) $avecPopulation->sum('population'),
            'communes_avec_donnees' => $avecPopulation->count(),
            'mono_commune' => $mono,
            'superficie_km2' => $surface,
            'densite' => ($surface !== null && $surface > 0)
                ? round($unique->population / $surface, 1)
                : null,
        ];
    }

    /**
     * Démographie d'une commune (populations légales INSEE, superficie IGN,
     * via geo.api.gouv.fr).
     * Les lignes communes portent toutes la même valeur par code : on prend
     * la première non nulle.
     */
    private function demographieCommune(Collection $rows): ?array
    {
        $population = $rows->pluck('population')->filter(fn ($v) => $v !== null)->first();
        $surface = $rows->pluck('surface_km2')->filter(fn ($v) => $v !== null)->first();

        if ($population === null) {
            return null;
        }

        return [
            'population' => (int) $population,
            'surface_km2' => $surface,
            'densite' => ($surface !== null && $surface > 0)
                ? round($population / $surface, 1)
                : null,
        ];
    }

    private function communeListing(Commune $c, bool $includeProjet): array
    {
        $region = $this->regionLabel($c->region);
        $dept = $this->departementOf($c);

        return [
            'code' => $c->code_geographique,
            'libelle' => $c->libelle_geographique ?: $c->code_geographique,
            'departement_code' => $dept,
            'departement_label' => $this->departements->label($dept) ?? $c->libelle_departement,
            'region_label' => $region,
            'region_slug' => $region ? $this->regions->slug($region) : null,
            'anomalie' => (bool) $c->anomalie,
            // Coordonnées pour la mini-carte de la fiche projet (null si le
            // géocodage n'a pas abouti).
            'lat' => $c->lat,
            'lon' => $c->lon,
        ];
    }
}

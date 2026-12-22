<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/**
 * Alias de requêtes (selectRaw) documentés pour l'analyse statique.
 *
 * @property int|null $n
 * @property int|null $nb_communes
 * @property string|null $departement
 * @property string|null $region
 * @property string|null $verif_etat alias du join verifications (ApiV1Service)
 * @property string|null $statut_affichage alias du statut affiché (StatsService)
 * @property string|null $nom_corrige surcharge d'affichage posée par un admin
 * @property string $nom_affiche nom_corrige ?? nom (accessor)
 */
class Projet extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'nom', 'nom_corrige', 'slug', 'structure_porteuse', 'type_de_structure_porteuse',
        'annee_debut', 'annee_fin', 'avancement_raw', 'statut',
        'potentiellement_termine', 'potentiellement_en_cours', 'estime_termine',
        'statut_maj_at', 'ami_ofb', 'source', 'url_page',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $projet) {
            if (empty($projet->slug)) {
                $projet->slug = static::makeUniqueSlug($projet->nom, $projet->id);
            }
        });
    }

    /**
     * Nom affiché : la correction humaine (`nom_corrige`, posée par un admin)
     * prime sur le nom brut de la source. Le collect ne écrivant jamais
     * `nom_corrige`, la correction survit aux upserts.
     */
    protected function nomAffiche(): Attribute
    {
        return Attribute::get(fn () => $this->nom_corrige ?? $this->nom);
    }

    public static function makeUniqueSlug(?string $nom, ?string $ignoreId = null): string
    {
        $base = $nom ? Str::slug($nom) : '';
        if ($base === '' || $base === '/') {
            $base = 'abc';
        }

        $slug = $base;
        $n = 2;
        // M29 : les alias historiques (project_aliases.alias_slug) réservent
        // aussi leur slug — sans ce contrôle, renommer un projet B « Foo »
        // alors que « foo » est l'alias du projet A donnait à B le slug
        // « foo » et /abc/foo affichait B au lieu de rediriger vers A
        // (détournement d'URL). Les alias DU projet courant (ignoreId) ne
        // bloquent pas : un projet peut reprendre son propre slug historique.
        while (static::query()->where('slug', $slug)->where('id', '!=', $ignoreId)->exists()
            || ProjectAlias::query()->where('alias_slug', $slug)
                ->when($ignoreId !== null, fn ($q) => $q->where('project_id', '!=', $ignoreId))
                ->exists()
        ) {
            $slug = $base.'-'.$n++;
        }

        return $slug;
    }

    protected function casts(): array
    {
        return [
            'annee_debut' => 'integer',
            'annee_fin' => 'integer',
            'potentiellement_termine' => 'boolean',
            'potentiellement_en_cours' => 'boolean',
            'estime_termine' => 'boolean',
            'ami_ofb' => 'boolean',
            'statut_maj_at' => 'datetime',
        ];
    }

    /** @return HasMany<Commune, $this> */
    public function communes(): HasMany
    {
        return $this->hasMany(Commune::class, 'projet_id', 'id');
    }

    /** @return HasMany<Snapshot, $this> */
    public function snapshots(): HasMany
    {
        return $this->hasMany(Snapshot::class, 'projet_id', 'id');
    }

    /** @return HasOne<Enrichissement, $this> */
    public function enrichissement(): HasOne
    {
        return $this->hasOne(Enrichissement::class, 'projet_id', 'id');
    }

    /** @return HasOne<Verification, $this> */
    public function verification(): HasOne
    {
        return $this->hasOne(Verification::class, 'projet_id', 'id');
    }

    /** @return HasMany<Contribution, $this> */
    public function contributions(): HasMany
    {
        return $this->hasMany(Contribution::class, 'projet_id', 'id');
    }
}

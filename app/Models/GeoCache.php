<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $code_geographique
 * @property float|null $lon
 * @property float|null $lat
 * @property string|null $name
 * @property int|null $population
 * @property float|null $surface_km2
 * @property array{type: string, coordinates: mixed}|null $contour
 */
class GeoCache extends Model
{
    protected $table = 'geo_cache';

    protected $primaryKey = 'code_geographique';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['code_geographique', 'lon', 'lat', 'name', 'population', 'surface_km2', 'contour'];

    protected function casts(): array
    {
        return [
            'lon' => 'float',
            'lat' => 'float',
            'population' => 'integer',
            'surface_km2' => 'float',
            'contour' => 'array',
        ];
    }
}

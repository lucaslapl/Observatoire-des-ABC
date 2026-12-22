<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Révision d'une source réellement ingérée au dernier collect réussi (M36).
 * Clé primaire = clé affichée de config('abc.source_dates').
 */
class SourceRevision extends Model
{
    public $timestamps = false;

    protected $primaryKey = 'cle';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['cle', 'url', 'date_resource', 'ingere_le'];

    protected $casts = [
        'ingere_le' => 'datetime',
    ];
}

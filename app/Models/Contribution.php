<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Agrégats selectRaw (ApiV1Service) : documentés pour l'analyse statique.
 *
 * @property int|null $n
 * @property string|null $derniere
 * @property array<int, string>|null $raisons_refus_json
 */
class Contribution extends Model
{
    protected $fillable = [
        'projet_id', 'user_id', 'type', 'payload_json', 'commentaire', 'ip', 'ip_hash',
        'user_agent', 'statut', 'licence_acceptee', 'traite_par', 'traite_le', 'note_admin',
        'tracking_token', 'reference', 'raisons_refus_json',
    ];

    protected function casts(): array
    {
        return [
            'payload_json' => 'array',
            'licence_acceptee' => 'boolean',
            'raisons_refus_json' => 'array',
            'traite_le' => 'datetime',
        ];
    }

    /** @return BelongsTo<Projet, $this> */
    public function projet(): BelongsTo
    {
        return $this->belongsTo(Projet::class, 'projet_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

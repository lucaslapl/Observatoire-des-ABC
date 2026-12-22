<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Enrichissement éditorial d'un projet (description + documents).
 *
 * @property string $projet_id
 * @property string|null $description
 * @property array<int, mixed>|null $documents_json (cast « array »)
 */
class Enrichissement extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    // La clé primaire de la table est « projet_id » (pas de colonne « id ») :
    // sans cette déclaration, les update()/delete() du modèle ciblaient
    // « where id is null » et ne modifiaient silencieusement AUCUNE ligne
    // (la concaténation de description à la fusion était déjà cassée ainsi).
    protected $primaryKey = 'projet_id';

    protected $fillable = ['projet_id', 'description', 'documents_json'];

    protected function casts(): array
    {
        return [
            'documents_json' => 'array',
        ];
    }
}

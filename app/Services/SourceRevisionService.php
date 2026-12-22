<?php

namespace App\Services;

use App\Models\SourceRevision;

/**
 * M36 — fraîcheur réelle des sources.
 *
 * config('abc.source_dates') contient des dates PINNÉES (celles du jour où
 * les URLs ont été copiées). Or le collect suit les dernières révisions via
 * DataGouvResolver : après chaque ingestion réussie, la date `last_modified`
 * de la ressource réellement lue est persistée dans `source_revisions` et
 * remplace la date pinnée dans /api/meta (repli = date pinnée).
 */
class SourceRevisionService
{
    /**
     * Persiste la révision réellement ingérée pour une clé de résolution
     * (clé de config('abc.source_resolution'), mappée vers la clé affichée
     * via config('abc.source_date_keys')).
     *
     * Sans objet si la résolution a replié sur l'URL pinnée (resolue=false) :
     * on conserve la dernière révision connue plutôt que d'enregistrer une
     * fraîcheur inconnue. La date n'est écrasée que si elle est connue.
     *
     * @param  array{url?: string, date?: ?string, resolue?: bool}  $resolution
     */
    public function enregistrer(string $cleResolution, array $resolution): void
    {
        $cle = config("abc.source_date_keys.{$cleResolution}");
        if (! is_string($cle) || $cle === '' || ! ($resolution['resolue'] ?? false)) {
            return;
        }

        $revision = SourceRevision::find($cle) ?? new SourceRevision(['cle' => $cle]);
        if (! empty($resolution['url'])) {
            $revision->url = $resolution['url'];
        }
        if (! empty($resolution['date'])) {
            $revision->date_resource = $resolution['date'];
        }
        $revision->ingere_le = now();
        $revision->save();
    }

    /**
     * Dates affichées dans /api/meta : date persistée (révision réellement
     * ingérée) si disponible, sinon date pinnée de config. La structure de
     * sortie reste strictement identique (parité API).
     */
    public function dates(): array
    {
        $dates = config('abc.source_dates', []);

        foreach (SourceRevision::query()->get(['cle', 'date_resource']) as $r) {
            if (! empty($r->date_resource) && array_key_exists($r->cle, $dates)) {
                $dates[$r->cle] = $r->date_resource;
            }
        }

        return $dates;
    }
}

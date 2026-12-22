<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Résolution de la dernière version d'une ressource data.gouv.
 *
 * Les URLs pinnées dans config('abc.sources') datent du jour où elles ont été
 * copiées : quand l'OFB ou le MTEC republient un CSV, l'URL pinnée reste sur
 * l'ancienne révision. On interroge l'API data.gouv pour retrouver la
 * ressource actuelle, avec repli sur l'URL pinnée en cas d'échec (chaque
 * repli est journalisé : une source qui suivrait indéfiniment une vieille
 * révision doit être visible).
 */
class DataGouvResolver
{
    private const API = 'https://www.data.gouv.fr/api/1/datasets/';

    /**
     * URL de téléchargement pour une clé de config('abc.sources').
     * Retourne toujours une URL utilisable : l'URL pinnée en dernier recours.
     */
    public function resolve(string $key): string
    {
        return $this->resoudreAvecRevision($key)['url'];
    }

    /**
     * Résolution accompagnée des métadonnées de la révision retenue (M36) :
     * la date `last_modified` de la ressource réellement choisie est exposée
     * pour être persistée après ingestion (fraîcheur affichée dans /api/meta,
     * qui ne doit plus rester figée sur la date pinnée).
     *
     * `resolue` vaut false quand l'URL pinnée est utilisée (repli ou
     * résolution désactivée) : dans ce cas la date est inconnue et ne doit
     * pas écraser la dernière révision connue.
     *
     * @return array{url: string, date: ?string, resolue: bool}
     */
    public function resoudreAvecRevision(string $key): array
    {
        $pinned = (string) config("abc.sources.{$key}");
        $repli = ['url' => $pinned, 'date' => null, 'resolue' => false];

        if (! config('abc.auto_resolve_sources')) {
            return $repli;
        }

        $spec = config("abc.source_resolution.{$key}");
        if (! is_array($spec) || empty($spec['dataset']) || empty($spec['match'])) {
            return $repli;
        }

        try {
            $response = Http::timeout(15)
                ->acceptJson()
                ->withHeaders(['User-Agent' => config('abc.user_agent')])
                ->get(self::API.$spec['dataset'].'/');

            if (! $response->successful()) {
                $this->repli($key, "API data.gouv HTTP {$response->status()}", $pinned);

                return $repli;
            }

            $resources = collect($response->json('resources') ?? [])
                ->filter(fn ($r) => ($r['format'] ?? '') === 'csv')
                ->filter(fn ($r) => str_contains(mb_strtolower((string) $r['url']), mb_strtolower((string) $spec['match'])))
                ->sortByDesc(fn ($r) => $r['last_modified'] ?? $r['created_at'] ?? '')
                ->values();

            if ($resources->isEmpty()) {
                $this->repli($key, 'aucune ressource CSV ne correspond au motif', $pinned);

                return $repli;
            }

            $resource = $resources->first();

            return [
                'url' => (string) ($resource['url'] ?? $pinned),
                'date' => $this->normaliserDate($resource['last_modified'] ?? $resource['created_at'] ?? null),
                'resolue' => true,
            ];
        } catch (\Throwable $e) {
            $this->repli($key, $e->getMessage(), $pinned);

            return $repli;
        }
    }

    /**
     * Date ISO data.gouv (« 2026-07-09 » ou « 2026-07-09T08:12:07+02:00 »)
     * normalisée en « Y-m-d » — extraction du préfixe daté pour ne dépendre
     * d'aucun fuseau horaire.
     */
    private function normaliserDate(mixed $valeur): ?string
    {
        if (! is_string($valeur) || trim($valeur) === '') {
            return null;
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $valeur, $m) === 1) {
            return $m[1];
        }
        $ts = strtotime($valeur);

        return $ts === false ? null : gmdate('Y-m-d', $ts);
    }

    /**
     * Journalise un repli sur l'URL pinnée (révision potentiellement
     * obsolète) : jamais silencieux.
     */
    private function repli(string $key, string $raison, string $pinned): void
    {
        Log::warning("Résolution data.gouv a échoué pour « {$key} » ({$raison}) : repli sur l'URL pinnée (révision possiblement obsolète) {$pinned}");
    }
}

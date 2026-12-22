<?php

namespace App\Services;

use App\Models\Projet;
use App\Models\Snapshot;
use App\Support\ApiCache;

/**
 * Recalcul des statuts agrégés et des flags (port exact de
 * `recomputeStatuses` dans src/collect.ts).
 */
class StatusRecomputeService
{
    public function recomputeStatuses(): array
    {
        $year = (int) date('Y');
        $anneeMin = (int) config('abc.annee_min');
        $dureeEstimeTermine = (int) config('abc.duree_estime_termine_ans');
        $dureeAbc = (int) config('abc.duree_abc_ans');

        $all = Projet::query()
            ->select(['id', 'statut', 'statut_maj_at', 'source', 'annee_debut',
                'potentiellement_termine', 'potentiellement_en_cours', 'estime_termine'])
            ->get();

        $snapAvancements = Snapshot::all()
            ->groupBy('projet_id')
            ->map(fn ($group) => $group->pluck('avancement')->filter()->values()->all())
            ->all();

        $changed = 0;
        $ptCount = 0;
        $pecCount = 0;
        $estimeCount = 0;
        $stale = 0;

        foreach ($all as $p) {
            $hist = $snapAvancements[$p->id] ?? [];
            $s = $p->statut;
            if (in_array('Fini', $hist, true)) {
                $s = 'termine';
            } elseif ($p->source === 'fondsvert-p113-2025') {
                $s = 'a_venir';
            }

            $anneeOk = $p->annee_debut !== null && $p->annee_debut >= $anneeMin;

            $pt = $s === 'en_cours' && $anneeOk && $p->annee_debut <= $year - $dureeAbc ? 1 : 0;
            if ($pt) {
                $ptCount++;
            }

            $pec = $s === 'a_venir' && $p->source !== 'wayback' && $anneeOk && $p->annee_debut <= $year - 2 ? 1 : 0;
            if ($pec) {
                $pecCount++;
            }

            $officiellementInconnu = $s === 'inconnu' || ($s === 'termine' && (bool) $p->estime_termine);
            $estime = $officiellementInconnu && $anneeOk && $p->annee_debut <= $year - $dureeEstimeTermine ? 1 : 0;
            if ($estime) {
                $s = 'termine';
                $estimeCount++;
            }

            if ($p->source === 'wayback') {
                $stale++;
            }

            $statutChange = $s !== $p->statut;
            if (
                $statutChange
                || $pt !== (int) $p->potentiellement_termine
                || $pec !== (int) $p->potentiellement_en_cours
                || $estime !== (int) $p->estime_termine
            ) {
                $p->statut = $s;
                $p->potentiellement_termine = (bool) $pt;
                $p->potentiellement_en_cours = (bool) $pec;
                $p->estime_termine = (bool) $estime;
                // M44 : statut_maj_at suit le changement de statut — le
                // sitemap s'en sert pour <lastmod> (avant, un statut changé
                // en 2026 gardait indéfiniment le lastmod de 2022 des
                // projets hérités).
                if ($statutChange) {
                    $p->statut_maj_at = now();
                }
                $p->save();
                $changed++;
            }
        }

        // Recalcul terminé : le cache applicatif de l'API v1 est invalide
        // (les écritures massives ne déclenchent pas les observateurs).
        ApiCache::invalidate();

        return [
            'changed' => $changed,
            'ptCount' => $ptCount,
            'pecCount' => $pecCount,
            'estimeCount' => $estimeCount,
            'stale' => $stale,
        ];
    }
}

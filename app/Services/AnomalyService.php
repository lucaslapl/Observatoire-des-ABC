<?php

namespace App\Services;

use App\Models\Commune;
use App\Support\MassUpdate;

/**
 * Détection des communes incohérentes (anomalies). Port exact de
 * src/anomalies.ts : haversine, centroïde médian robuste aux outliers,
 * double passe, seuil 100 km, distance arrondie à 0.1 km.
 *
 * M37a : la sentinelle lon=0/lat=0 (code inconnu de l'API géographique,
 * cf. GeocodeService) n'est JAMAIS un point géographique — elle est exclue
 * des calculs (centroïde, distances, garde-fou de périmètre) comme le font
 * déjà GeoJsonService et StatsService.
 *
 * M42 : les écritures sont groupées (MassUpdate) au lieu d'un UPDATE par
 * commune.
 */
class AnomalyService
{
    public function haversineKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $R = 6371;
        $t = fn (float $x): float => ($x * M_PI) / 180;
        $a = sin($t($lat2 - $lat1) / 2) ** 2
            + cos($t($lat1)) * cos($t($lat2)) * sin($t($lon2 - $lon1) / 2) ** 2;

        return 2 * $R * asin(sqrt($a));
    }

    /**
     * Garde-fou des contributions de périmètre : distance d'un point au
     * centroïde médian du périmètre existant d'un projet (communes géocodées
     * hors anomalies). Retourne la distance (km, arrondie au dixième) si elle
     * dépasse le seuil d'anomalie du collect, null si le point est cohérent
     * — ou s'il n'y a pas de référence (périmètre non géocodé, projet au
     * territoire explicitement étendu dans anomalie_exceptions).
     */
    public function distanceHorsPerimetre(string $projetId, float $lat, float $lon): ?float
    {
        // Projet dont le grand territoire est réel (config métier) : la
        // distance n'est pas un signal d'erreur, garde-fou désactivé.
        if (array_key_exists($projetId, (array) config('abc.anomalie_exceptions', []))) {
            return null;
        }

        $cs = Commune::query()
            ->select(['lon', 'lat'])
            ->where('projet_id', $projetId)
            ->whereNotNull('lon')
            ->whereNotNull('lat')
            ->where('anomalie', false)
            // M37a : sentinelle (0,0) exclue du centroïde de référence.
            ->where(fn ($q) => $q->where('lon', '!=', 0)->orWhere('lat', '!=', 0))
            ->get();
        if ($cs->isEmpty()) {
            return null;
        }

        $clat = $this->median($cs->pluck('lat')->map(fn ($v) => (float) $v)->all());
        $clon = $this->median($cs->pluck('lon')->map(fn ($v) => (float) $v)->all());
        $d = $this->haversineKm($lat, $lon, $clat, $clon);

        return $d > (float) config('abc.anomalie_km') ? round($d * 10) / 10 : null;
    }

    /**
     * Cohérence géographique d'une liste de points (proposition d'ABC sans
     * projet existant) : distances des points au centroïde médian de
     * l'ensemble, au-delà du seuil d'anomalie du collect.
     *
     * @param  array<int, array{lat: float, lon: float}>  $points
     * @return array<int, float> index du point => distance km (arrondie au dixième)
     */
    public function outliersParmiPoints(array $points): array
    {
        $points = array_values(array_filter(
            $points,
            fn ($p) => ! ((float) $p['lat'] === 0.0 && (float) $p['lon'] === 0.0),
        ));
        if (count($points) < 2) {
            return [];
        }

        $seuil = (float) config('abc.anomalie_km');
        $clat = $this->median(array_map(fn ($p) => (float) $p['lat'], $points));
        $clon = $this->median(array_map(fn ($p) => (float) $p['lon'], $points));

        $outliers = [];
        foreach ($points as $i => $p) {
            $d = $this->haversineKm((float) $p['lat'], (float) $p['lon'], $clat, $clon);
            if ($d > $seuil) {
                $outliers[$i] = round($d * 10) / 10;
            }
        }

        return $outliers;
    }

    private function median(array $vals): float
    {
        sort($vals);
        $m = intdiv(count($vals), 2);

        return count($vals) % 2 ? $vals[$m] : ($vals[$m - 1] + $vals[$m]) / 2;
    }

    /**
     * Recalcule `anomalie` et `distance_centre_km` pour toutes les communes.
     *
     * @return int nombre d'anomalies détectées
     */
    public function computeAnomalies(): int
    {
        // Réinitialisation globale AVANT recalcul : une anomalie corrigée,
        // un groupe redevenu mono-commune ou une commune sans coordonnées ne
        // doivent pas rester flaguées indéfiniment. Indispensable depuis que
        // la synchronisation des communes se fait par upsert (ProjetRepository
        // ::syncCommunes) : l'ancien delete + insert du collect réinitialisait
        // ces flags implicitement.
        Commune::query()->update(['anomalie' => false, 'distance_centre_km' => null]);

        $rows = Commune::query()
            ->select(['projet_id', 'code_geographique', 'lon', 'lat'])
            ->whereNotNull('lon')
            ->whereNotNull('lat')
            // M37a : la sentinelle (0,0) n'est pas un point — l'inclure
            // fausserait le centroïde médian et flaguerait des communes
            // saines à plus de 100 km. Ces lignes gardent les valeurs de la
            // réinitialisation globale (anomalie=false, distance=null).
            ->where(fn ($q) => $q->where('lon', '!=', 0)->orWhere('lat', '!=', 0))
            ->get();

        $groupes = $rows->groupBy('projet_id');
        $anomalies = 0;
        $seuil = (float) config('abc.anomalie_km');
        $exceptions = collect(config('abc.anomalie_exceptions', []))->map(fn ($codes) => array_flip($codes));
        $ecritures = [];

        foreach ($groupes as $pid => $cs) {
            if ($cs->count() < 2) {
                continue;
            }

            // Communes explicitement épargnées pour ce projet (config métier,
            // grands territoires réels) : elles sortent complètement de la
            // détection — ni flaguées, ni prises en compte dans le centroïde,
            // pour ne pas fausser le verdict des autres communes.
            $exemptes = $exceptions[$pid] ?? [];
            $detectees = $cs->reject(fn ($c) => isset($exemptes[$c->code_geographique]))->values();

            if ($detectees->count() < 2) {
                // Quasi tout est exempté : pas assez de points pour détecter.
                foreach ($cs as $c) {
                    $ecritures[] = [
                        'projet_id' => $c->projet_id,
                        'code_geographique' => $c->code_geographique,
                        'anomalie' => false,
                        'distance_centre_km' => 0.0,
                    ];
                }

                continue;
            }

            // Centroïde médian (robuste aux outliers).
            $clat = $this->median($detectees->pluck('lat')->map(fn ($v) => (float) $v)->all());
            $clon = $this->median($detectees->pluck('lon')->map(fn ($v) => (float) $v)->all());

            $flagged = [];
            for ($pass = 0; $pass < 2; $pass++) {
                $outliers = $detectees->filter(
                    fn ($c) => ! isset($flagged[$c->code_geographique])
                        && $this->haversineKm((float) $c->lat, (float) $c->lon, $clat, $clon) > $seuil,
                );
                if ($outliers->count() === 0) {
                    break;
                }
                foreach ($outliers as $o) {
                    $flagged[$o->code_geographique] = true;
                }
                $ok = $detectees->filter(fn ($c) => ! isset($flagged[$c->code_geographique]));
                if ($ok->count() > 0) {
                    $clat = $ok->avg('lat');
                    $clon = $ok->avg('lon');
                }
            }

            $ok = $detectees->filter(fn ($c) => ! isset($flagged[$c->code_geographique]));
            if ($ok->count() > 0) {
                $clat = $ok->avg('lat');
                $clon = $ok->avg('lon');
            }

            foreach ($cs as $c) {
                $d = $this->haversineKm((float) $c->lat, (float) $c->lon, $clat, $clon);
                $isAnomalie = isset($flagged[$c->code_geographique]);
                $ecritures[] = [
                    'projet_id' => $c->projet_id,
                    'code_geographique' => $c->code_geographique,
                    'anomalie' => $isAnomalie,
                    'distance_centre_km' => round($d * 10) / 10,
                ];
                if ($isAnomalie) {
                    $anomalies++;
                }
            }
        }

        // M42 : une écriture groupée (paquets bornés) au lieu d'un UPDATE
        // par commune — des dizaines de milliers de lignes en quelques
        // requêtes. Les types servent à la branche PostgreSQL de MassUpdate.
        MassUpdate::executer(
            'communes',
            ['projet_id', 'code_geographique'],
            ['anomalie', 'distance_centre_km'],
            $ecritures,
            [
                'projet_id' => 'text',
                'code_geographique' => 'text',
                'anomalie' => 'boolean',
                'distance_centre_km' => 'double precision',
            ],
        );

        return $anomalies;
    }
}

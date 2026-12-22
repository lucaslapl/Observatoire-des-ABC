<?php

namespace Tests\Unit;

use App\Models\Commune;
use App\Models\Projet;
use App\Services\AnomalyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AnomalyServiceTest extends TestCase
{
    use RefreshDatabase;

    private AnomalyService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new AnomalyService;
    }

    public function test_haversine_known_distance(): void
    {
        // Paris (48.8566, 2.3522) → Lyon (45.7640, 4.8357) ≈ 392 km.
        $d = $this->service->haversineKm(48.8566, 2.3522, 45.7640, 4.8357);
        $this->assertGreaterThan(390, $d);
        $this->assertLessThan(395, $d);
    }

    public function test_haversine_zero_distance(): void
    {
        $this->assertEqualsWithDelta(0.0, $this->service->haversineKm(48.0, 2.0, 48.0, 2.0), 0.001);
    }

    public function test_compute_anomalies_detects_outlier_commune(): void
    {
        $projet = Projet::create([
            'id' => 'abc-test',
            'nom' => 'ABC Test',
            'structure_porteuse' => 'Ville Test',
            'annee_debut' => 2020,
            'statut' => 'en_cours',
            'source' => 'datagouv',
        ]);

        // Deux communes proches (centre de la France) + une à ~550 km.
        Commune::insert([
            ['projet_id' => 'abc-test', 'code_geographique' => '10000', 'libelle_geographique' => 'A', 'lon' => 2.35, 'lat' => 48.85, 'created_at' => now(), 'updated_at' => now()],
            ['projet_id' => 'abc-test', 'code_geographique' => '20000', 'libelle_geographique' => 'B', 'lon' => 2.40, 'lat' => 48.80, 'created_at' => now(), 'updated_at' => now()],
            ['projet_id' => 'abc-test', 'code_geographique' => '30000', 'libelle_geographique' => 'C', 'lon' => -4.50, 'lat' => 48.40, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $n = $this->service->computeAnomalies();
        $this->assertSame(1, $n);

        $flagged = Commune::where('code_geographique', '30000')->first();
        $this->assertTrue((bool) $flagged->anomalie);
        $this->assertGreaterThan(100, $flagged->distance_centre_km);

        $ok = Commune::where('code_geographique', '10000')->first();
        $this->assertFalse((bool) $ok->anomalie);
        $this->assertNotNull($ok->distance_centre_km);
    }

    public function test_compute_anomalies_respecte_les_exceptions_configurees(): void
    {
        config(['abc.anomalie_exceptions' => ['abc-test-epidor' => ['30000']]]);

        $projet = Projet::create([
            'id' => 'abc-test-epidor',
            'nom' => 'ABC Test Epidor',
            'statut' => 'en_cours',
            'source' => 'datagouv',
        ]);

        // Même géométrie que test_compute_anomalies_detects_outlier_commune :
        // la commune éloignée est exemptée par la config (grand territoire réel).
        Commune::insert([
            ['projet_id' => 'abc-test-epidor', 'code_geographique' => '10000', 'libelle_geographique' => 'A', 'lon' => 2.35, 'lat' => 48.85, 'created_at' => now(), 'updated_at' => now()],
            ['projet_id' => 'abc-test-epidor', 'code_geographique' => '20000', 'libelle_geographique' => 'B', 'lon' => 2.40, 'lat' => 48.80, 'created_at' => now(), 'updated_at' => now()],
            ['projet_id' => 'abc-test-epidor', 'code_geographique' => '30000', 'libelle_geographique' => 'C', 'lon' => -4.50, 'lat' => 48.40, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $n = $this->service->computeAnomalies();
        $this->assertSame(0, $n);

        $exemptee = Commune::where('code_geographique', '30000')->first();
        $this->assertFalse((bool) $exemptee->anomalie);
        $this->assertGreaterThan(100, $exemptee->distance_centre_km);

        // Une autre commune éloignée non exemptée du même projet reste détectée.
        Commune::insert([
            ['projet_id' => 'abc-test-epidor', 'code_geographique' => '40000', 'libelle_geographique' => 'D', 'lon' => -4.60, 'lat' => 48.50, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->assertSame(1, $this->service->computeAnomalies());
        $this->assertTrue((bool) Commune::where('code_geographique', '40000')->first()->anomalie);
        $this->assertFalse((bool) Commune::where('code_geographique', '30000')->first()->anomalie);
    }

    public function test_distance_rounded_to_0_1_km(): void
    {
        $projet = Projet::create([
            'id' => 'abc-test2',
            'nom' => 'ABC Test2',
            'statut' => 'en_cours',
            'source' => 'datagouv',
        ]);
        Commune::insert([
            ['projet_id' => 'abc-test2', 'code_geographique' => '10000', 'libelle_geographique' => 'A', 'lon' => 2.35, 'lat' => 48.85, 'created_at' => now(), 'updated_at' => now()],
            ['projet_id' => 'abc-test2', 'code_geographique' => '20000', 'libelle_geographique' => 'B', 'lon' => 2.40, 'lat' => 48.80, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->service->computeAnomalies();
        $a = Commune::where('code_geographique', '10000')->first();

        $this->assertSame(round((float) $a->distance_centre_km * 10) / 10, (float) $a->distance_centre_km);
    }

    public function test_m37a_la_sentinelle_zero_zero_n_est_pas_un_point(): void
    {
        Projet::create([
            'id' => 'abc-sentinel',
            'nom' => 'ABC Sentinel',
            'statut' => 'en_cours',
            'source' => 'datagouv',
        ]);

        // Deux communes saines proches + DEUX sentinelles (0,0) — codes
        // inconnus de l'API géographique. Avant M37a, les sentinelles
        // tiraient le centroïde médian vers (0,0) et les communes saines
        // étaient flaguées à ~2700 km.
        Commune::insert([
            ['projet_id' => 'abc-sentinel', 'code_geographique' => '10000', 'libelle_geographique' => 'A', 'lon' => 2.35, 'lat' => 48.85, 'created_at' => now(), 'updated_at' => now()],
            ['projet_id' => 'abc-sentinel', 'code_geographique' => '20000', 'libelle_geographique' => 'B', 'lon' => 2.40, 'lat' => 48.80, 'created_at' => now(), 'updated_at' => now()],
            ['projet_id' => 'abc-sentinel', 'code_geographique' => '99991', 'libelle_geographique' => 'Inconnue 1', 'lon' => 0, 'lat' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['projet_id' => 'abc-sentinel', 'code_geographique' => '99992', 'libelle_geographique' => 'Inconnue 2', 'lon' => 0, 'lat' => 0, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $n = $this->service->computeAnomalies();

        $this->assertSame(0, $n);
        foreach (['10000', '20000'] as $code) {
            $c = Commune::where('code_geographique', $code)->first();
            $this->assertFalse((bool) $c->anomalie);
            $this->assertNotNull($c->distance_centre_km);
            $this->assertLessThan(100, (float) $c->distance_centre_km);
        }
        foreach (['99991', '99992'] as $code) {
            $c = Commune::where('code_geographique', $code)->first();
            // Exclues du calcul : elles gardent les valeurs de la
            // réinitialisation globale.
            $this->assertFalse((bool) $c->anomalie);
            $this->assertNull($c->distance_centre_km);
        }
    }

    public function test_m37a_distance_hors_perimetre_ignore_la_sentinelle(): void
    {
        Projet::create([
            'id' => 'abc-perim-sentinel',
            'nom' => 'ABC Périmètre Sentinel',
            'statut' => 'en_cours',
            'source' => 'datagouv',
        ]);
        Commune::insert([
            ['projet_id' => 'abc-perim-sentinel', 'code_geographique' => '10000', 'libelle_geographique' => 'A', 'lon' => 2.35, 'lat' => 48.85, 'created_at' => now(), 'updated_at' => now()],
            ['projet_id' => 'abc-perim-sentinel', 'code_geographique' => '99999', 'libelle_geographique' => 'Inconnue', 'lon' => 0, 'lat' => 0, 'created_at' => now(), 'updated_at' => now()],
        ]);

        // Point proche de la seule vraie référence : cohérent. Avant M37a,
        // la sentinelle tirait le centroïde médian vers (0,0) et ce point
        // était déclaré à ~2700 km (faux positif bloquant une contribution).
        $this->assertNull($this->service->distanceHorsPerimetre('abc-perim-sentinel', 48.86, 2.36));

        // Le garde-fou fonctionne toujours pour un point réellement éloigné.
        $d = $this->service->distanceHorsPerimetre('abc-perim-sentinel', 45.76, 4.83);
        $this->assertNotNull($d);
        $this->assertGreaterThan(100, $d);
    }

    public function test_m42_recalcul_de_masse_sans_n_plus_un(): void
    {
        // 5 projets × 50 communes proches de Paris (aucune anomalie).
        for ($p = 1; $p <= 5; $p++) {
            $pid = "abc-mass-{$p}";
            Projet::create(['id' => $pid, 'nom' => "ABC Mass {$p}", 'statut' => 'en_cours', 'source' => 'datagouv']);
            $rows = [];
            for ($i = 1; $i <= 50; $i++) {
                $rows[] = [
                    'projet_id' => $pid,
                    'code_geographique' => sprintf('%05d', $p * 1000 + $i),
                    'libelle_geographique' => "C{$i}",
                    'lon' => 2.30 + ($i % 10) * 0.01,
                    'lat' => 48.80 + ($i % 10) * 0.01,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
            Commune::insert($rows);
        }

        DB::enableQueryLog();
        $n = $this->service->computeAnomalies();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(0, $n);

        $updates = array_filter($queries, fn ($q) => preg_match('/^update "?communes"?/i', $q['query']) === 1);
        // 1 réinitialisation globale + 3 paquets de 100 pour 250 lignes
        // (au lieu de 251 UPDATE unitaires avant M42).
        $this->assertLessThanOrEqual(4, count($updates));

        // Les distances ont bien été écrites pour toutes les communes.
        $this->assertSame(250, Commune::whereNotNull('distance_centre_km')->count());
    }
}

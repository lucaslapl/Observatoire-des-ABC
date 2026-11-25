<?php

namespace Tests\Unit;

use App\Support\LocalTime;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LocalTimeTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function fournisseursHeures(): array
    {
        return [
            // Hiver (UTC+1) : 10:00 UTC → 11:00 Paris.
            'hiver' => ['2026-01-15 10:00:00', '2026-01-15 11:00:00'],
            // Été (UTC+2) : 10:00 UTC → 12:00 Paris.
            'ete' => ['2026-07-01 10:00:00', '2026-07-01 12:00:00'],
            // Changement de jour : 23:30 UTC → 00:30 le lendemain en hiver.
            'lendemain' => ['2026-01-15 23:30:00', '2026-01-16 00:30:00'],
        ];
    }

    #[DataProvider('fournisseursHeures')]
    public function test_heure_convertit_utc_en_paris(string $utc, string $attendu): void
    {
        $this->assertSame($attendu, LocalTime::heure($utc));
        $this->assertSame($attendu, LocalTime::heure(Carbon::parse($utc)));
    }

    public function test_heure_accepte_null_et_chaine_vide(): void
    {
        $this->assertNull(LocalTime::heure(null));
        $this->assertNull(LocalTime::heure(''));
    }

    public function test_heure_ne_mute_pas_l_instance_d_origine(): void
    {
        $dt = Carbon::parse('2026-01-15 10:00:00', 'UTC');

        LocalTime::heure($dt);

        $this->assertSame('2026-01-15 10:00:00', $dt->toDateTimeString());
        $this->assertSame('UTC', $dt->getTimezone()->getName());
    }
}

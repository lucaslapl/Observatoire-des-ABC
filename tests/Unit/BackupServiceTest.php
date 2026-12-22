<?php

namespace Tests\Unit;

use App\Services\BackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BackupServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_rotation_keeps_last_n_dumps(): void
    {
        $dir = sys_get_temp_dir().'/abc-rotate-test-'.uniqid();
        mkdir($dir);

        try {
            for ($i = 1; $i <= 20; $i++) {
                file_put_contents($dir.'/abc-2026-01-'.str_pad((string) $i, 2, '0', STR_PAD_LEFT).'-04-00-00.dump', 'x');
            }

            $kept = app(BackupService::class)->rotate($dir);

            $files = glob($dir.'/*.dump');
            $this->assertSame(14, $kept);
            $this->assertCount(14, $files);
            $this->assertFileDoesNotExist($dir.'/abc-2026-01-01-04-00-00.dump');
            $this->assertFileExists($dir.'/abc-2026-01-20-04-00-00.dump');
        } finally {
            array_map('unlink', glob($dir.'/*') ?: []);
            rmdir($dir);
        }
    }

    public function test_rotation_par_format_ne_fait_pas_tourner_les_autres_formats(): void
    {
        // C10 : un dump SQL de secours (pg_dump indisponible un jour) ne doit
        // jamais supprimer les vrais dumps pg_dump, et inversement.
        $dir = sys_get_temp_dir().'/abc-rotate-fmt-'.uniqid();
        mkdir($dir);

        try {
            for ($i = 1; $i <= 20; $i++) {
                $jour = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
                file_put_contents($dir."/abc-2026-01-{$jour}-04-00-00.dump", 'x');
                file_put_contents($dir."/abc-2026-01-{$jour}-04-00-00.sql", 'x');
            }

            $service = app(BackupService::class);

            $keptDump = $service->rotate($dir, 'dump');
            $this->assertSame(14, $keptDump);
            $this->assertCount(14, glob($dir.'/*.dump'));
            // Les .sql sont intacts.
            $this->assertCount(20, glob($dir.'/*.sql'));

            $keptSql = $service->rotate($dir, 'sql');
            $this->assertSame(14, $keptSql);
            $this->assertCount(14, glob($dir.'/*.sql'));
            $this->assertCount(14, glob($dir.'/*.dump'));
        } finally {
            array_map('unlink', glob($dir.'/*') ?: []);
            rmdir($dir);
        }
    }

    public function test_upload_sans_commande_configuree_est_ignoree(): void
    {
        config(['abc.backup_upload_cmd' => null]);

        $r = app(BackupService::class)->upload('/tmp/abc.dump');

        // « skipped » et non un succès : l'appelant décide (échec en prod).
        $this->assertSame('skipped', $r['status']);
        $this->assertSame('', $r['output']);
    }

    public function test_upload_substitutes_file_placeholder(): void
    {
        config(['abc.backup_upload_cmd' => 'echo envoi {file}']);

        $r = app(BackupService::class)->upload('/tmp/abc 2026.dump');

        $this->assertSame('ok', $r['status']);
        // {file} échappé pour le shell : le chemin avec espaces
        // reste un seul argument pour la commande distante.
        $this->assertSame('envoi /tmp/abc 2026.dump', trim($r['output']));
    }

    public function test_upload_en_echec_est_signale(): void
    {
        config(['abc.backup_upload_cmd' => 'exit 3']);

        $r = app(BackupService::class)->upload('/tmp/abc.dump');

        $this->assertSame('failed', $r['status']);
    }

    public function test_backup_postgres_falls_back_to_sql_dump_when_pg_dump_missing(): void
    {
        config(['abc.backup_pg_dump_bin' => 'binaire-inexistant-abc-test']);

        DB::table('users')->insert([
            'name' => 'Test',
            'email' => 'test@example.fr',
            'password' => 'x',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $dir = sys_get_temp_dir().'/abc-backup-fallback-'.uniqid();
        mkdir($dir);

        try {
            $method = new \ReflectionMethod(BackupService::class, 'backupPostgres');
            $method->setAccessible(true);
            $result = $method->invoke(new BackupService, $dir);

            $this->assertSame('sql', $result['format']);
            $this->assertFileExists($result['path']);
            $this->assertStringContainsString('INSERT INTO "users"', file_get_contents($result['path']));
        } finally {
            array_map('unlink', glob($dir.'/*') ?: []);
            rmdir($dir);
        }
    }
}

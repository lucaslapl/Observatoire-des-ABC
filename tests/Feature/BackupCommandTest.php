<?php

namespace Tests\Feature;

use App\Services\BackupService;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * C10 : abc:backup — copie distante obligatoire en production, rotation
 * uniquement après succès de la copie, jamais en cas d'échec.
 */
class BackupCommandTest extends TestCase
{
    public function test_refuse_en_production_sans_copie_distante_configuree(): void
    {
        $this->app['env'] = 'production';
        config(['abc.backup_upload_cmd' => null, 'abc.backup_require_offsite' => true]);

        $this->artisan('abc:backup')
            ->expectsOutputToContain('BACKUP_UPLOAD_CMD non configuré')
            ->assertExitCode(1);
    }

    public function test_production_sans_copie_distante_toleree_si_require_offsite_desactive(): void
    {
        // Défaut (BACKUP_REQUIRE_OFFSITE=false) : mieux vaut une sauvegarde
        // locale avertie qu'aucune sauvegarde du tout.
        $this->app['env'] = 'production';
        config(['abc.backup_upload_cmd' => null, 'abc.backup_require_offsite' => false]);
        Log::spy();

        $fake = new class extends BackupService
        {
            public function backupDb(): array
            {
                return ['path' => '/tmp/abc-fake.dump', 'format' => 'dump'];
            }

            public function upload(string $path): array
            {
                return ['status' => 'skipped', 'output' => ''];
            }

            public function rotate(string $dir, ?string $format = null): int
            {
                return 2;
            }
        };
        $this->app->instance(BackupService::class, $fake);

        $this->artisan('abc:backup')
            ->expectsOutputToContain('sauvegarde LOCALE uniquement')
            ->assertExitCode(0);

        // Jamais silencieux : l'avertissement est journalisé.
        Log::shouldHaveReceived('warning');
    }

    public function test_echec_copie_distante_sans_rotation(): void
    {
        config(['abc.backup_upload_cmd' => 'rclone copy {file} remote:abc']);

        $fake = new class extends BackupService
        {
            public function backupDb(): array
            {
                return ['path' => '/tmp/abc-fake.dump', 'format' => 'dump'];
            }

            public function upload(string $path): array
            {
                return ['status' => 'failed', 'output' => 'rclone : erreur d\'authentification'];
            }

            public function rotate(string $dir, ?string $format = null): int
            {
                throw new \RuntimeException('la rotation ne doit pas avoir lieu après un échec d\'upload');
            }
        };
        $this->app->instance(BackupService::class, $fake);

        $this->artisan('abc:backup')
            ->expectsOutputToContain('Copie distante échouée')
            ->assertExitCode(1);
    }

    public function test_succes_puis_rotation_du_bon_format(): void
    {
        config(['abc.backup_upload_cmd' => 'rclone copy {file} remote:abc']);

        $fake = new class extends BackupService
        {
            /** @var array<int, array{0: string, 1: ?string}> */
            public array $rotations = [];

            public function backupDb(): array
            {
                return ['path' => '/tmp/abc-fake.sql', 'format' => 'sql'];
            }

            public function upload(string $path): array
            {
                return ['status' => 'ok', 'output' => ''];
            }

            public function rotate(string $dir, ?string $format = null): int
            {
                $this->rotations[] = [$dir, $format];

                return 3;
            }
        };
        $this->app->instance(BackupService::class, $fake);

        $this->artisan('abc:backup')
            ->expectsOutputToContain('Copie distante OK')
            ->assertExitCode(0);

        // Rotation déclenchée après l'upload, sur le format du dump produit.
        $this->assertSame([['/tmp', 'sql']], $fake->rotations);
    }
}

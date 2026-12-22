<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BackupService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Endpoint POST /api/admin/backup (page admin Maintenance) : il doit
 * appliquer la même politique que abc:backup via runFullBackup() et
 * exposer le nouveau contrat JSON (path, kept, format, upload).
 */
class BackupControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    public function test_admin_declenche_une_sauvegarde_complete(): void
    {
        $fake = new class extends BackupService
        {
            public function runFullBackup(): array
            {
                return [
                    'ok' => true,
                    'path' => '/tmp/abc-2026-12-22-14-00-00.dump',
                    'format' => 'dump',
                    'kept' => 3,
                    'upload' => 'ok',
                    'error' => null,
                ];
            }
        };
        $this->app->instance(BackupService::class, $fake);

        $this->actingAs($this->admin())->postJson('/api/admin/backup')
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'path' => '/tmp/abc-2026-12-22-14-00-00.dump',
                'kept' => 3,
                'format' => 'dump',
                'upload' => 'ok',
            ]);
    }

    public function test_echec_de_sauvegarde_est_transmis_en_erreur(): void
    {
        $fake = new class extends BackupService
        {
            public function runFullBackup(): array
            {
                return [
                    'ok' => false,
                    'path' => null,
                    'format' => null,
                    'kept' => null,
                    'upload' => null,
                    'error' => 'BACKUP_UPLOAD_CMD non configuré : en production, la copie distante est obligatoire. Sauvegarde annulée.',
                ];
            }
        };
        $this->app->instance(BackupService::class, $fake);

        $this->actingAs($this->admin())->postJson('/api/admin/backup')
            ->assertStatus(500)
            ->assertJson(['error' => 'BACKUP_UPLOAD_CMD non configuré : en production, la copie distante est obligatoire. Sauvegarde annulée.']);
    }

    public function test_un_moderateur_ne_peut_pas_declencher_une_sauvegarde(): void
    {
        $moderateur = User::factory()->create();
        $moderateur->assignRole('moderateur');

        $this->actingAs($moderateur)->postJson('/api/admin/backup')
            ->assertForbidden();
    }
}

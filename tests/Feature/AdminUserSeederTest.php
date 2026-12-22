<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * C9 : le seed ne doit jamais réinitialiser un compte existant — il tourne
 * à chaque démarrage du conteneur (entrypoint) et écrasait le mot de passe
 * changé via /profil ainsi que les rôles retirés.
 */
class AdminUserSeederTest extends TestCase
{
    use RefreshDatabase;

    private function configAdmin(string $email = 'admin@example.fr', string $password = 'secret-init'): void
    {
        config([
            'abc.admin.username' => 'admin',
            'abc.admin.email' => $email,
            'abc.admin.password' => $password,
        ]);
    }

    public function test_cree_le_compte_admin_avec_son_role_quand_absent(): void
    {
        $this->configAdmin();

        $this->seed(AdminUserSeeder::class);

        $user = User::where('email', 'admin@example.fr')->first();
        $this->assertNotNull($user);
        $this->assertTrue(Hash::check('secret-init', $user->password));
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue($user->hasRole('admin'));
    }

    public function test_ne_reinitialise_pas_le_mot_de_passe_d_un_compte_existant(): void
    {
        // Un admin a changé son mot de passe via /profil.
        $user = User::factory()->create([
            'name' => 'Nom choisi',
            'email' => 'admin@example.fr',
            'password' => Hash::make('mot-de-passe-change'),
        ]);
        $this->configAdmin(password: 'secret-init');

        $this->seed(AdminUserSeeder::class);

        $user->refresh();
        $this->assertTrue(Hash::check('mot-de-passe-change', $user->password));
        $this->assertFalse(Hash::check('secret-init', $user->password));
        $this->assertSame('Nom choisi', $user->name);
    }

    public function test_ne_reattribue_pas_le_role_admin_a_un_compte_existant(): void
    {
        // Le rôle admin a été retiré volontairement : le seed ne doit pas le rendre.
        $user = User::factory()->create(['email' => 'admin@example.fr']);
        $this->configAdmin();

        $this->seed(AdminUserSeeder::class);

        $this->assertFalse($user->refresh()->hasRole('admin'));
    }

    public function test_sans_config_admin_ne_cree_rien(): void
    {
        config(['abc.admin.email' => null, 'abc.admin.password' => null]);

        $this->seed(AdminUserSeeder::class);

        $this->assertSame(0, User::count());
    }
}

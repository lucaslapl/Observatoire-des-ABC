<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

/**
 * Crée le compte administrateur depuis l'environnement (ADMIN_*).
 *
 * Ne jamais modifier un compte existant : le seed tourne à chaque démarrage
 * du conteneur (entrypoint) et ne doit ni écraser un mot de passe changé via
 * /profil, ni réattribuer des rôles retirés. Une réinitialisation se fait
 * manuellement et explicitement, jamais par le seed.
 */
class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $username = config('abc.admin.username', 'admin');
        $email = config('abc.admin.email');
        $password = config('abc.admin.password');

        if (! $email || ! $password) {
            $this->command?->warn('ADMIN_EMAIL/ADMIN_PASSWORD absents : compte admin non créé.');

            return;
        }

        if (User::where('email', $email)->exists()) {
            $this->command?->warn("Compte {$email} déjà existant : mot de passe, nom et rôles inchangés.");

            return;
        }

        $user = User::create([
            'name' => $username,
            'email' => $email,
            'email_verified_at' => now(),
            'password' => $this->hashIfNeeded($password),
        ]);

        $user->assignRole(Role::findOrCreate('admin'));

        $this->command?->info("Admin créé : {$email} (rôle admin)");
    }

    private function hashIfNeeded(string $password): string
    {
        if (str_starts_with($password, '$2y$')
            || str_starts_with($password, '$2a$')
            || str_starts_with($password, '$argon2')) {
            return $password;
        }

        return Hash::make($password);
    }
}

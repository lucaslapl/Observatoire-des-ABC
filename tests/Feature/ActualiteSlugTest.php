<?php

namespace Tests\Feature;

use App\Models\Actualite;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * M28 : slugs d'actualités uniques et jamais vides. Deux actualités au même
 * titre (ou un renommage vers un titre existant) produisaient une violation
 * de la contrainte UNIQUE → 500 ; un titre sans caractères slugifiables
 * (emoji…) produisait un slug vide, article inaccessible.
 */
class ActualiteSlugTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
    }

    private function postActualite(array $body)
    {
        return $this->actingAs($this->admin)->post('/actualites', $body);
    }

    public function test_m28_deux_actualites_meme_titre_slugs_distincts(): void
    {
        $this->postActualite(['titre' => 'Même titre', 'contenu' => 'A', 'statut' => 'publie'])
            ->assertRedirect();
        $this->postActualite(['titre' => 'Même titre', 'contenu' => 'B', 'statut' => 'publie'])
            ->assertRedirect();

        $this->assertSame('meme-titre', Actualite::query()->orderBy('id')->first()->slug);
        $this->assertSame('meme-titre-2', Actualite::query()->orderByDesc('id')->first()->slug);
    }

    public function test_m28_renommage_vers_titre_existant_suffixe_sans_500(): void
    {
        $this->postActualite(['titre' => 'Premier', 'contenu' => 'A', 'statut' => 'publie']);
        $this->postActualite(['titre' => 'Second', 'contenu' => 'B', 'statut' => 'publie']);
        $second = Actualite::where('titre', 'Second')->firstOrFail();

        // Renommer « Second » en « Premier » : suffixe -2, pas de violation
        // de contrainte UNIQUE.
        $this->actingAs($this->admin)->put('/actualites/'.$second->id, [
            'titre' => 'Premier', 'contenu' => 'B2', 'statut' => 'publie',
        ])->assertRedirect();
        $this->assertSame('premier-2', $second->fresh()->slug);

        // Réenregistrer sans changer le titre : le slug reste stable
        // (l'ID courant est exclu du contrôle d'unicité).
        $this->actingAs($this->admin)->put('/actualites/'.$second->id, [
            'titre' => 'Premier', 'contenu' => 'B3', 'statut' => 'publie',
        ])->assertRedirect();
        $this->assertSame('premier-2', $second->fresh()->slug);
    }

    public function test_m28_titre_sans_caracteres_slugifiables_donne_un_slug_non_vide(): void
    {
        $this->postActualite(['titre' => '🎉🎉🎉', 'contenu' => 'A', 'statut' => 'publie'])
            ->assertRedirect();

        $slug = Actualite::query()->firstOrFail()->slug;
        $this->assertSame('actualite', $slug);

        // La page publique répond : plus d'article inaccessible.
        $this->get('/actualites/'.$slug)->assertOk();
    }
}

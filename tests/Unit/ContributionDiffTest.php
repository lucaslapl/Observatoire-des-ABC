<?php

namespace Tests\Unit;

use App\Models\Contribution;
use App\Models\Projet;
use App\Models\Verification;
use App\Support\ContributionDiff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Diff « actuel → proposé » de la file de modération : la source proposée
 * par un contributeur anonyme doit apparaître (sinon la modération ne voit
 * que l'ancienne source du verdict actuel et valide à l'aveugle).
 */
class ContributionDiffTest extends TestCase
{
    use RefreshDatabase;

    private function projetAvecVerdict(): Projet
    {
        $projet = Projet::create([
            'id' => 'abc-test-ville',
            'nom' => 'ABC Test Ville',
            'slug' => 'abc-test-ville',
            'structure_porteuse' => 'Ville Test',
            'annee_debut' => 2026,
            'statut' => 'en_cours',
            'source' => 'datagouv',
        ]);

        Verification::create([
            'projet_id' => $projet->id,
            'etat' => 'confirme_en_cours',
            'note' => 'Dates confirmées : 2026–2028',
            'lien' => 'https://observatoire-abc.fr/ancienne-source',
        ]);

        return $projet;
    }

    private function contribution(string $type, array $payload): Contribution
    {
        return Contribution::create([
            'projet_id' => 'abc-test-ville',
            'type' => $type,
            'payload_json' => $payload,
            'statut' => 'en_attente',
        ]);
    }

    public function test_diff_statut_affiche_la_source_proposee(): void
    {
        $this->projetAvecVerdict();

        $c = $this->contribution('statut', [
            'statut_suggere' => 'termine',
            'source' => 'https://exemple.fr/nouvelle-source',
        ]);

        $lignes = ContributionDiff::lignes($c);

        $this->assertSame('Statut', $lignes[0]['champ']);
        $this->assertSame('en cours (vérifié)', $lignes[0]['actuel']);
        $this->assertSame('terminé', $lignes[0]['propose']);

        $this->assertSame('Source', $lignes[1]['champ']);
        $this->assertSame('https://observatoire-abc.fr/ancienne-source', $lignes[1]['actuel']);
        $this->assertSame('https://exemple.fr/nouvelle-source', $lignes[1]['propose']);
    }

    public function test_diff_date_debut_affiche_la_source_proposee(): void
    {
        $this->projetAvecVerdict();

        $c = $this->contribution('date_debut', [
            'annee_debut_suggeree' => 2024,
            'annee_fin_suggeree' => 2028,
            'source' => 'https://exemple.fr/dates',
        ]);

        $lignes = ContributionDiff::lignes($c);

        $this->assertSame('Source', $lignes[1]['champ']);
        $this->assertSame('https://exemple.fr/dates', $lignes[1]['propose']);
    }

    public function test_diff_structure_porteuse_affiche_la_source_proposee(): void
    {
        $this->projetAvecVerdict();

        $c = $this->contribution('structure_porteuse', [
            'structure_porteuse' => 'EPT de Test',
            'source' => 'https://exemple.fr/structure',
        ]);

        $lignes = ContributionDiff::lignes($c);

        $this->assertSame('Structure porteuse', $lignes[0]['champ']);
        $this->assertSame('Source', $lignes[1]['champ']);
        $this->assertSame('https://exemple.fr/structure', $lignes[1]['propose']);
    }

    public function test_diff_sans_source_proposee_ne_rajoute_pas_de_ligne(): void
    {
        $this->projetAvecVerdict();

        $c = $this->contribution('statut', [
            'statut_suggere' => 'inconnu',
            'source' => '',
        ]);

        $lignes = ContributionDiff::lignes($c);

        $this->assertCount(1, $lignes);
        $this->assertSame('Statut', $lignes[0]['champ']);
    }

    public function test_diff_lien_ne_double_pas_la_source(): void
    {
        $this->projetAvecVerdict();

        $c = $this->contribution('lien', ['lien' => 'https://exemple.fr/nouveau-lien']);

        $lignes = ContributionDiff::lignes($c);

        $this->assertCount(1, $lignes);
        $this->assertSame('Lien officiel', $lignes[0]['champ']);
        $this->assertSame('https://exemple.fr/nouveau-lien', $lignes[0]['propose']);
    }
}

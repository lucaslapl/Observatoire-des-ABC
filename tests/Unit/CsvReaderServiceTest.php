<?php

namespace Tests\Unit;

use App\Services\CsvReaderService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class CsvReaderServiceTest extends TestCase
{
    private CsvReaderService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new CsvReaderService;
    }

    public function test_reads_strict_csv(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($f, "nom;annee\nABC Ville;2020\nABC Mer;2021\n");
        $rows = $this->service->read($f);
        $this->assertCount(2, $rows);
        $this->assertSame(['nom' => 'ABC Ville', 'annee' => '2020'], $rows[0]);
        unlink($f);
    }

    public function test_reads_bom_csv(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($f, "\xEF\xBB\xBFnom;annee\nABC;2020\n");
        $rows = $this->service->read($f);
        $this->assertSame('ABC', $rows[0]['nom']);
        unlink($f);
    }

    public function test_tolerant_fallback_on_malformed_quotes(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'csv');
        // Ligne avec guillemet imbriqué qui fait échouer league/csv.
        file_put_contents($f, "nom;structure\nABC;\"PETR '\"Pays\"'\"\nABC2;Mairie\n");
        $rows = $this->service->read($f);
        $this->assertCount(2, $rows);
        $this->assertSame('ABC', $rows[0]['nom']);
        unlink($f);
    }

    public function test_tolerant_skips_bad_column_count(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($f, "a;b\n1;2\n1;2;3\n4;5\n");
        // forceTolerant = true exerce directement le parseur de repli.
        $rows = $this->service->read($f, ';', true);
        $this->assertCount(2, $rows);
        $this->assertSame('1', $rows[0]['a']);
        $this->assertSame('4', $rows[1]['a']);
        unlink($f);
    }

    public function test_skips_blank_lines(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($f, "a;b\n\n1;2\n\n\n");
        $rows = $this->service->read($f);
        $this->assertCount(1, $rows);
        unlink($f);
    }

    public function test_apostrophe_dans_un_champ_n_ouvre_pas_de_guillemet(): void
    {
        // C16 : l'ancien parseur de repli ouvrait un guillemet sur n'importe
        // quelle apostrophe — « L'Arbre » cassait le découpage et la ligne
        // était silencieusement ignorée.
        $f = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($f, "nom;structure;annee\nABC;L'Arbre;2020\nABC2;Mairie de l'Étang;2021\n");
        $rows = $this->service->read($f, ';', true);
        $this->assertCount(2, $rows);
        $this->assertSame("L'Arbre", $rows[0]['structure']);
        $this->assertSame('2020', $rows[0]['annee']);
        $this->assertSame("Mairie de l'Étang", $rows[1]['structure']);
        unlink($f);
    }

    public function test_champ_multiligne_quote_est_assemble(): void
    {
        // C16 : l'ancien parseur découpait les lignes PHYSIQUES avant de
        // gérer les guillemets — un champ quoté multi-lignes était cassé.
        $f = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($f, "nom;texte\nABC;\"ligne1\nligne2\"\nDEF;simple\n");
        $rows = $this->service->read($f, ';', true);
        $this->assertCount(2, $rows);
        $this->assertSame("ligne1\nligne2", $rows[0]['texte']);
        $this->assertSame('simple', $rows[1]['texte']);
        unlink($f);
    }

    public function test_crlf_est_gere(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($f, "a;b\r\n1;2\r\n3;4\r\n");
        $rows = $this->service->read($f, ';', true);
        $this->assertCount(2, $rows);
        $this->assertSame('3', $rows[1]['a']);
        unlink($f);
    }

    public function test_taux_ignore_anormal_refuse_le_fichier(): void
    {
        // C16 : plus de la moitié des lignes ignorées = fichier
        // structurellement invalide → on bloque au lieu d'ingérer
        // silencieusement un fichier à moitié vide.
        $f = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($f, "a;b\n1;2\n1;2;3\n4;5;6\n7;8;9\n");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('lignes ignorées');
        try {
            $this->service->read($f, ';', true);
        } finally {
            unlink($f);
        }
    }

    public function test_taux_ignore_sous_le_seuil_reste_tolere(): void
    {
        // 1 ligne ignorée sur 3 (33 % < 50 %) : tolérance conservée.
        $f = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($f, "a;b\n1;2\n1;2;3\n4;5\n");
        $rows = $this->service->read($f, ';', true);
        $this->assertCount(2, $rows);
        unlink($f);
    }
}

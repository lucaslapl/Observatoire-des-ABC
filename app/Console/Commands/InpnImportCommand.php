<?php

namespace App\Console\Commands;

use App\Models\InpnImport;
use App\Services\InpnImportService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Import des référentiels INPN (data/inpn-data/) vers les tables inpn_*.
 * RÉSERVÉ À L'ENVIRONNEMENT LOCAL (garde-fou C17) : la production reçoit
 * ensuite le SQL portable généré par abc:export-inpn. Idempotent : chaque
 * source est rechargée intégralement, dans UNE transaction (C17).
 */
class InpnImportCommand extends Command
{
    protected $signature = 'abc:import-inpn
        {--source=all : znieff|natura|aires|all}
        {--dir= : répertoire des données INPN (défaut : config abc.inpn.dir)}
        {--force : outrepasser le garde-fou d\'environnement (C17)}';

    protected $description = 'Importe les référentiels INPN (ZNIEFF, Natura 2000, aires protégées) — local uniquement sauf --force';

    public function handle(InpnImportService $inpn): int
    {
        $source = (string) $this->option('source');
        $dir = $this->option('dir') !== null ? (string) $this->option('dir') : null;

        if (! in_array($source, ['znieff', 'natura', 'aires', 'all'], true)) {
            $this->error("Source inconnue : {$source} (znieff|natura|aires|all)");

            return self::FAILURE;
        }

        // C17 : garde-fou d'environnement. Sans lui, une commande lancée par
        // erreur en production viderait les tables inpn_* avant tout contrôle.
        if (! app()->environment(['local', 'development', 'testing']) && ! $this->option('force')) {
            $this->error('abc:import-inpn est réservé à l\'environnement local : en production, les référentiels arrivent via abc:export-inpn (SQL portable). Utiliser --force pour outrer ce garde-fou.');

            return self::FAILURE;
        }

        // C17 : prévalider TOUS les fichiers requis AVANT de toucher aux
        // tables — un fichier secondaire absent ne doit plus laisser une
        // source à moitié importée.
        $manquants = $inpn->fichiersManquants($source, $dir);
        if ($manquants !== []) {
            $this->error('Fichiers INPN manquants — import annulé AVANT toute écriture :');
            foreach ($manquants as $f) {
                $this->line('  - '.$f);
            }

            return self::FAILURE;
        }

        try {
            if (in_array($source, ['znieff', 'all'], true)) {
                $counts = $this->importSource('znieff', fn () => $inpn->importZnieff(null, $dir));
                $this->registerImport('znieff', $counts);
            }

            if (in_array($source, ['natura', 'all'], true)) {
                $counts = $this->importSource('natura', fn () => $inpn->importNatura(null, $dir));
                $this->registerImport('natura', $counts);
            }

            if (in_array($source, ['aires', 'all'], true)) {
                $counts = $this->importSource('aires', fn () => $inpn->importAiresProtegees(null, $dir));

                $nb = $inpn->jointureSpatialeAires($dir);
                if ($nb < 0) {
                    $this->warn('  Jointure spatiale aires ↔ communes ignorée : requiert PostgreSQL + PostGIS');
                    $this->warn('  et le GeoJSON Admin Express (communes) dans '.(string) config('abc.inpn.admin_express_dir'));
                } else {
                    $this->line(sprintf('  jointure_communes : %s', number_format($nb)));
                }

                // C17 : la version n'est enregistrée qu'APRÈS la jointure
                // spatiale — une base annoncée « à jour » doit l'être vraiment.
                $this->registerImport('aires', $counts);
            }
        } catch (\Throwable $e) {
            // C17 : la transaction de la source en cours est annulée — les
            // tables restent dans leur état précédent.
            $this->error('Import INPN annulé (transaction de la source annulée) : '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Import INPN terminé.');

        return self::SUCCESS;
    }

    /**
     * Importe une source dans UNE transaction (C17) : le delete initial et
     * les insertions sont atomiques — une erreur en cours de route (fichier
     * corrompu, contrainte) ne laisse plus une table vide ou à moitié remplie.
     *
     * @param  callable(): array<string, int>  $run
     * @return array<string, int>
     */
    private function importSource(string $source, callable $run): array
    {
        $this->line("{$source}…");
        $counts = DB::transaction(fn () => $run());
        foreach ($counts as $label => $count) {
            $this->line(sprintf('  %s : %s', $label, number_format($count)));
        }

        return $counts;
    }

    /**
     * Journalise la source (version de référence + volumes) dans
     * inpn_imports : c'est de là que sort l'affichage « données INPN —
     * base … » côté public.
     *
     * @param  array<string, int>  $counts
     */
    private function registerImport(string $source, array $counts): void
    {
        $nbEntites = $counts['zones'] ?? $counts['sites'] ?? $counts['aires'] ?? array_sum($counts);

        InpnImport::updateOrCreate(
            ['source' => $source],
            [
                'version_source' => (string) config("abc.inpn.versions.{$source}"),
                'nb_entites' => $nbEntites,
                'importe_le' => now(),
            ],
        );
    }
}

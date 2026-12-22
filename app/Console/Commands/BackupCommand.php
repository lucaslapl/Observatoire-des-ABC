<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Command;

class BackupCommand extends Command
{
    protected $signature = 'abc:backup';

    protected $description = 'Sauvegarde la base, copie distante (BACKUP_UPLOAD_CMD) puis rotation (14)';

    public function handle(BackupService $service): int
    {
        $r = $service->runFullBackup();

        if (! $r['ok']) {
            $this->error($r['error']);
            if ($r['upload'] === 'failed') {
                $this->warn('Rotation non effectuée : les sauvegardes précédentes sont conservées.');
            }

            return self::FAILURE;
        }

        $this->line("Sauvegarde : {$r['path']} (format {$r['format']})");
        if ($r['format'] === 'sql') {
            $this->warn('Format SQL de secours : pg_dump indisponible (voir BACKUP_PG_DUMP_BIN). Rotation séparée des vrais dumps.');
        }
        if ($r['upload'] === 'skipped') {
            // Toléré hors production (dev local) : averti, jamais silencieux.
            $this->warn('BACKUP_UPLOAD_CMD vide : aucune copie distante (toléré hors production).');
        } else {
            $this->line('Copie distante OK.');
        }
        $this->line("Rotation : {$r['kept']} sauvegardes « {$r['format']} » conservées.");

        return self::SUCCESS;
    }
}

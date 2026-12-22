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
        // En production, une sauvegarde sans copie distante n'en est pas une :
        // on échoue AVANT d'écrire quoi que ce soit (pas de faux succès
        // silencieux comme quand BACKUP_UPLOAD_CMD vide renvoyait un code 0).
        if (trim((string) config('abc.backup_upload_cmd')) === '' && app()->environment('production')) {
            $this->error('BACKUP_UPLOAD_CMD non configuré : en production, la copie distante est obligatoire. Sauvegarde annulée.');

            return self::FAILURE;
        }

        $r = $service->backupDb();
        $format = $r['format'];
        $this->line("Sauvegarde : {$r['path']} (format {$format})");
        if ($format === 'sql') {
            $this->warn('Format SQL de secours : pg_dump indisponible (voir BACKUP_PG_DUMP_BIN). Rotation séparée des vrais dumps.');
        }

        $upload = $service->upload($r['path']);
        if ($upload['status'] === 'failed') {
            $this->error('Copie distante échouée : '.trim($upload['output']));
            $this->warn('Rotation non effectuée : les sauvegardes précédentes sont conservées.');

            return self::FAILURE;
        }
        if ($upload['status'] === 'skipped') {
            // Toléré hors production (dev local) : averti, jamais silencieux.
            $this->warn('BACKUP_UPLOAD_CMD vide : aucune copie distante (toléré hors production).');
        } else {
            $this->line('Copie distante OK.');
        }

        // Rotation APRÈS la copie distante, et par format : un échec
        // d'upload ne supprime rien, et un dump SQL de secours ne fait pas
        // tourner les vrais dumps pg_dump (et inversement).
        $kept = $service->rotate(dirname($r['path']), $format);
        $this->line("Rotation : {$kept} sauvegardes « {$format} » conservées.");

        return self::SUCCESS;
    }
}

<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Sauvegarde de la base (port de src/backup.ts).
 *
 * La rotation n'est PAS faite ici : elle est déclenchée par abc:backup
 * uniquement après le succès de la copie distante, pour qu'un échec
 * d'upload ne supprime jamais la plus ancienne copie encore valide.
 * La rotation est par format : un dump SQL de secours (pg_dump indisponible
 * un jour) ne fait pas tourner les vrais dumps pg_dump, et inversement.
 */
class BackupService
{
    /**
     * @return array{path: string, format: string} format = dump|sql|db
     */
    public function backupDb(): array
    {
        $dir = storage_path('app/abc/backups');
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            return $this->backupSqlite($dir);
        }

        return $this->backupPostgres($dir);
    }

    /**
     * Orchestration complète d'une sauvegarde : dump + copie distante +
     * rotation. Partagée par abc:backup (CLI) et le contrôleur admin
     * (déclenchement manuel depuis la page Maintenance) pour que les deux
     * chemins appliquent la même politique.
     *
     * @return array{ok: bool, path: string|null, format: string|null, kept: int|null, upload: 'ok'|'skipped'|'failed'|null, error: string|null}
     */
    public function runFullBackup(): array
    {
        // Garde-fou production (C10) : une sauvegarde sans copie distante
        // n'en est pas une — MAIS seulement si BACKUP_REQUIRE_OFFSITE=true.
        // Sinon (défaut, aucune cible externe disponible) on préfère une
        // sauvegarde locale avertie à aucune sauvegarde du tout.
        if (trim((string) config('abc.backup_upload_cmd')) === ''
            && app()->environment('production')
            && (bool) config('abc.backup_require_offsite')) {
            return [
                'ok' => false,
                'path' => null,
                'format' => null,
                'kept' => null,
                'upload' => null,
                'error' => 'BACKUP_UPLOAD_CMD non configuré et BACKUP_REQUIRE_OFFSITE=true : en production, la copie distante est obligatoire. Sauvegarde annulée.',
            ];
        }

        $r = $this->backupDb();
        $upload = $this->upload($r['path']);

        if ($upload['status'] === 'skipped') {
            // Jamais silencieux : une sauvegarde 100 % locale doit être
            // visible dans les logs (en production elle ne protège pas
            // contre la perte du disque).
            Log::warning('Sauvegarde LOCALE uniquement : BACKUP_UPLOAD_CMD vide, aucune copie distante. Configurer BACKUP_UPLOAD_CMD (et BACKUP_REQUIRE_OFFSITE=true pour l\'exiger en production).');
        }

        if ($upload['status'] === 'failed') {
            // Pas de rotation : les sauvegardes précédentes sont conservées.
            return [
                'ok' => false,
                'path' => $r['path'],
                'format' => $r['format'],
                'kept' => null,
                'upload' => 'failed',
                'error' => 'Copie distante échouée : '.trim($upload['output']),
            ];
        }

        // Rotation APRÈS la copie distante, par format.
        $kept = $this->rotate(dirname($r['path']), $r['format']);

        return [
            'ok' => true,
            'path' => $r['path'],
            'format' => $r['format'],
            'kept' => $kept,
            'upload' => $upload['status'],
            'error' => null,
        ];
    }

    /**
     * @return array{path: string, format: string}
     */
    private function backupPostgres(string $dir): array
    {
        // Hébergement mutualisé : proc_open est souvent désactivé dans le PHP
        // web (mais pas CLI, où tourne le cron abc:backup). pg_dump étant un
        // binaire externe, on retombe sur un dump SQL data-only en pur PHP.
        if (! function_exists('proc_open')) {
            return $this->backupSqlDump($dir);
        }

        $path = $dir.'/abc-'.date('Y-m-d-H-i-s').'.dump';
        $config = config('database.connections.pgsql');

        $host = $config['host'];
        $port = $config['port'];
        $name = $config['database'];
        $user = $config['username'];
        $pass = $config['password'];

        $cmd = sprintf(
            '%s -h %s -p %s -U %s -F c -b -f %s %s 2>&1',
            escapeshellarg((string) config('abc.backup_pg_dump_bin', 'pg_dump')),
            escapeshellarg($host),
            escapeshellarg($port),
            escapeshellarg($user),
            escapeshellarg($path),
            escapeshellarg($name),
        );

        [$rc, $out] = $this->run($cmd, ['PGPASSWORD' => $pass]);

        if ($rc !== 0) {
            $error = trim($out);

            // Hébergement mutualisé (ex. Plesk) : le PATH du cron ne
            // contient pas pg_dump. Plutôt que de perdre la sauvegarde
            // quotidienne, on retombe sur le dump SQL en pur PHP.
            if ($rc === 127 || str_contains(strtolower($error), 'not found')) {
                return $this->backupSqlDump($dir);
            }

            // Dev local sous Windows : pg_dump est absent, on retente via le
            // conteneur Docker. Ailleurs (production, conteneur app), ce
            // fallback n'existe pas et masquerait la vraie erreur pg_dump.
            if (PHP_OS_FAMILY !== 'Windows') {
                throw new \RuntimeException('pg_dump a échoué : '.$error);
            }

            $cmd = sprintf(
                'docker exec -e PGPASSWORD=%s abc-postgis pg_dump -U %s -F c -b %s 2>&1',
                escapeshellarg($pass),
                escapeshellarg($user),
                escapeshellarg($name),
            );
            [$rc, $out] = $this->run($cmd);
            if ($rc !== 0) {
                throw new \RuntimeException(
                    "pg_dump a échoué : {$error}\nFallback Docker : ".trim($out)
                );
            }
            file_put_contents($path, $out);
        }

        return ['path' => $path, 'format' => 'dump'];
    }

    /**
     * Sauvegarde sans pg_dump (proc_open désactivé) : dump SQL data-only.
     * Format distinct (.sql) : la rotation par format préserve les vrais
     * dumps pg_dump des jours où ce fallback a dû être utilisé.
     *
     * @return array{path: string, format: string}
     */
    private function backupSqlDump(string $dir): array
    {
        $path = $dir.'/abc-'.date('Y-m-d-H-i-s').'.sql';
        app(SqlDumpService::class)->dump($path);

        return ['path' => $path, 'format' => 'sql'];
    }

    /**
     * Exécute une commande en capturant stdout (proc_open : compatible Windows/cmd et Unix).
     *
     * @return array{0: int, 1: string} [code de sortie, sortie]
     */
    private function run(string $cmd, array $env = []): array
    {
        if (! function_exists('proc_open')) {
            return [255, 'proc_open est désactivé sur cet hébergement : exécution de commandes impossible'];
        }

        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env ?: null);
        if (! is_resource($proc)) {
            return [255, 'proc_open a échoué'];
        }
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $rc = proc_close($proc);

        return [$rc, trim($stdout).($stderr !== '' ? "\n".trim($stderr) : '')];
    }

    /**
     * @return array{path: string, format: string}
     */
    private function backupSqlite(string $dir): array
    {
        $path = $dir.'/abc-'.date('Y-m-d-H-i-s').'.db';
        $src = config('database.connections.sqlite.database');
        copy($src, $path);

        return ['path' => $path, 'format' => 'db'];
    }

    /**
     * Rotation des sauvegardes d'un répertoire, par format : seuls les
     * fichiers du format donné (dump, sql ou db) sont comptés et supprimés.
     * Sans format, tous les formats sont rotationnés ensemble (compat).
     */
    public function rotate(string $dir, ?string $format = null): int
    {
        $retention = (int) config('abc.backup_retention');
        $extensions = $format !== null ? [$format] : ['dump', 'db', 'sql'];

        $files = [];
        foreach ($extensions as $ext) {
            $files = array_merge($files, glob($dir.'/abc-*.'.$ext) ?: []);
        }
        sort($files);
        $toDelete = array_slice($files, 0, max(0, count($files) - $retention));
        foreach ($toDelete as $f) {
            unlink($f);
        }

        return count($files) - count($toDelete);
    }

    /**
     * Copie distante du dump (BACKUP_UPLOAD_CMD, `{file}` remplacé).
     * Un dump resté sur le même disque que la base n'est pas une sauvegarde.
     *
     * @return array{status: 'ok'|'skipped'|'failed', output: string}
     *                                                                skipped = aucune commande configurée (à ne pas confondre
     *                                                                avec un succès : l'appelant décide, notamment en prod).
     */
    public function upload(string $path): array
    {
        $cmd = trim((string) config('abc.backup_upload_cmd'));
        if ($cmd === '') {
            return ['status' => 'skipped', 'output' => ''];
        }

        [$rc, $out] = $this->run(str_replace('{file}', escapeshellarg($path), $cmd));

        return ['status' => $rc === 0 ? 'ok' : 'failed', 'output' => $out];
    }
}

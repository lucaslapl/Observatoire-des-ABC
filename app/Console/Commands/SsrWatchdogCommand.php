<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class SsrWatchdogCommand extends Command
{
    protected $signature = 'ssr:watchdog
        {--restart : Tue le processus SSR existant puis le relance (à utiliser après chaque déploiement)}';

    protected $description = 'Vérifie que le serveur SSR répond et le relance si besoin';

    public function handle(): int
    {
        // M32 : si le SSR est volontairement désactivé
        // (INERTIA_SSR_ENABLED=false), le watchdog ne doit rien relancer —
        // ni en commande directe ni via le scheduler (conditionné aussi
        // dans routes/console.php).
        if (! config('inertia.ssr.enabled', true)) {
            $this->info('SSR : rendu serveur désactivé (inertia.ssr.enabled=false) — rien à faire.');

            return self::SUCCESS;
        }

        $url = rtrim(config('inertia.ssr.url', 'http://127.0.0.1:13714'), '/');

        if ($this->option('restart')) {
            $this->stopProcess();
            $this->attendrePortLibre($url);

            return $this->startProcess($url);
        }

        if ($this->isHealthy($url)) {
            $this->info('SSR : serveur opérationnel.');

            return self::SUCCESS;
        }

        $this->warn('SSR : serveur injoignable, relance en cours…');

        return $this->startProcess($url);
    }

    private function isHealthy(string $url, int $timeout = 3): bool
    {
        try {
            return Http::timeout($timeout)->get($url.'/health')->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    private function startProcess(string $url): int
    {
        $nodeBin = config('inertia.ssr.node_bin', 'node');
        $bundle = base_path('bootstrap/ssr/ssr.js');
        $pidFile = storage_path('app/ssr.pid');
        $logDir = storage_path('logs');
        $log = $logDir.'/ssr.log';

        $this->line('SSR : racine = '.base_path());

        if (! is_file($bundle)) {
            $this->error('Bundle SSR introuvable ('.$bundle.'). Lancez « npm run build ».');

            return self::FAILURE;
        }

        // M32 : le port est tenu par un processus qui ne répond PAS au
        // health-check (zombie, autre application…) : lancer un second node
        // provoquerait un EADDRINUSE silencieux. On échoue explicitement au
        // lieu d'afficher un faux « processus lancé ».
        if ($this->portOccupe($url)) {
            $this->error('SSR : le port est occupé par un processus qui ne répond pas au health-check — '
                .'arrêtez-le (pkill -f bootstrap/ssr/ssr.js) puis relancez « ssr:watchdog --restart ».');

            return self::FAILURE;
        }

        if (! is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }

        // Détache complètement le processus : stdin/err détournés vers le log,
        // stdin fermé (</dev/null) pour que la commande ne « bloque » jamais.
        // nohup est absent de certains hébergements mutualisés (PATH minimal du
        // cron/PHP-FPM) : il n'est utilisé que s'il est résolvable, sinon le
        // simple passage en arrière-plan suffit, les flux étant tous détournés.
        $nohupPath = [];
        exec('command -v nohup 2>/dev/null', $nohupPath);
        $nohup = trim((string) ($nohupPath[0] ?? '')) !== '' ? 'nohup ' : '';

        // Le port du bundle SSR suit INERTIA_SSR_URL : le défaut Inertia
        // (13714) est partagé par toutes les applications de la machine et
        // deux vhosts Inertia sur le même serveur se renvoient leurs rendus
        // (« Page not found » croisés dans ssr.log). putenv transmet la
        // variable au processus node fils, portable Unix comme Windows.
        putenv('SSR_PORT='.$this->ssrPort());

        $cmd = sprintf(
            'cd %s && %s%s %s >> %s 2>&1 < /dev/null & echo $!',
            escapeshellarg(base_path()),
            $nohup,
            escapeshellarg($nodeBin),
            escapeshellarg($bundle),
            escapeshellarg($log)
        );

        $output = [];
        $code = 1;
        exec($cmd, $output, $code);
        $pid = trim((string) ($output[0] ?? ''));

        // M32 : un « processus lancé » n'est un succès que si le processus
        // vit ET répond au health-check dans un délai borné. Avant, la
        // commande retournait SUCCESS inconditionnel — SSR_NODE_BIN
        // inexistant ou port occupé affichait « processus lancé » code 0
        // avec le SSR toujours down.
        usleep(900000);

        if (! ctype_digit($pid) || (int) $pid <= 0 || ! $this->processusVivant((int) $pid)) {
            $this->error('SSR : le processus ne s\'est pas lancé (pid « '.$pid.' », code '.$code.') — voir '.$log);
            $this->afficherFinLog($log);

            return self::FAILURE;
        }

        file_put_contents($pidFile, $pid);
        $this->info('SSR : processus lancé (pid '.$pid.', log '.$log.').');

        // Health-check borné après lancement : le serveur Node met un
        // instant à binder le port (8 essais × 500 ms, timeout 1 s).
        for ($i = 0; $i < 8; $i++) {
            if ($this->isHealthy($url, 1)) {
                $this->info('SSR : serveur opérationnel après relance (health-check OK).');

                return self::SUCCESS;
            }
            usleep(500000);
        }

        $this->error('SSR : le processus '.$pid.' ne répond pas au health-check après le lancement — voir '.$log);
        $this->afficherFinLog($log);

        return self::FAILURE;
    }

    /**
     * M32 : le PID désigne-t-il un processus vivant ? (posix si disponible,
     * sinon /proc — la cible de production est un Linux mutualisé).
     */
    private function processusVivant(int $pid): bool
    {
        if (function_exists('posix_kill')) {
            return @posix_kill($pid, 0);
        }

        return is_dir("/proc/{$pid}");
    }

    /** M32 : le port de l'URL SSR accepte-t-il des connexions ? */
    private function portOccupe(string $url): bool
    {
        $parts = parse_url($url);
        $host = $parts['host'] ?? '127.0.0.1';
        $port = (int) ($parts['port'] ?? 13714);
        $socket = @fsockopen($host, $port, $errno, $errstr, 0.3);
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        return true;
    }

    private function afficherFinLog(string $log): void
    {
        if (is_file($log) && filesize($log) > 0) {
            $this->line('--- fin du log ---');
            $this->line(implode(PHP_EOL, array_slice(file($log), -12)));
            $this->line('--- fin du log ---');
        }
    }

    private function stopProcess(): void
    {
        $pidFile = storage_path('app/ssr.pid');

        // Orphelins du bundle : un restart raté peut laisser un node ssr.js
        // tenant le port (EADDRINUSE au relancement suivant, et le cron ne
        // le détecte pas car l'orphelin répond au health-check). Le
        // watchdog est le propriétaire exclusif du SSR : on tue tout
        // processus du bundle, pas seulement le PID du fichier.
        $bundle = base_path('bootstrap/ssr/ssr.js');
        exec('pkill -f '.escapeshellarg($bundle).' 2>/dev/null || true');

        if (! is_file($pidFile)) {
            $this->warn('SSR : aucun fichier PID, rien à arrêter.');

            return;
        }

        $pid = (int) trim((string) file_get_contents($pidFile));
        if ($pid > 0) {
            exec(sprintf('kill %d 2>/dev/null || true', $pid));
            $this->info('SSR : processus '.$pid.' arrêté.');
        }

        @unlink($pidFile);
    }

    /**
     * Port du serveur SSR, tiré de l'URL configurée (INERTIA_SSR_URL).
     */
    private function ssrPort(): int
    {
        $parts = parse_url((string) config('inertia.ssr.url'));

        return (int) ($parts['port'] ?? 13714);
    }

    /**
     * Après le kill, le socket met un instant à être libéré (SIGTERM
     * asynchrone) : relancer immédiatement provoque un EADDRINUSE. On
     * attend jusqu'à 5 s que le port refuse les connexions ; si un
     * processus l'occupe encore, on le signale — le health-check du
     * cron relancera quand il sera libre.
     */
    private function attendrePortLibre(string $url): void
    {
        $parts = parse_url($url);
        $host = $parts['host'] ?? '127.0.0.1';
        $port = (int) ($parts['port'] ?? 13714);

        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen($host, $port, $errno, $errstr, 0.2);
            if ($socket === false) {
                return; // connexion refusée : le port est libre
            }
            fclose($socket);
            usleep(100_000);
        }

        $this->warn("SSR : le port {$host}:{$port} reste occupé après 5 s — un processus orphelin le retient (voir ss -ltnp | grep {$port}).");
    }
}

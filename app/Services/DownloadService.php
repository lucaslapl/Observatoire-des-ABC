<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Téléchargement de fichiers CSV avec cache local (équivalent de
 * `downloadToCache` côté Node).
 *
 * Le cache est indexé par l'URL complète (nom de fichier lisible + empreinte
 * de l'URL) et expire au bout de `abc.cache_ttl_hours` : une nouvelle
 * révision d'une source est ainsi réellement téléchargée, même publiée sous
 * le même nom de fichier, et deux sources homonymes ne se contaminent plus.
 */
class DownloadService
{
    public function downloadToCache(string $url, string $label): string
    {
        $dir = config('abc.cache_dir');
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        $dest = $this->cachePath($url, $label);

        if (file_exists($dest) && filesize($dest) > 0 && ! $this->cacheExpire($dest)) {
            // Un fichier empoisonné (page HTML d'erreur mise en cache par une
            // version antérieure) ne doit jamais être réutilisé en silence.
            $this->assertCsv((string) file_get_contents($dest), $label, $url);

            return $dest;
        }

        $response = Http::timeout(120)
            ->withHeaders([
                'User-Agent' => config('abc.user_agent'),
            ])
            ->get($url);

        if (! $response->successful()) {
            throw new RuntimeException("HTTP {$response->status()} pour {$url}");
        }

        $body = $response->body();
        $this->assertCsv($body, $label, $url);

        $tmp = $dest.'.part';
        file_put_contents($tmp, $body);
        rename($tmp, $dest);
        usleep(config('abc.request_delay_ms') * 1000);

        return $dest;
    }

    /**
     * Chemin du fichier de cache pour une URL : nom de fichier lisible suivi
     * de l'empreinte de l'URL complète. Une révision publiée sous une nouvelle
     * URL (même nom de fichier) a donc sa propre entrée et est téléchargée.
     */
    public function cachePath(string $url, string $label): string
    {
        $base = basename((string) (parse_url($url, PHP_URL_PATH) ?: '')) ?: basename($label);
        $base = preg_replace('/[^A-Za-z0-9._-]+/', '-', $base) ?: 'source';

        return rtrim((string) config('abc.cache_dir'), DIRECTORY_SEPARATOR)
            .DIRECTORY_SEPARATOR.$base.'-'.substr(hash('sha256', $url), 0, 16);
    }

    /**
     * Un fichier de cache périmé (plus vieux que abc.cache_ttl_hours) est
     * retéléchargé ; 0 ou négatif = pas d'expiration.
     */
    private function cacheExpire(string $path): bool
    {
        $ttl = (int) config('abc.cache_ttl_hours', 24);
        if ($ttl <= 0) {
            return false;
        }

        return (time() - (int) filemtime($path)) > $ttl * 3600;
    }

    /**
     * Une source peut répondre 200 avec une page HTML (erreur, redirection,
     * rate-limit de archive.org…) au lieu du CSV. Ne jamais la mettre en
     * cache : elle serait réutilisée pour toujours.
     */
    private function assertCsv(string $body, string $label, string $url): void
    {
        if (strlen($body) < 64) {
            throw new RuntimeException("Source « {$label} » : réponse trop courte (".strlen($body).' octets) — '.$url);
        }

        $head = substr($body, 0, 1024);
        if (preg_match('/^\s*(?:<!doctype|<html|<\?xml)/i', $head) || stripos($head, '<html') !== false) {
            throw new RuntimeException(
                "Source « {$label} » : la réponse est une page HTML, pas un CSV (erreur ou redirection ?) — {$url}"
            );
        }
    }
}

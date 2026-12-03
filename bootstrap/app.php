<?php

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Derrière un reverse proxy TLS (nginx, Plesk…) : TRUSTED_PROXIES
        // liste les adresses du frontal (IPs ou CIDRs, séparés par des
        // virgules) ou « * » pour toutes. Sans confiance accordée,
        // request()->getScheme() reste « http » et tout ce qui dérive de
        // url('/') est généré en http:// — sitemap, canonicals, flux Atom
        // (audit SEO du 2026-11-17, C6 : 13 531 <loc> en http://). L'IP du
        // frontal n'étant pas publiée par l'hébergeur mutualisé, « * » y est
        // le seul mode viable : compromis assumé, les en-têtes
        // X-Forwarded-* ne sont pas plus suspects que l'IP qui les porte.
        // TRUST_PROXY=1 (ancien booléen) équivaut à « * ».
        $proxies = trim((string) env('TRUSTED_PROXIES', ''));
        if ($proxies === '' && filter_var(env('TRUST_PROXY', false), FILTER_VALIDATE_BOOLEAN)) {
            $proxies = '*';
        }
        if ($proxies !== '') {
            $middleware->trustProxies(at: $proxies);
        }

        $middleware->web(append: [
            HandleInertiaRequests::class,
        ]);
        // Le middleware AddLinkHeadersForPreloadedAssets est volontairement
        // ABSENT : sous HTTP/2, son en-tête `Link: <…css>; rel="preload"`
        // fait démarrer le fetch du CSS avant le parsing, et Chrome réutilise
        // cette requête pour le `<link rel="stylesheet">` SANS la marquer
        // render-blocking → le HTML SSR est peint non stylé le temps du
        // téléchargement (FOUC, plusieurs frames visibles). Le `<link
        // rel="preload" as="style">` en balise, émis par @vite, suffit à
        // démarrer le fetch tôt sans perdre le blocage du rendu (FOUC
        // reproduit et vérifié au CDP).

        // Invités → /login ; utilisateurs connectés visitant une page
        // « guest » (login, register…) → /admin ou /profil selon le rôle.
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn (Request $request) => (
            $request->user()?->hasRole('admin') || $request->user()?->hasRole('moderateur')
                ? '/admin'
                : '/profil'
        ));

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Pages d'erreur personnalisées (Inertia Error.vue) pour les visites
        // directes. Les navigations Inertia (XHR) rendent Error.vue côté
        // client ; l'API reste en JSON. Le 503 (maintenance) passe par la vue
        // Blade errors/503 : les assets Vite ne sont pas garantis disponibles.
        $exceptions->render(function (Throwable $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return null;
            }

            if ($e instanceof AuthenticationException || $e instanceof ValidationException) {
                return null;
            }

            $status = $e instanceof HttpExceptionInterface
                ? $e->getStatusCode()
                : 500;

            if (! in_array($status, [403, 404, 419, 429, 500], true)) {
                return null;
            }

            if ($status === 500 && config('app.debug')) {
                return null;
            }

            return Inertia::render('Error', [
                'status' => $status,
                'url' => $request->url(),
            ])
                ->toResponse($request)
                ->setStatusCode($status);
        });
    })->create();

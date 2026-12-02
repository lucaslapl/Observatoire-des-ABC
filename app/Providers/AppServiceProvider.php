<?php

namespace App\Providers;

use App\Models\Actualite;
use App\Models\AuditLog;
use App\Models\Commune;
use App\Models\Contribution;
use App\Models\Projet;
use App\Models\Verification;
use App\Observers\ApiCacheObserver;
use App\Policies\ActualitePolicy;
use App\Policies\ContributionPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(Contribution::class, ContributionPolicy::class);
        Gate::policy(Actualite::class, ActualitePolicy::class);

        // Anti brute-force sur /login : 5 essais/min par couple email+IP,
        // 20 essais/min par IP (distribué sur plusieurs emails).
        RateLimiter::for('login', fn ($request) => [
            Limit::perMinute(5)->by($request->input('email').'|'.$request->ip()),
            Limit::perMinute(20)->by($request->ip()),
        ]);

        // Inscription ouverte : 5 comptes/h par couple email+IP, 10/h par IP.
        RateLimiter::for('register', fn ($request) => [
            Limit::perHour(5)->by($request->input('email').'|'.$request->ip()),
            Limit::perHour(10)->by($request->ip()),
        ]);

        // Réinitialisation de mot de passe : 3 demandes/h par email+IP.
        RateLimiter::for('password-reset', fn ($request) => [
            Limit::perHour(3)->by($request->input('email').'|'.$request->ip()),
        ]);

        // Formulaire de contact : 3 messages/h par email+IP, 6/h par IP.
        RateLimiter::for('contact', fn ($request) => [
            Limit::perHour(3)->by($request->input('email').'|'.$request->ip()),
            Limit::perHour(6)->by($request->ip()),
        ]);

        // Proposition d'ABC manquant (inscrit vérifié) : 5/h par compte,
        // 15/h par IP (comptes multiples derrière une même adresse).
        RateLimiter::for('propositions', fn (Request $request) => [
            Limit::perHour(5)->by($request->user()->id ?? $request->ip()),
            Limit::perHour(15)->by($request->ip()),
        ]);

        // API publique v1 : accès ouvert sans clé, 60 requêtes/min par IP.
        RateLimiter::for('api-v1', fn (Request $request) => [
            Limit::perMinute((int) config('api.throttle_per_minute'))->by($request->ip()),
        ]);

        // Le cache applicatif de l'API v1 suit toute écriture sur les
        // données publiées (les traitements massifs invalident eux-mêmes).
        foreach ([Projet::class, Commune::class, Verification::class, Contribution::class, AuditLog::class] as $model) {
            $model::observe(ApiCacheObserver::class);
        }
    }
}

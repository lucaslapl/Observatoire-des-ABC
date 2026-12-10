<?php

use App\Http\Controllers\Admin\BackupController;
use App\Http\Controllers\Admin\CollectController;
use App\Http\Controllers\Admin\ContributionController as AdminContributionController;
use App\Http\Controllers\Admin\ProjetController as AdminProjetController;
use App\Http\Controllers\Admin\SitemapController as AdminSitemapController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\CommuneContourController;
use App\Http\Controllers\Api\ContributionAnonymeController;
use App\Http\Controllers\Api\ContributionController;
use App\Http\Controllers\Api\DiagController;
use App\Http\Controllers\Api\DocController;
use App\Http\Controllers\Api\GeoJsonController;
use App\Http\Controllers\Api\MetaController;
use App\Http\Controllers\Api\StatsController;
use App\Http\Controllers\Api\V1\CommunesController;
use App\Http\Controllers\Api\V1\DepartementsController;
use App\Http\Controllers\Api\V1\JournalController;
use App\Http\Controllers\Api\V1\PatrimoineController;
use App\Http\Controllers\Api\V1\ProjetsController;
use App\Http\Controllers\Api\V1\RegionsController;
use App\Http\Controllers\Api\V1\StatsController as StatsV1Controller;
use App\Http\Controllers\Api\VerificationController;
use App\Http\Middleware\CacheApiResponse;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API publique v1 (lecture seule, Licence Ouverte 2.0)
|--------------------------------------------------------------------------
|
| Réutilisation ouverte par des tiers : sites, collectivités, recherche.
| Hors groupe « web » : pas de session ni de cookies. Toutes les
| réponses GET sont mises en cache (CacheApiResponse) et servies avec
| ETag + Cache-Control (304 sur If-None-Match). Throttling par IP
| (limiter « api-v1 », 60 req/min). CORS ouvert (config/cors.php).
| Le pool PHP-FPM dédié de la stack Docker route /api/v1/ (docker/php).
|
| Aucune donnée personnelle n'est exposée : le travail humain est
| crédité collectivement (« les contributeurs de l'Observatoire »).
*/
Route::prefix('v1')
    ->name('api.v1.')
    ->middleware(['throttle:api-v1', CacheApiResponse::class])
    ->group(function () {
        Route::get('/projets', [ProjetsController::class, 'index'])->name('projets.index');
        Route::get('/projets/{id}', [ProjetsController::class, 'show'])->name('projets.show');
        Route::get('/communes/{code}', [CommunesController::class, 'show'])->name('communes.show');
        Route::get('/departements/{code}', [DepartementsController::class, 'show'])->name('departements.show');
        Route::get('/regions/{code}', [RegionsController::class, 'show'])->name('regions.show');
        Route::get('/journal', [JournalController::class, 'index'])->name('journal.index');
        Route::get('/stats', [StatsV1Controller::class, 'index'])->name('stats.index');

        // Patrimoine écologique INPN : additif, même périmètre éditorial
        // que le site (zonages touchant au moins une commune ABC),
        // attribution MNHN sur chaque réponse (les données INPN ne sont
        // pas sous Licence Ouverte Etalab).
        Route::get('/communes/{code}/patrimoine', [PatrimoineController::class, 'commune'])
            ->name('patrimoine.commune');
        Route::get('/patrimoine/znieff', [PatrimoineController::class, 'znieffListing'])
            ->name('patrimoine.znieff.liste');
        Route::get('/patrimoine/znieff/{id}', [PatrimoineController::class, 'znieffShow'])
            ->where('id', '[0-9]{6,12}')->name('patrimoine.znieff.show');
        Route::get('/patrimoine/natura', [PatrimoineController::class, 'naturaListing'])
            ->name('patrimoine.natura.liste');
        Route::get('/patrimoine/natura/{sitecode}', [PatrimoineController::class, 'naturaShow'])
            ->where('sitecode', 'FR[0-9A-Z]{7}')->name('patrimoine.natura.show');
    });

// Documentation OpenAPI (HTML généré + spécification), hors throttling :
// pages statiques servies par DocController depuis public/docs.
Route::get('/doc', [DocController::class, 'show'])->name('api.doc');
Route::get('/doc/openapi.yaml', [DocController::class, 'spec'])->name('api.doc.openapi');

/*
|--------------------------------------------------------------------------
| Routes API (mêmes contrats que l'ancien serveur Node)
|--------------------------------------------------------------------------
*/

Route::middleware('web')->group(function () {

    Route::get('/abc.geojson', [GeoJsonController::class, 'index']);
    // Contour GeoJSON d'une commune pour la mini-carte des fiches ABC
    // (cache serveur dans geo_cache, une requête amont par code INSEE).
    Route::get('/communes/{code}/contour', [CommuneContourController::class, 'show'])
        ->where('code', '[0-9A-Za-z]{2,5}')
        ->middleware('throttle:60,1')
        ->name('communes.contour');
    // Tous les contours du périmètre d'un ABC en une requête (mini-carte
    // des fiches) : cache serveur d'abord, pool de 12 pour les manquants.
    Route::get('/projets/{id}/contours', [CommuneContourController::class, 'projet'])
        ->middleware('throttle:30,1')
        ->name('projets.contours');
    Route::get('/meta', [MetaController::class, 'index']);
    Route::get('/stats', [StatsController::class, 'index']);
    Route::get('/diag', [DiagController::class, 'index']);
    Route::get('/verifications', [VerificationController::class, 'show']);

    Route::get('/contributions', [ContributionController::class, 'index']);
    // Limite « par minute » (limiter « contributions ») et non par heure :
    // un contributeur actif applique facilement plus de 10 corrections/heure.
    Route::post('/contributions', [ContributionController::class, 'store'])
        ->middleware(['auth', 'verified', 'throttle:contributions']);

    // Canal anonyme : tout visiteur sans compte peut proposer une
    // correction, mise en file et publiée uniquement après validation
    // par un admin ou modérateur (liste fermée de champs, source
    // obligatoire, anti-spam sans service tiers). Le défi captcha est
    // signé en HMAC, sans état serveur ni donnée collectée.
    Route::get('/contributions-anonymes/challenge', [ContributionAnonymeController::class, 'challenge'])
        ->middleware('throttle:60,1')
        ->name('contributions-anonymes.challenge');
    Route::post('/contributions-anonymes', [ContributionAnonymeController::class, 'store'])
        ->middleware('throttle:contributions-anonymes');

    // Modération a posteriori : les contributions sont publiées
    // immédiatement par leurs auteurs ; admin et modérateurs peuvent les
    // retirer (rollback) ou les corriger après publication. Les
    // propositions anonymes, elles, attendent une validation (valider)
    // ou un refus motivé (refuser) avant publication.
    Route::middleware(['auth', 'role:admin|moderateur'])->group(function () {
        Route::post('/verifications', [VerificationController::class, 'store']);
        Route::get('/admin/contributions', [AdminContributionController::class, 'index']);
        Route::post('/admin/contributions/{id}/valider', [AdminContributionController::class, 'valider']);
        Route::post('/admin/contributions/{id}/refuser', [AdminContributionController::class, 'refuser']);
        Route::post('/admin/contributions/{id}/retirer', [AdminContributionController::class, 'retirer']);
        Route::post('/admin/contributions/{id}/modifier', [AdminContributionController::class, 'modifier']);
        // Le renommage change le slug (URL) du projet : ouvert aux
        // modérateurs (experts de confiance), comme les verdicts.
        Route::post('/admin/projets/{projet}/renommer', [AdminProjetController::class, 'renommer']);
    });

    // Maintenance : administrateurs uniquement.
    Route::middleware(['auth', 'role:admin'])->group(function () {
        Route::post('/admin/backup', [BackupController::class, 'store']);
        Route::post('/admin/collect', [CollectController::class, 'store']);
        // Régénération du sitemap (équivalent HTTP de abc:sitemap:flush).
        Route::post('/admin/sitemap/flush', [AdminSitemapController::class, 'store']);

        Route::delete('/admin/projets/{projet}', [AdminProjetController::class, 'destroy']);
        Route::post('/admin/projets/{projet}/fusion', [AdminProjetController::class, 'fusion']);
        Route::post('/admin/projets/{projet}/non-doublon', [AdminProjetController::class, 'nonDoublon']);
        Route::get('/admin/projets/recherche', [AdminProjetController::class, 'recherche']);
        Route::get('/admin/exclusions', [AdminProjetController::class, 'index']);
        Route::delete('/admin/exclusions/{projet}', [AdminProjetController::class, 'unexclude']);
        Route::get('/admin/exclusions/export', [AdminProjetController::class, 'export']);

        // Gestion du rôle modérateur (carte « Comptes ») : admin uniquement.
        Route::post('/admin/comptes/{user}/moderateur', [AdminUserController::class, 'promoteModerateur']);
        Route::delete('/admin/comptes/{user}/moderateur', [AdminUserController::class, 'demoteModerateur']);
    });

});

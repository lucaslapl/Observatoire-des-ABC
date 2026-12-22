<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Actualite;
use App\Services\MarkdownService;
use App\Services\SitemapService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class ActualiteController extends Controller
{
    public function __construct(
        private MarkdownService $markdown,
        private SitemapService $sitemaps,
    ) {}

    /**
     * Aperçu du rendu Markdown, utilisé par l'éditeur de l'admin.
     * Même service que la page publique : l'aperçu est fidèle au rendu final.
     */
    public function preview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'contenu' => ['nullable', 'string'],
        ]);

        return response()->json([
            'html' => $this->markdown->toHtml($validated['contenu'] ?? ''),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'titre' => ['required', 'string', 'max:255'],
            'contenu' => ['required', 'string'],
            'statut' => ['required', 'in:publie,masque'],
            'date_publication' => ['nullable', 'date'],
        ]);

        Actualite::create([
            'titre' => $validated['titre'],
            'slug' => $this->slugUnique($validated['titre']),
            'contenu' => $validated['contenu'],
            'auteur_id' => $request->user()?->id,
            'statut' => $validated['statut'],
            'date_publication' => $validated['date_publication'] ?? now(),
        ]);

        $this->forgetCachedPages();

        return back();
    }

    public function update(Request $request, Actualite $actualite): RedirectResponse
    {
        $validated = $request->validate([
            'titre' => ['required', 'string', 'max:255'],
            'contenu' => ['required', 'string'],
            'statut' => ['required', 'in:publie,masque'],
            'date_publication' => ['nullable', 'date'],
        ]);

        $actualite->update([
            'titre' => $validated['titre'],
            'slug' => $this->slugUnique($validated['titre'], $actualite->id),
            'contenu' => $validated['contenu'],
            'statut' => $validated['statut'],
            'date_publication' => $validated['date_publication'] ?? now(),
        ]);

        $this->forgetCachedPages();

        return back();
    }

    public function destroy(Actualite $actualite): RedirectResponse
    {
        $actualite->delete();

        $this->forgetCachedPages();

        return back();
    }

    /**
     * M28 : slug unique et jamais vide. Deux actualités au même titre (ou
     * un renommage vers un titre existant) produisaient une violation de
     * la contrainte UNIQUE → 500 ; un titre sans caractères slugifiables
     * (emoji…) produisait un slug vide, article inaccessible. Suffixes
     * -2, -3… en excluant l'ID courant en mise à jour.
     */
    private function slugUnique(string $titre, ?int $ignoreId = null): string
    {
        $base = Str::slug($titre);
        if ($base === '') {
            $base = 'actualite';
        }

        $slug = $base;
        $n = 2;
        while (Actualite::query()
            ->where('slug', $slug)
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists()
        ) {
            $slug = $base.'-'.$n++;
        }

        return $slug;
    }

    /**
     * Le sitemap et le flux Atom listent les actualités mais sont servis
     * depuis un cache : sans invalidation, une publication ne serait
     * visible qu'à l'expiration (12 h / 1 h).
     *
     * M27 : oublier la clé ACTIVE (version + epoch courant) et les clés
     * héritées — avant, seule la clé légacy « abc:sitemap » était oubliée
     * alors que le sitemap servi utilise « abc:sitemap:v2:<epoch> ».
     * (L'actualite étant observée par ApiCacheObserver, l'epoch bouge de
     * toute façon ; ce forget rend l'invalidation immédiate.)
     */
    private function forgetCachedPages(): void
    {
        Cache::forget(SitemapService::CACHE_KEY);
        foreach (SitemapService::LEGACY_CACHE_KEYS as $key) {
            Cache::forget($key);
        }
        Cache::forget($this->sitemaps->cleCourante());
        Cache::forget('abc:feed');
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Contribution;
use App\Services\ContributionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ContributionController extends Controller
{
    public function index(): array
    {
        $rows = Contribution::query()
            ->leftJoin('projets', 'projets.id', '=', 'contributions.projet_id')
            ->leftJoin('verifications', 'verifications.projet_id', '=', 'contributions.projet_id')
            ->select([
                'contributions.*',
                'projets.nom as projet_nom',
                'projets.structure_porteuse',
                'verifications.etat as verif_etat',
                'verifications.note as verif_note',
                'verifications.lien as verif_lien',
            ])
            ->orderByDesc('contributions.created_at')
            ->get();

        return ['contributions' => $rows];
    }

    public function retirer(ContributionService $service, int $id): JsonResponse
    {
        $result = $service->revertContribution($id, Auth::user()->name);
        if (! $result['ok']) {
            return response()->json(['error' => $result['error']], 400);
        }

        // Message informatif du retrait, quand le service en produit un
        // (ex. exclusion levée par le retrait d'un signalement).
        return response()->json(['ok' => true, 'message' => $result['message'] ?? null]);
    }

    /**
     * Corrige une contribution publiée (types simples) : le payload est
     * remplacé et l'effet recalculé depuis l'état courant de la fiche.
     * Les champs absents du type sont recopiés du payload d'origine pour
     * qu'une édition partielle ne les efface pas.
     */
    public function modifier(Request $request, ContributionService $service, int $id): JsonResponse
    {
        $contribution = Contribution::find($id);
        if (! $contribution) {
            return response()->json(['error' => 'Contribution introuvable'], 404);
        }

        $validated = $request->validate([
            'statut_suggere' => ['sometimes', Rule::in(['termine', 'en_cours', 'va_debuter', 'inconnu'])],
            'annee_debut_suggeree' => ['sometimes', 'integer', 'min:1990', 'max:2040'],
            'annee_fin_suggeree' => ['sometimes', 'integer', 'min:1990', 'max:2040'],
            'structure_porteuse' => ['sometimes', 'string', 'max:300'],
            'note' => ['sometimes', 'string', 'max:2000'],
            'lien' => ['sometimes', 'string', 'max:500'],
            'texte' => ['sometimes', 'string', 'max:2000'],
            'source' => ['sometimes', 'string', 'max:500'],
            'commentaire' => ['sometimes', 'string', 'max:1000'],
        ]);

        $payload = ContributionService::payloadFromInput($validated);
        if ($payload === []) {
            throw ValidationException::withMessages([
                'payload' => ['Rien à modifier : corrigez au moins un champ du formulaire.'],
            ]);
        }

        // Champs essentiels du type absents de l'édition : conservés tels
        // quels (le formulaire du panneau les préremplit, mais une édition
        // partielle ne doit rien perdre).
        $ancien = $service->payloadArray($contribution);
        foreach ($this->champsEssentiels((string) $contribution->type) as $champ) {
            if (! isset($payload[$champ]) && isset($ancien[$champ])) {
                $payload[$champ] = (string) $ancien[$champ];
            }
        }

        $result = $service->modifierContribution(
            $id,
            Auth::user()->name,
            $payload,
            $validated['commentaire'] ?? null,
        );
        if (! $result['ok']) {
            return response()->json(['error' => $result['error']], 422);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Champs qu'une édition partielle ne doit jamais faire disparaître.
     *
     * @return array<int, string>
     */
    private function champsEssentiels(string $type): array
    {
        return match ($type) {
            'statut' => ['statut_suggere', 'source'],
            'date_debut' => ['annee_debut_suggeree', 'source'],
            'structure_porteuse' => ['structure_porteuse', 'source'],
            'note' => ['note'],
            'lien' => ['lien'],
            'autre' => ['texte'],
            default => [],
        };
    }
}

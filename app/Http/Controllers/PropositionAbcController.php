<?php

namespace App\Http\Controllers;

use App\Models\Contribution;
use App\Models\Projet;
use App\Services\ContributionService;
use App\Services\ProjectIdService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Proposition d'un ABC absent des données officielles : formulaire réservé
 * aux inscrits vérifiés, modéré comme toute contribution (type
 * « nouveau_projet »). Le projet n'est créé qu'au moment de la validation
 * par la modération (ContributionService::applyNouveauProjet).
 */
class PropositionAbcController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('ProposerAbc');
    }

    public function store(Request $request, ProjectIdService $ids): RedirectResponse
    {
        $validated = $request->validate([
            'nom' => ['required', 'string', 'min:5', 'max:300'],
            'structure_porteuse' => ['nullable', 'string', 'max:300'],
            'statut_suggere' => ['required', Rule::in(['termine', 'en_cours', 'va_debuter'])],
            'annee_debut_suggeree' => ['nullable', 'integer', 'min:1990', 'max:2040'],
            'annee_fin_suggeree' => ['nullable', 'integer', 'min:1990', 'max:2040'],
            'communes' => ['required', 'array', 'min:1', 'max:50'],
            // Codes INSEE : métropole (« 34xxx ») et Corse (« 2Axxx »/« 2Bxxx »).
            'communes.*.code' => ['required', 'distinct', 'regex:/^([013-9]\d|2[AB])\d{3}$/'],
            'communes.*.nom' => ['nullable', 'string', 'max:100'],
            'lien' => ['required', 'string', 'max:500', 'url'],
            'commentaire' => ['nullable', 'string', 'max:2000'],
            'accepte_licence' => ['accepted'],
        ]);

        $nom = trim($validated['nom']);
        $structure = isset($validated['structure_porteuse']) && $validated['structure_porteuse'] !== ''
            ? $validated['structure_porteuse']
            : null;

        if ($ids->estNomGenerique($nom)) {
            throw ValidationException::withMessages([
                'nom' => ['Ce nom désigne la démarche ABC elle-même et non un projet précis : '.
                    'précisez la commune ou le territoire (ex. « ABC de Saint-Mathieu »).'],
            ]);
        }

        $id = $ids->projetId(
            $nom,
            $structure,
            $validated['annee_debut_suggeree'] ?? null,
        );

        if ($existant = Projet::whereKey($id)->first()) {
            throw ValidationException::withMessages([
                'nom' => ["Cet ABC figure déjà dans l'Observatoire (fiche « {$existant->nom} »). ".
                    'Vous pouvez la compléter depuis sa page, sans en proposer un nouveau.'],
            ]);
        }

        $enAttente = Contribution::query()
            ->where('user_id', $request->user()->id)
            ->where('type', 'nouveau_projet')
            ->where('statut', 'en_attente')
            ->count();
        if ($enAttente >= ContributionService::MAX_PROPOSITIONS_EN_ATTENTE) {
            throw ValidationException::withMessages([
                'nom' => ['Vous avez déjà '.ContributionService::MAX_PROPOSITIONS_EN_ATTENTE.
                    ' propositions en attente de modération : elles seront traitées avant de pouvoir en déposer d\'autres.'],
            ]);
        }

        $payload = [
            'nom' => $nom,
            'structure_porteuse' => $structure,
            'statut_suggere' => $validated['statut_suggere'],
            'communes' => array_values($validated['communes']),
            'lien' => $validated['lien'],
            'projet_id_calcule' => $id,
        ];
        foreach (['annee_debut_suggeree', 'annee_fin_suggeree'] as $key) {
            if (! empty($validated[$key])) {
                $payload[$key] = (string) $validated[$key];
            }
        }

        Contribution::create([
            // Nullable : le projet n'existe pas encore, il sera créé (et
            // rattaché) au moment de la validation par la modération.
            'projet_id' => null,
            'user_id' => $request->user()->id,
            'type' => 'nouveau_projet',
            'payload_json' => $payload,
            'commentaire' => $validated['commentaire'] ?? null,
            'licence_acceptee' => true,
            'ip' => $request->ip(),
            'user_agent' => mb_substr($request->userAgent() ?? '', 0, 200),
        ]);

        return redirect()->route('proposer-abc')->with(
            'success',
            'Merci ! Votre proposition a bien été enregistrée : elle sera examinée par la modération avant publication sur la carte.'
        );
    }
}

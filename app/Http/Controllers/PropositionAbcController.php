<?php

namespace App\Http\Controllers;

use App\Exceptions\PublicationContributionRefusee;
use App\Models\Contribution;
use App\Models\Projet;
use App\Services\AnomalyService;
use App\Services\ContributionService;
use App\Services\GeocodeService;
use App\Services\ProjectIdService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Proposition d'un ABC absent des données officielles : formulaire réservé
 * aux inscrits vérifiés, publié immédiatement (type « nouveau_projet »,
 * modération a posteriori). Le projet (communes, verdict) est créé dès la
 * soumission (ContributionService::applyNouveauProjet) et apparaît sur la
 * carte ; un admin ou modérateur peut le retirer depuis le panneau
 * d'administration s'il ne respecte pas les règles.
 */
class PropositionAbcController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('ProposerAbc');
    }

    public function store(Request $request, ProjectIdService $ids, GeocodeService $geocode, AnomalyService $anomalies, ContributionService $service): RedirectResponse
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
            // « url » seul accepterait javascript: ou data: : on exige
            // explicitement un schéma http/https (le lien devient cliquable).
            'lien' => ['required', 'string', 'max:500', function (string $attribute, mixed $value, \Closure $fail) {
                if (! ContributionService::urlHttpValide($value)) {
                    $fail('Le lien doit être une URL valide en http ou https.');
                }
            }],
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

        // Plafond glissant anti-spam : sans file de modération, un compte ne
        // peut pas créer un nombre illimité de fiches d'un coup — seules les
        // propositions des 7 derniers jours comptent.
        $recentes = Contribution::query()
            ->where('user_id', $request->user()->id)
            ->where('type', 'nouveau_projet')
            ->where('created_at', '>=', now()->subDays(7))
            ->count();
        if ($recentes >= ContributionService::MAX_PROPOSITIONS_7J) {
            throw ValidationException::withMessages([
                'nom' => ['Vous avez déjà proposé '.ContributionService::MAX_PROPOSITIONS_7J
                    .' ABC ces 7 derniers jours : reprenez dans quelques jours pour en proposer d\'autres.'],
            ]);
        }

        // Cohérence géographique des communes proposées (même seuil que la
        // détection d'anomalie du collect) : une commune très éloignée des
        // autres est presque toujours un homonyme mal choisi (même nom,
        // autre département). M24 : un code inconnu du référentiel (vraie
        // 404) fait refuser la proposition ; une indisponibilité amont
        // (429/5xx/réseau) avorte sans écriture — dans les deux cas rien
        // n'a encore été écrit à ce stade.
        $points = [];
        $noms = [];
        foreach ($validated['communes'] as $commune) {
            $detail = $geocode->communeDetail((string) $commune['code']);
            if ($detail['statut'] === 'inconnu') {
                throw ValidationException::withMessages([
                    'communes' => ["Le code INSEE {$commune['code']} est inconnu du référentiel géographique "
                        .'français : vérifiez le code de la commune (ex. 34087 pour Montpellier).'],
                ]);
            }
            if ($detail['statut'] === 'indisponible') {
                throw ValidationException::withMessages([
                    'communes' => ['Le service de géocodage est momentanément indisponible : '
                        .'rien n\'a été enregistré, réessayez dans quelques instants.'],
                ]);
            }
            if ((float) $detail['lat'] === 0.0 && (float) $detail['lon'] === 0.0) {
                continue; // territoire sans centre (outre-mer) : non jugée ici
            }
            $points[] = ['lat' => (float) $detail['lat'], 'lon' => (float) $detail['lon']];
            $noms[] = ($detail['nom'] ?? $commune['nom'] ?? $commune['code'])." ({$commune['code']})";
        }
        $hors = $anomalies->outliersParmiPoints($points);
        if ($hors !== []) {
            $details = [];
            foreach ($hors as $i => $km) {
                $details[] = "{$noms[$i]} à environ {$km} km des autres communes proposées";
            }
            throw ValidationException::withMessages([
                'communes' => ['Ajout impossible : '.implode(' ; ', $details)
                    .'. Une commune aussi éloignée est presque toujours un homonyme mal choisi '
                    ."(même nom, autre département). Si l'ABC couvre réellement un aussi vaste territoire, "
                    .'décrivez-le via le formulaire de contact : un administrateur l\'étudiera.'],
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

        // M19 : création de la contribution ET application dans UNE
        // transaction — un échec (refus métier ou exception) annule tout,
        // y compris la ligne de contribution (avant : elle restait
        // « en_attente » orpheline, ou des écritures partielles persistaient
        // en cas d'exception). Les appels HTTP de géocodage sont déjà faits
        // en amont (contrôle de cohérence + préchargement du service).
        try {
            DB::transaction(function () use ($request, $payload, $validated, $service): void {
                $contribution = Contribution::create([
                    // Nullable : le projet n'existe pas encore, il est créé (et
                    // rattaché) juste en dessous, dès la soumission.
                    'projet_id' => null,
                    'user_id' => $request->user()->id,
                    'type' => 'nouveau_projet',
                    'payload_json' => $payload,
                    'commentaire' => $validated['commentaire'] ?? null,
                    'licence_acceptee' => true,
                    'ip' => $request->ip(),
                    'user_agent' => mb_substr($request->userAgent() ?? '', 0, 200),
                ]);

                // Publication directe (modération a posteriori) : le projet,
                // ses communes (géocodées) et son verdict initial sont créés
                // immédiatement — la fiche apparaît sur la carte.
                $result = $service->applyContribution($contribution->id, $request->user()->name);
                if (! ($result['ok'] ?? false)) {
                    throw new PublicationContributionRefusee(
                        $result['error'] ?? "une erreur inattendue s'est produite."
                    );
                }
            });
        } catch (PublicationContributionRefusee $e) {
            return redirect()->route('proposer-abc')->with(
                'error',
                'Votre proposition n\'a pas pu être publiée : '.$e->getMessage()
            );
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('proposer-abc')->with(
                'error',
                'Votre proposition n\'a pas pu être publiée : une erreur inattendue s\'est produite. '
                .'Rien n\'a été enregistré, réessayez dans quelques instants.'
            );
        }

        return redirect()->route('proposer-abc')->with(
            'success',
            'Merci ! Votre proposition est publiée : l\'ABC apparaît immédiatement sur la carte. '
            .'La modération peut encore la corriger ou la retirer si elle ne respecte pas les règles.'
        );
    }
}

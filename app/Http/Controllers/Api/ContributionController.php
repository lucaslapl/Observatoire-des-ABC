<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\PublicationContributionRefusee;
use App\Http\Controllers\Controller;
use App\Models\Contribution;
use App\Models\Projet;
use App\Services\AnomalyService;
use App\Services\ContributionService;
use App\Services\GeocodeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ContributionController extends Controller
{
    public function index(Request $request): array
    {
        // Endpoint public : toute contribution publiée (statut « validee »)
        // l'est immédiatement par son auteur (modération a posteriori) ; les
        // retraits restent visibles côté admin (panneau /admin).
        // M22 : seules les contributions dont la Licence Ouverte 2.0 a été
        // acceptée (ou les clients anciens sans la case, null) sont
        // exposées — une contribution enregistrée avec accepte_licence=false
        // ne doit jamais fuiter payload ni commentaire publiquement.
        $rows = Contribution::query()
            ->select('projet_id', 'type', 'payload_json', 'commentaire', 'created_at', 'statut')
            ->where('statut', 'validee')
            ->where(fn ($q) => $q->whereNull('licence_acceptee')->orWhere('licence_acceptee', true))
            ->orderByDesc('created_at')
            ->get();

        return ['contributions' => $rows];
    }

    public function store(Request $request, ContributionService $service, AnomalyService $anomalies, GeocodeService $geocode): JsonResponse
    {
        $validated = $request->validate([
            // projets.id est un string(1000) : les id legacy (slugs longs)
            // dépassent largement 120 caractères.
            'projet_id' => ['required', 'string', 'max:1000'],
            'type' => ['required', Rule::in(ContributionService::CONTRIBUTION_TYPES)],
            'statut_suggere' => ['sometimes', Rule::in(['termine', 'en_cours', 'va_debuter', 'inconnu'])],
            'annee_debut_suggeree' => ['sometimes', 'integer', 'min:1990', 'max:2040'],
            'annee_fin_suggeree' => ['sometimes', 'integer', 'min:1990', 'max:2040'],
            'structure_porteuse' => ['sometimes', 'string', 'max:300'],
            'note' => ['sometimes', 'string', 'max:2000'],
            'lien' => ['sometimes', 'string', 'max:500', function (string $attribute, mixed $value, \Closure $fail) {
                // Scheme http/https uniquement : la règle « url » seule
                // accepterait javascript: ou data:, rendus cliquables ensuite.
                if (! ContributionService::urlHttpValide($value)) {
                    $fail('Le lien doit être une URL valide en http ou https.');
                }
            }],
            'texte' => ['sometimes', 'string', 'max:2000'],
            'source' => ['sometimes', 'string', 'max:500'],
            'commentaire' => ['sometimes', 'string', 'max:1000'],
            // Corrections du périmètre géographique : codes INSEE, métropole
            // (« 34xxx ») et Corse (« 2Axxx »/« 2Bxxx »), comme /proposer-abc.
            'communes' => ['sometimes', 'array', 'min:1', 'max:20'],
            'communes.*.code' => ['required', 'distinct', 'regex:/^([013-9]\d|2[AB])\d{3}$/'],
            'communes.*.nom' => ['nullable', 'string', 'max:100'],
            'codes' => ['sometimes', 'array', 'min:1', 'max:20'],
            'codes.*' => ['distinct', 'regex:/^([013-9]\d|2[AB])\d{3}$/'],
            // Acceptation explicite de la publication sous Licence Ouverte
            // 2.0 (case à cocher du formulaire). Optionnelle pour ne pas
            // casser les clients anciens (absente = null, tracée comme
            // telle) ; M22 : une valeur fausse est REFUSÉE explicitement —
            // enregistrer « false » puis l'ignorer contredirait la base
            // légale de la rediffusion.
            'accepte_licence' => ['sometimes', 'accepted'],
        ]);

        if (! Projet::whereKey($validated['projet_id'])->exists()) {
            return response()->json(['error' => 'Projet introuvable'], 404);
        }

        // Les propositions d'ABC manquants (type nouveau_projet) passent par
        // le formulaire dédié /proposer-abc : ici, elles n'ont pas de projet
        // existant à corriger.
        if ($validated['type'] === 'nouveau_projet') {
            return response()->json(['error' => 'Les propositions de nouvel ABC passent par le formulaire /proposer-abc'], 422);
        }

        // Un signalement « cet ABC n'existe pas » fait disparaître la fiche :
        // il exige une justification qui étaye la vérification.
        if ($validated['type'] === 'signalement_inexistant'
            && mb_strlen(trim((string) ($validated['texte'] ?? ''))) < 20
        ) {
            throw ValidationException::withMessages([
                'texte' => ["Décrivez pourquoi cet ABC n'existe pas (20 caractères minimum) : ".
                    'la fiche sera supprimée immédiatement, la modération contrôlera a posteriori.'],
            ]);
        }

        // Source obligatoire pour les corrections factuelles (dates, statut) :
        // publiées immédiatement, elles doivent être vérifiables par la
        // modération comme par n'importe quel visiteur. Pas pour un « statut
        // inconnu » : on affirme justement ne pas avoir pu déterminer le
        // statut, aucune source ne le confirmerait.
        if (in_array($validated['type'], ['statut', 'date_debut'], true)
            && empty($validated['source'])
            && ($validated['statut_suggere'] ?? null) !== 'inconnu'
        ) {
            throw ValidationException::withMessages([
                'source' => ['Une source est obligatoire pour ce type de correction : '.
                    'indiquez la page ou le document qui la confirme.'],
            ]);
        }

        // Renseigner une structure porteuse manquante est une correction
        // factuelle comme les dates ou le statut : la valeur doit rester
        // vérifiable (source obligatoire).
        if ($validated['type'] === 'structure_porteuse') {
            if (mb_strlen(trim((string) ($validated['structure_porteuse'] ?? ''))) < 3) {
                throw ValidationException::withMessages([
                    'structure_porteuse' => ['Indiquez la structure porteuse de cet ABC '.
                        '(commune, communauté de communes, association…).'],
                ]);
            }
            if (empty($validated['source'])) {
                throw ValidationException::withMessages([
                    'source' => ['Une source est obligatoire pour ce type de correction : '.
                        'indiquez la page ou le document qui la confirme.'],
                ]);
            }
        }

        // M21 : contenu obligatoire par type — miroir du canal anonyme.
        // Une contribution vide ne doit jamais être publiée : effet nul,
        // ou destructeur pour date_debut (la ligne « Dates confirmées »
        // serait effacée sans remplacement) alors que la contribution
        // serait marquée « validee ».
        $champRequis = [
            'statut' => 'statut_suggere',
            'date_debut' => 'annee_debut_suggeree',
            'lien' => 'lien',
            'note' => 'note',
            'autre' => 'texte',
        ][$validated['type']] ?? null;
        if ($champRequis !== null
            && mb_strlen(trim((string) ($validated[$champRequis] ?? ''))) === 0
        ) {
            throw ValidationException::withMessages([
                $champRequis => ['Ce champ est obligatoire pour ce type de correction.'],
            ]);
        }

        // M21 : cohérence des années avant toute écriture.
        if (isset($validated['annee_debut_suggeree'], $validated['annee_fin_suggeree'])
            && (int) $validated['annee_fin_suggeree'] < (int) $validated['annee_debut_suggeree']
        ) {
            throw ValidationException::withMessages([
                'annee_fin_suggeree' => ["L'année de fin doit être postérieure ou égale à l'année de début."],
            ]);
        }

        // Ajout / retrait de communes : le payload doit porter les codes.
        if ($validated['type'] === 'commune_ajout' && empty($validated['communes'])) {
            throw ValidationException::withMessages([
                'communes' => ['Sélectionnez au moins une commune à ajouter au périmètre.'],
            ]);
        }
        if ($validated['type'] === 'commune_retrait' && empty($validated['codes'])) {
            throw ValidationException::withMessages([
                'codes' => ['Sélectionnez au moins une commune à retirer du périmètre.'],
            ]);
        }

        // Garde-fou d'anomalie géographique (commune_ajout) : une commune
        // très éloignée du périmètre est presque toujours un homonyme mal
        // choisi — même seuil que la détection des sources officielles. Le
        // code « anomalie_distance » permet au front de proposer le
        // formulaire de contact (territoire réellement étendu).
        // M24 : un code inconnu du référentiel (vraie 404) est refusé ;
        // une indisponibilité amont (429/5xx/réseau) avorte en 503 sans
        // aucune écriture.
        if ($validated['type'] === 'commune_ajout') {
            $loin = [];
            foreach ($validated['communes'] as $commune) {
                $detail = $geocode->communeDetail((string) $commune['code']);
                if ($detail['statut'] === 'inconnu') {
                    return response()->json([
                        'error' => "Le code INSEE {$commune['code']} est inconnu du référentiel géographique français : ajout refusé.",
                    ], 422);
                }
                if ($detail['statut'] === 'indisponible') {
                    return response()->json([
                        'error' => 'Le service de géocodage est momentanément indisponible : rien n\'a été enregistré, réessayez dans quelques instants.',
                    ], 503);
                }
                if ((float) $detail['lat'] === 0.0 && (float) $detail['lon'] === 0.0) {
                    continue; // territoire sans centre : non jugée ici
                }
                $d = $anomalies->distanceHorsPerimetre(
                    $validated['projet_id'],
                    (float) $detail['lat'],
                    (float) $detail['lon'],
                );
                if ($d !== null) {
                    $loin[] = $commune['nom'] ?? ($detail['nom'] ?? $commune['code'])
                        ." ({$commune['code']}, {$d} km)";
                }
            }
            if ($loin !== []) {
                return response()->json([
                    'error' => 'Ajout impossible : '.implode(' ; ', $loin)
                        ." — trop éloignée(s) du périmètre de cet ABC. Si l'ABC couvre réellement ce territoire, décrivez-le via le formulaire de contact.",
                    'code' => 'anomalie_distance',
                ], 422);
            }
        }

        $payload = ContributionService::payloadFromInput($validated);

        // M19 : création de la contribution ET application dans UNE
        // transaction — un refus métier ou une exception annule tout,
        // y compris la ligne de contribution (avant : une exception
        // laissait une contribution « en_attente » orpheline et des
        // écritures partielles persistées). Les appels HTTP de géocodage
        // sont déjà faits en amont (garde-fou d'anomalie + préchargement
        // du service).
        try {
            $publiee = DB::transaction(function () use ($request, $validated, $payload, $service): array {
                $contribution = Contribution::create([
                    'projet_id' => $validated['projet_id'],
                    'user_id' => $request->user()?->id,
                    'type' => $validated['type'],
                    'payload_json' => $payload,
                    'commentaire' => $validated['commentaire'] ?? null,
                    // Base légale de la rediffusion des corrections validées
                    // (API publique, exports) : null = client ancien sans la case.
                    'licence_acceptee' => array_key_exists('accepte_licence', $validated)
                        ? (bool) $validated['accepte_licence']
                        : null,
                    'ip' => $request->ip(),
                    'user_agent' => mb_substr($request->userAgent() ?? '', 0, 200),
                ]);

                // Publication directe (modération a posteriori) : la correction
                // de tout compte vérifié est appliquée immédiatement, via le
                // même pipeline que l'ancienne validation manuelle du panneau
                // d'admin (effet sur la fiche + journal d'audit, réversible par
                // « retirer »).
                $result = $service->applyContribution($contribution->id, $request->user()->name);
                if (! ($result['ok'] ?? false)) {
                    throw new PublicationContributionRefusee(
                        $result['error'] ?? "La correction n'a pas pu être appliquée au projet."
                    );
                }
                unset($result['ok']);

                return ['id' => $contribution->id, 'result' => $result];
            });
        } catch (PublicationContributionRefusee $e) {
            // Refus métier : rien n'est publié ni conservé, le message
            // d'erreur est celui du service.
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'error' => "La correction n'a pas pu être publiée : une erreur inattendue s'est produite. "
                    .'Rien n\'a été enregistré, réessayez.',
            ], 500);
        }

        return response()->json(['ok' => true, 'id' => $publiee['id'], 'publiee' => true] + $publiee['result'], 201);
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Projet;
use App\Services\ContributionAnonymeService;
use App\Services\ContributionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Canal de contribution anonyme : proposition de correction sans compte,
 * mise en file et publiée uniquement après validation par un admin ou
 * modérateur. Les comptes vérifiés restent sur POST /api/contributions
 * (publication immédiate, modération a posteriori) — comportement
 * inchangé.
 *
 * Anti-spam sans service tiers : plafond 20 propositions / 7 jours par
 * IP hashée, honeypot, temps de remplissage minimal, défi anti-spam à
 * usage unique stocké côté serveur (M1 : la réponse n'est plus déductible
 * de la réponse HTTP), contrôle de la source, limites de longueur,
 * throttling applicatif (limiter « contributions-anonymes »).
 */
class ContributionAnonymeController extends Controller
{
    /**
     * Défi anti-spam : question dont la réponse n'est pas déductible de la
     * réponse HTTP, stockée côté serveur sous un jeton à usage unique.
     */
    public function challenge(ContributionAnonymeService $service): JsonResponse
    {
        return response()->json($service->challenge());
    }

    public function store(Request $request, ContributionAnonymeService $service, ContributionService $contributions): JsonResponse
    {
        // Honeypot : toute valeur dans le champ caché = robot. Rejet
        // silencieux — réponse identique à un succès, rien n'est stocké —
        // pour ne donner aucun signal ni provoquer de nouvelle tentative.
        if (trim((string) $request->input('site_web')) !== '') {
            return response()->json([
                'ok' => true,
                'reference' => 'A-'.strtoupper(Str::random(6)),
                'suivi' => '/contributions/suivi/'.Str::random(48),
            ], 201);
        }

        $validated = $request->validate([
            'projet_id' => ['required', 'string', 'max:1000'],
            // Liste fermée des champs correctibles sans compte : règle
            // serveur. Création d'ABC, note libre, signalement « n'existe
            // pas » — et a fortiori patrimoine INPN, actualités,
            // financements — sont hors du canal anonyme.
            'type' => ['required', Rule::in(ContributionAnonymeService::TYPES_ANONYMES)],
            'statut_suggere' => ['sometimes', Rule::in(['termine', 'en_cours', 'va_debuter', 'inconnu'])],
            'annee_debut_suggeree' => ['sometimes', 'integer', 'min:1990', 'max:2040'],
            'annee_fin_suggeree' => ['sometimes', 'integer', 'min:1990', 'max:2040'],
            'structure_porteuse' => ['sometimes', 'string', 'max:300'],
            'lien' => ['sometimes', 'string', 'max:500', function (string $attribute, mixed $value, \Closure $fail) {
                if (! ContributionService::urlHttpValide($value)) {
                    $fail('Le lien doit être une URL valide en http ou https.');
                }
            }],
            'communes' => ['sometimes', 'array', 'min:1', 'max:20'],
            'communes.*.code' => ['required', 'distinct', 'regex:/^([013-9]\d|2[AB])\d{3}$/'],
            'communes.*.nom' => ['nullable', 'string', 'max:100'],
            'codes' => ['sometimes', 'array', 'min:1', 'max:20'],
            'codes.*' => ['distinct', 'regex:/^([013-9]\d|2[AB])\d{3}$/'],
            // Source obligatoire pour tout champ corrigé (règle du canal
            // anonyme), URL bien formée en http/https ou référence.
            'source' => ['required', 'string', 'max:500', function (string $attribute, mixed $value, \Closure $fail) {
                if (! ContributionAnonymeService::sourceValide((string) $value)) {
                    $fail('La source doit être une URL valide (http ou https) ou une référence claire.');
                }
            }],
            'commentaire' => ['sometimes', 'string', 'max:500'],
            // Compréhension du parcours de modération et clause LO 2.0.
            'compris_moderation' => ['accepted'],
            'accepte_licence' => ['accepted'],
            // Anti-spam : horodatage de chargement du formulaire et
            // défi à usage unique (jeton serveur + réponse textuelle).
            '_ts' => ['required', 'integer'],
            'captcha_token' => ['required', 'string', 'max:100'],
            'captcha_reponse' => ['required', 'string', 'max:100'],
        ]);

        if (! Projet::whereKey($validated['projet_id'])->exists()) {
            return response()->json(['error' => 'Projet introuvable'], 404);
        }

        // Temps de remplissage : une soumission trop rapide après
        // l'ouverture du formulaire est un robot.
        $ageSeconde = (int) round((now()->getTimestampMs() - (int) $validated['_ts']) / 1000);
        if ($ageSeconde < ContributionAnonymeService::DELAI_REMPLISSAGE_S) {
            throw ValidationException::withMessages([
                '_ts' => ['Formulaire soumis trop vite : prenez le temps de le remplir.'],
            ]);
        }

        // Défi anti-spam : jeton serveur connu, non expiré, à usage unique,
        // réponse normalisée acceptée (M1).
        if (! $service->captchaValide(
            (string) $validated['captcha_token'],
            (string) $validated['captcha_reponse'],
        )) {
            throw ValidationException::withMessages([
                'captcha_reponse' => ['Réponse anti-spam incorrecte ou expirée : réessayez.'],
            ]);
        }

        // Plafond anti-spam : 20 propositions anonymes sur 7 jours
        // glissants par IP hashée.
        $ipHash = ContributionAnonymeService::hashIp($request->ip());
        if ($service->plafondAtteint($ipHash)) {
            return response()->json([
                'error' => 'Trop de propositions envoyées depuis cette adresse ces 7 derniers jours : '
                    .'reprenez plus tard, ou créez un compte gratuit pour contribuer sans cette limite.',
            ], 429);
        }

        // Contrôles propres à chaque type de correction, miroir du canal
        // des inscrits vérifiés (valeur obligatoire, périmètre porté).
        if ($validated['type'] === 'statut' && empty($validated['statut_suggere'])) {
            throw ValidationException::withMessages([
                'statut_suggere' => ['Indiquez le statut constaté.'],
            ]);
        }
        if ($validated['type'] === 'date_debut' && empty($validated['annee_debut_suggeree'])) {
            throw ValidationException::withMessages([
                'annee_debut_suggeree' => ["Veuillez renseigner au moins l'année de début."],
            ]);
        }
        if ($validated['type'] === 'structure_porteuse'
            && mb_strlen(trim((string) ($validated['structure_porteuse'] ?? ''))) < 3
        ) {
            throw ValidationException::withMessages([
                'structure_porteuse' => ['Indiquez la structure porteuse de cet ABC (commune, communauté de communes, association…).'],
            ]);
        }
        if ($validated['type'] === 'lien' && empty($validated['lien'])) {
            throw ValidationException::withMessages([
                'lien' => ['Indiquez l\'URL de la page officielle du projet.'],
            ]);
        }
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

        $payload = ContributionService::payloadFromInput($validated);

        $contribution = $service->proposer(
            $validated['projet_id'],
            $validated['type'],
            $payload,
            isset($validated['commentaire']) && $validated['commentaire'] !== '' ? $validated['commentaire'] : null,
            $request->ip(),
            $request->userAgent(),
        );

        try {
            $service->notifierModerateurs($contribution);
        } catch (\Throwable $e) {
            // M2 : la proposition est DÉJÀ enregistrée (transaction
            // committée dans proposer()). Une panne SMTP ne doit pas
            // renvoyer une 500 au visiteur — qui réessaierait et créerait
            // des doublons. On journalise et on rend quand même le 201
            // avec la référence et le lien de suivi.
            Log::error('Notification des modérateurs en échec pour la proposition '.$contribution->reference.' : '.$e->getMessage());
        }

        return response()->json([
            'ok' => true,
            'reference' => $contribution->reference,
            'suivi' => '/contributions/suivi/'.$contribution->tracking_token,
        ], 201);
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Projet;
use App\Models\Verification;
use App\Services\ContributionService;
use App\Services\StatusService;
use App\Services\VerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class VerificationController extends Controller
{
    public function show(VerificationService $service): array
    {
        return $service->list();
    }

    public function store(Request $request, StatusService $status): JsonResponse
    {
        $validated = $request->validate([
            'projet_id' => ['required', 'string'],
            'etat' => ['required', 'string'],
            'note' => ['nullable', 'string'],
            'lien' => ['nullable', 'string', 'max:500', function (string $attribute, mixed $value, \Closure $fail) {
                // Scheme http/https uniquement : le lien de vérification
                // devient un href cliquable (fiche, popups, panneau admin).
                if ($value !== null && $value !== '' && ! ContributionService::urlHttpValide($value)) {
                    $fail('Le lien doit être une URL valide en http ou https.');
                }
            }],
            'annee_debut' => ['nullable', 'integer'],
            'annee_fin' => ['nullable', 'integer'],
            'statut_suggere' => ['nullable', Rule::in(['termine', 'en_cours', 'va_debuter', 'inconnu'])],
            'structure_porteuse' => ['nullable', 'string', 'max:300'],
        ]);

        // Correction de date avec statut constaté : le verdict devient celui
        // du statut observé (affiché sur la fiche et la carte via
        // statutDepuisVerification) au lieu de laisser le statut calculé.
        $etat = $validated['etat'];
        $statutConstate = $validated['statut_suggere'] ?? null;
        if ($etat === 'confirme_date' && $statutConstate !== null) {
            $etat = $status->verificationEtatPourStatut($statutConstate) ?? $etat;
        }

        // Un verdict de correction de date porte la ligne « Dates confirmées »
        // dans la note, comme les contributions validées : même affichage sur
        // la fiche, et même protection contre l'écrasement par le collect
        // (ProjetRepository). Une ligne antérieure est remplacée.
        $note = $validated['note'] ?? null;
        $debut = $validated['annee_debut'] ?? null;
        $fin = $validated['annee_fin'] ?? null;
        if ($validated['etat'] === 'confirme_date' && $debut !== null) {
            $note = ContributionService::retirerLigneDates($note);
            $ligne = $fin ? "{$debut}–{$fin}" : (string) $debut;
            $note = $note !== null ? "{$note}\n— Dates confirmées : {$ligne}" : "Dates confirmées : {$ligne}";
        }

        $user = $request->user();

        // Transaction + verrous pessimistes (M10) : deux verdicts simultanés
        // sur le même projet sont sérialisés et le second lit l'état
        // réellement commité. Un verdict identique à l'état courant (double
        // clic, double envoi) ne réécrit rien et ne duplique pas l'audit.
        return DB::transaction(function () use ($validated, $etat, $note, $user) {
            $projetId = $validated['projet_id'];
            $projet = Projet::whereKey($projetId)->lockForUpdate()->first();
            if (! $projet) {
                return response()->json(['error' => 'Projet introuvable.'], 404);
            }
            $verification = Verification::where('projet_id', $projetId)->lockForUpdate()->first();

            // Les années ne sont envoyées que pour une correction de date.
            $anneesEnvoyees = $validated['etat'] === 'confirme_date'
                && (array_key_exists('annee_debut', $validated) || array_key_exists('annee_fin', $validated));

            // Structure porteuse renseignée manuellement (registre OFB
            // incomplet) : appliquée au projet, et tracée dans note_auto par
            // la ligne « Structure porteuse confirmée : … » — ce marqueur
            // protège la valeur contre l'écrasement par le collect
            // (ProjetRepository) tout en restant invisible publiquement. Une
            // ligne antérieure est remplacée, pas empilée.
            $structure = isset($validated['structure_porteuse'])
                ? trim((string) $validated['structure_porteuse'])
                : '';
            $noteAutoCible = $verification?->note_auto;
            if ($structure !== '') {
                $base = Verification::retirerLignesAutoParMarqueur(
                    $verification?->note_auto,
                    Verification::MARQUEUR_STRUCTURE_CONFIRMEE,
                );
                $noteAutoCible = trim(($base !== null ? $base."\n" : '').Verification::MARQUEUR_STRUCTURE_CONFIRMEE.' '.$structure);
                $noteAutoCible = $noteAutoCible !== '' ? $noteAutoCible : null;
            }

            $lien = $validated['lien'] ?? null;
            $inchangé = $verification !== null
                && $verification->etat === $etat
                && $verification->note === $note
                && $verification->lien === $lien
                && $verification->verifie_par === $user->name
                && $verification->note_auto === $noteAutoCible
                && (! $anneesEnvoyees || (
                    $projet->annee_debut === ($validated['annee_debut'] ?? null)
                    && $projet->annee_fin === ($validated['annee_fin'] ?? null)
                ))
                && ($structure === '' || $projet->structure_porteuse === $structure);
            if ($inchangé) {
                return response()->json(['ok' => true, 'etat' => $etat]);
            }

            $avant = $verification ? [
                'projet_id' => $verification->projet_id,
                'etat' => $verification->etat,
                'note' => $verification->note,
                'lien' => $verification->lien,
                'verifie_par' => $verification->verifie_par,
            ] : null;

            $verification = Verification::updateOrCreate(
                ['projet_id' => $projetId],
                [
                    'etat' => $etat,
                    'note' => $note,
                    'lien' => $lien,
                    'verifie_le' => now(),
                    'verifie_par' => $user->name,
                ],
            );

            // L'année de début seule suffit (l'année de fin absente est alors
            // effacée, même pipeline que les suggestions de type date_debut).
            if ($anneesEnvoyees) {
                $projet->update([
                    'annee_debut' => $validated['annee_debut'] ?? null,
                    'annee_fin' => $validated['annee_fin'] ?? null,
                ]);
            }

            if ($structure !== '') {
                $projet->update(['structure_porteuse' => $structure]);
                $verification->update(['note_auto' => $noteAutoCible]);
            }

            AuditLog::create([
                'contribution_id' => null,
                'action' => 'verification',
                'avant' => $avant ? json_encode($avant) : null,
                'apres' => json_encode([
                    'projet_id' => $projetId,
                    'nom' => $projet->nom,
                    'etat' => $etat,
                    'statut_constate' => $validated['statut_suggere'] ?? null,
                    'annee_debut' => $validated['annee_debut'] ?? null,
                    'annee_fin' => $validated['annee_fin'] ?? null,
                    'structure_porteuse' => $structure !== '' ? $structure : null,
                    'note' => $note,
                    'lien' => $lien,
                ]),
                'par_admin' => $user->name,
            ]);

            return response()->json(['ok' => true, 'etat' => $etat]);
        });
    }
}

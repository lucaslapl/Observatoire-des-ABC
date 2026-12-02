<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Commune;
use App\Models\Contribution;
use App\Models\Projet;
use App\Models\Verification;
use Illuminate\Support\Carbon;

/**
 * Port de src/contributions.ts : application, refus et retrait de contributions,
 * dans la table verifications, avec journalisation dans audit_log.
 */
class ContributionService
{
    public const CONTRIBUTION_TYPES = ['statut', 'note', 'lien', 'autre', 'date_debut', 'nouveau_projet'];

    /** Plafond de propositions d'ABC en attente par utilisateur (anti-spam). */
    public const MAX_PROPOSITIONS_EN_ATTENTE = 3;

    public function __construct(
        private DepartementService $departements,
        private GeocodeService $geocode,
        private ProjectIdService $ids,
    ) {}

    public function verificationEtatPourStatut(?string $s): ?string
    {
        return match ($s) {
            'termine' => 'confirme_termine',
            'en_cours' => 'confirme_en_cours',
            'va_debuter' => 'toujours_a_venir',
            default => null,
        };
    }

    /**
     * Réduit une contribution validée en nouvelles valeurs verifications.
     */
    public function verificationTarget(string $type, array $payload, ?array $avant): array
    {
        $etat = $avant['etat'] ?? 'a_verifier';
        $note = $avant['note'] ?? null;
        $lien = $avant['lien'] ?? null;

        if ($type === 'statut' && ! empty($payload['statut_suggere'])) {
            $etat = $this->verificationEtatPourStatut((string) $payload['statut_suggere']) ?? $etat;
        }

        if ($type === 'date_debut') {
            // Statut facultatif : « a débuté en avril 2026 » doit pouvoir être
            // signalé « en cours » sans attendre le recalcul automatique par
            // année, qui le laisse « va débuter » jusqu'au 1er janvier suivant.
            $etat = $this->verificationEtatPourStatut((string) ($payload['statut_suggere'] ?? '')) ?? 'confirme_date';
            $debut = $payload['annee_debut_suggeree'] ?? null;
            $fin = $payload['annee_fin_suggeree'] ?? null;
            // La ligne auto « Dates confirmées » d'une vérification antérieure
            // est remplacée, pas empilée.
            $note = $this->retirerLigneDates($note);
            if ($debut) {
                $ligne = $fin ? "{$debut}–{$fin}" : $debut;
                $note = $note ? "{$note}\n— Dates confirmées : {$ligne}" : "Dates confirmées : {$ligne}";
            }
            if (! empty($payload['source'])) {
                $note = $note ? "{$note} — Source : {$payload['source']}" : "Source : {$payload['source']}";
            }
        }

        if ($type === 'note' && ! empty($payload['note'])) {
            $note = $payload['note'];
        }

        if ($type === 'lien' && ! empty($payload['lien'])) {
            $lien = $payload['lien'];
        }

        if ($type === 'autre' && ! empty($payload['texte'])) {
            $note = $note ? "{$note}\n— {$payload['texte']}" : $payload['texte'];
        }

        return ['etat' => $etat, 'note' => $note, 'lien' => $lien];
    }

    /**
     * Extrait les dates confirmées d'une note de vérification : la ligne
     * « Dates confirmées : 2026 » ou « Dates confirmées : 2025–2027 »,
     * éventuellement préfixée « — » ou suivie d'un « — Source : … » collé
     * en fin de ligne.
     *
     * @return array{0: int, 1: int|null}|null [année de début, année de fin], null si la note n'en porte pas
     */
    public static function datesFromNote(?string $note): ?array
    {
        if ($note === null
            || preg_match('/dates confirm\p{L}*\s*:\s*(\d{4})(?:\s*[–—-]\s*(\d{4}))?/iu', $note, $m) !== 1
        ) {
            return null;
        }

        return [(int) $m[1], isset($m[2]) ? (int) $m[2] : null];
    }

    /**
     * Retire la ligne auto « Dates confirmées : … » (avec son « — Source : … »
     * collé en fin) d'une note antérieure : une nouvelle suggestion de dates
     * la remplace au lieu de l'empiler.
     */
    public static function retirerLigneDates(?string $note): ?string
    {
        if (! $note) {
            return null;
        }
        $restantes = array_values(array_filter(
            preg_split('/\r\n|\r|\n/', $note) ?: [],
            fn (string $ligne) => ! str_contains($ligne, 'Dates confirmées'),
        ));

        return $restantes === [] ? null : implode("\n", $restantes);
    }

    /**
     * Applique une contribution (statut en_attente -> validee).
     */
    public function applyContribution(int $id, string $admin): array
    {
        $c = Contribution::find($id);
        if (! $c) {
            return ['ok' => false, 'error' => 'Contribution introuvable'];
        }
        if ($c->statut !== 'en_attente') {
            return ['ok' => false, 'error' => 'Contribution déjà traitée'];
        }

        if ($c->type === 'nouveau_projet') {
            return $this->applyNouveauProjet($c, $admin);
        }

        $avant = $this->projectStateOf($c->projet_id);
        $cible = $this->verificationTarget($c->type, $c->payload_json ?? [], $avant);

        $this->saveVerification($c->projet_id, $cible, $admin);

        if ($c->type === 'date_debut') {
            $payload = $c->payload_json ?? [];
            $payload = is_array($payload) ? $payload : (json_decode((string) $payload, true) ?: []);
            $debut = isset($payload['annee_debut_suggeree']) ? (int) $payload['annee_debut_suggeree'] : null;
            $fin = isset($payload['annee_fin_suggeree']) ? (int) $payload['annee_fin_suggeree'] : null;
            $debutInt = is_int($debut) ? $debut : null;
            if ($debutInt !== null || $fin !== null) {
                Projet::where('id', $c->projet_id)->update([
                    'annee_debut' => $debutInt,
                    'annee_fin' => $fin,
                ]);
            }
        }

        $apres = $this->projectStateOf($c->projet_id);
        $c->update(['statut' => 'validee', 'traite_par' => $admin, 'traite_le' => now()]);
        AuditLog::create([
            'contribution_id' => $id,
            'action' => 'validee',
            'avant' => json_encode($avant),
            'apres' => json_encode($apres),
            'par_admin' => $admin,
        ]);

        return ['ok' => true];
    }

    public function rejectContribution(int $id, string $admin, ?string $noteAdmin = null): array
    {
        $c = Contribution::find($id);
        if (! $c) {
            return ['ok' => false, 'error' => 'Contribution introuvable'];
        }
        if ($c->statut !== 'en_attente') {
            return ['ok' => false, 'error' => 'Contribution déjà traitée'];
        }

        $c->update([
            'statut' => 'refusee',
            'traite_par' => $admin,
            'traite_le' => now(),
            'note_admin' => $noteAdmin,
        ]);
        AuditLog::create([
            'contribution_id' => $id,
            'action' => 'refusee',
            'avant' => null,
            'apres' => null,
            'par_admin' => $admin,
        ]);

        return ['ok' => true];
    }

    /**
     * Annule une contribution (erreur d'envoi, erreur utilisateur) :
     * statut en_attente -> annulee, sans note de modération.
     */
    public function annulerContribution(int $id, string $admin): array
    {
        $c = Contribution::find($id);
        if (! $c) {
            return ['ok' => false, 'error' => 'Contribution introuvable'];
        }
        if ($c->statut !== 'en_attente') {
            return ['ok' => false, 'error' => 'Contribution déjà traitée'];
        }

        $c->update([
            'statut' => 'annulee',
            'traite_par' => $admin,
            'traite_le' => now(),
        ]);
        AuditLog::create([
            'contribution_id' => $id,
            'action' => 'annulee',
            'avant' => null,
            'apres' => null,
            'par_admin' => $admin,
        ]);

        return ['ok' => true];
    }

    public function revertContribution(int $id, string $admin): array
    {
        $c = Contribution::find($id);
        if (! $c) {
            return ['ok' => false, 'error' => 'Contribution introuvable'];
        }
        if ($c->statut !== 'validee') {
            return ['ok' => false, 'error' => 'Seule une contribution validée est réversible'];
        }

        if ($c->type === 'nouveau_projet') {
            return $this->retirerNouveauProjet($c, $admin);
        }

        $audit = AuditLog::where('contribution_id', $id)
            ->where('action', 'validee')
            ->latest('id')
            ->first();
        $avant = $audit && $audit->avant
            ? json_decode($audit->avant, true)
            : null;
        $etatAvant = $this->verificationStateOf($c->projet_id);

        if ($avant) {
            $this->applyState($c->projet_id, $avant);
        } else {
            Verification::where('projet_id', $c->projet_id)->delete();
        }

        if ($avant && (array_key_exists('annee_debut', $avant) || array_key_exists('annee_fin', $avant))) {
            Projet::where('id', $c->projet_id)->update([
                'annee_debut' => $avant['annee_debut'] ?? null,
                'annee_fin' => $avant['annee_fin'] ?? null,
            ]);
        }

        $c->update(['statut' => 'retiree', 'traite_par' => $admin, 'traite_le' => now()]);
        AuditLog::create([
            'contribution_id' => $id,
            'action' => 'retiree',
            'avant' => $etatAvant ? json_encode($etatAvant) : null,
            'apres' => $avant ? json_encode($avant) : null,
            'par_admin' => $admin,
        ]);

        return ['ok' => true];
    }

    /**
     * Valide une proposition d'ABC manquant (type nouveau_projet) : crée le
     * projet, ses communes (détail géographique via geo.api.gouv.fr) et le
     * verdict de vérification initial, puis rattache la contribution au
     * projet créé. Dès ce rattachement, le projet est protégé du prochain
     * collect (deleteStaleProjects ne supprime jamais un projet portant
     * une contribution) et apparaît sur la carte via le GeoJSON standard.
     */
    protected function applyNouveauProjet(Contribution $c, string $admin): array
    {
        $payload = $c->payload_json ?? [];
        $payload = is_array($payload) ? $payload : (json_decode((string) $payload, true) ?: []);
        $nom = trim((string) ($payload['nom'] ?? ''));
        if ($nom === '') {
            return ['ok' => false, 'error' => 'Nom du projet absent de la proposition'];
        }

        $anneeDebut = isset($payload['annee_debut_suggeree']) ? (int) $payload['annee_debut_suggeree'] : null;
        $anneeFin = isset($payload['annee_fin_suggeree']) ? (int) $payload['annee_fin_suggeree'] : null;
        $id = $this->ids->projetId($nom, $payload['structure_porteuse'] ?? null, $anneeDebut);

        if (Projet::whereKey($id)->exists()) {
            return ['ok' => false, 'error' => "Un projet identique existe déjà ({$id}) : ".
                "refusez la proposition, l'ABC figure déjà dans l'Observatoire."];
        }

        $statutSuggere = (string) ($payload['statut_suggere'] ?? '');
        $lien = $payload['lien'] ?? null;

        Projet::create([
            'id' => $id,
            'nom' => $nom,
            'structure_porteuse' => $payload['structure_porteuse'] ?? null,
            'annee_debut' => $anneeDebut,
            'annee_fin' => $anneeFin,
            'statut' => match ($statutSuggere) {
                'termine' => 'termine',
                'en_cours' => 'en_cours',
                'va_debuter' => 'a_venir',
                default => 'inconnu',
            },
            'source' => 'contribution',
            'url_page' => $lien,
        ]);

        $communes = array_values($payload['communes'] ?? []);
        $this->createCommunes($id, $communes);

        $this->saveVerification($id, [
            'etat' => $this->verificationEtatPourStatut($statutSuggere) ?? 'a_verifier',
            'note' => null,
            'lien' => $lien,
        ], $admin);

        $apres = $this->projectStateOf($id);
        $c->update(['projet_id' => $id, 'statut' => 'validee', 'traite_par' => $admin, 'traite_le' => now()]);
        AuditLog::create([
            'contribution_id' => $c->id,
            'action' => 'validee',
            'avant' => null,
            'apres' => json_encode([
                'projet_id' => $id,
                'projet' => $apres,
                'nb_communes' => count($communes),
            ]),
            'par_admin' => $admin,
        ]);

        return ['ok' => true];
    }

    /**
     * Retrait d'une proposition validée : supprime le projet créé (ses
     * communes et son verdict partent en cascade). La contribution est
     * détachée du projet AVANT la suppression : la FK cascade supprimerait
     * sinon la contribution elle-même, or la proposition doit rester
     * tracée (statut retiree) — le travail humain n'est jamais perdu.
     */
    protected function retirerNouveauProjet(Contribution $c, string $admin): array
    {
        $projetId = (string) $c->projet_id;
        $avant = $this->projectStateOf($projetId);

        $c->update(['projet_id' => null, 'statut' => 'retiree', 'traite_par' => $admin, 'traite_le' => now()]);
        Projet::whereKey($projetId)->delete();

        AuditLog::create([
            'contribution_id' => $c->id,
            'action' => 'retiree',
            'avant' => $avant ? json_encode($avant) : null,
            'apres' => null,
            'par_admin' => $admin,
        ]);

        return ['ok' => true];
    }

    /**
     * Crée les communes d'un projet issu d'une contribution : libellé,
     * département, région, EPCI, coordonnées et démographie depuis
     * geo.api.gouv.fr (mis en cache dans geo_cache comme le collect). Un
     * code injoignable reste en base sans coordonnées : le prochain
     * collect le géocodera, le projet n'est jamais bloqué là-dessus.
     *
     * @param  array<int, array{code?: string, nom?: string}>  $communes
     */
    protected function createCommunes(string $projetId, array $communes): void
    {
        $rows = [];
        $seen = [];
        foreach ($communes as $commune) {
            $code = (string) ($commune['code'] ?? '');
            if ($code === '' || isset($seen[$code])) {
                continue;
            }
            $seen[$code] = true;

            $detail = $this->geocode->communeDetail($code);
            $rows[] = [
                'projet_id' => $projetId,
                'code_geographique' => $code,
                'libelle_geographique' => $detail['nom'] ?? ($commune['nom'] ?? null),
                'epci' => $detail['epci'] ?? null,
                'departement' => $detail['departement'] ?? null,
                'libelle_departement' => $detail !== null && $detail['departement'] !== null
                    ? $this->departements->label($detail['departement'])
                    : null,
                'region' => $detail['region'] ?? null,
                'lon' => $detail !== null ? $detail['lon'] : null,
                'lat' => $detail !== null ? $detail['lat'] : null,
                'population' => $detail['population'] ?? null,
                'surface_km2' => $detail['surface_km2'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        if ($rows !== []) {
            Commune::insert($rows);
        }
    }

    protected function saveVerification(string $projetId, array $target, ?string $par = null): void
    {
        Verification::updateOrCreate(
            ['projet_id' => $projetId],
            [
                'etat' => $target['etat'],
                'note' => $target['note'],
                'lien' => $target['lien'],
                'verifie_le' => now(),
                'verifie_par' => $par,
            ],
        );
    }

    protected function applyState(string $projetId, array $state): void
    {
        $this->saveVerification($projetId, $state);
    }

    protected function verificationStateOf(string $projetId): ?array
    {
        $v = Verification::where('projet_id', $projetId)->first();

        return $v ? ['etat' => $v->etat, 'note' => $v->note, 'lien' => $v->lien] : null;
    }

    public function projectStateOf(string $projetId): array
    {
        $v = Verification::where('projet_id', $projetId)->first();
        $p = Projet::where('id', $projetId)->first();

        return [
            'etat' => $v->etat ?? 'a_verifier',
            'note' => $v->note ?? null,
            'lien' => $v->lien ?? null,
            'annee_debut' => $p ? (int) $p->annee_debut : null,
            'annee_fin' => $p ? (int) $p->annee_fin : null,
        ];
    }

    public static function payloadFromInput(array $input): array
    {
        $p = [];
        foreach (['statut_suggere', 'annee_debut_suggeree', 'annee_fin_suggeree', 'note', 'lien', 'texte', 'source'] as $key) {
            if (! empty($input[$key])) {
                $p[$key] = (string) $input[$key];
            }
        }

        return $p;
    }

    public function formatDate(?string $value): ?string
    {
        return $value ? Carbon::parse($value)->toDateTimeString() : null;
    }
}

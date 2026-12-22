<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Commune;
use App\Models\Contribution;
use App\Models\ProjectAlias;
use App\Models\ProjectExclusion;
use App\Models\Projet;
use App\Models\Verification;
use App\Support\ApiCache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Port de src/contributions.ts : application, retrait et correction des
 * contributions dans la table verifications, avec journalisation dans
 * audit_log. Modération a posteriori : toute contribution d'un inscrit
 * vérifié est appliquée immédiatement à sa publication ; admin et
 * modérateurs peuvent ensuite la retirer ou la corriger.
 */
class ContributionService
{
    public const CONTRIBUTION_TYPES = ['statut', 'note', 'lien', 'autre', 'date_debut', 'structure_porteuse', 'nouveau_projet', 'commune_ajout', 'commune_retrait', 'signalement_inexistant'];

    /** Plafond glissant de propositions d'ABC par utilisateur (anti-spam). */
    public const MAX_PROPOSITIONS_7J = 5;

    /**
     * Types dont le payload peut être corrigé par un admin ou modérateur
     * après publication : l'effet se recalcule depuis l'état courant de la
     * vérification. Les autres types (périmètre, nouveau projet,
     * signalement) modifient des données trop structurées pour être
     * rééditées en place : ils se retirent, la correction se refait
     * directement par la modération.
     */
    private const TYPES_MODIFIABLES = ['statut', 'date_debut', 'note', 'lien', 'autre', 'structure_porteuse'];

    public function __construct(
        private DepartementService $departements,
        private RegionService $regions,
        private GeocodeService $geocode,
        private ProjectIdService $ids,
        private AnomalyService $anomalies,
    ) {}

    public function verificationEtatPourStatut(?string $s): ?string
    {
        return match ($s) {
            'termine' => 'confirme_termine',
            'en_cours' => 'confirme_en_cours',
            'va_debuter' => 'toujours_a_venir',
            'inconnu' => 'statut_inconnu',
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

        // La source qui justifie un statut confirmé est conservée dans la
        // note (ligne dédiée, distincte de la source collée à la ligne
        // « Dates confirmées ») : elle reste visible publiquement (popup,
        // fiche). Une nouvelle correction de statut la remplace, pas l'empile.
        if ($type === 'statut' && ! empty($payload['source'])) {
            $note = self::retirerLigneSourceStatut($note);
            $ligne = "— Source (statut) : {$payload['source']}";
            $note = $note ? "{$note}\n{$ligne}" : $ligne;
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

        // Note publique facultative jointe à la correction (ex. raison d'un
        // « statut inconnu ») : ajoutée en fin de note, comme le texte « autre ».
        if (in_array($type, ['statut', 'date_debut'], true) && ! empty($payload['note'])) {
            $note = $note ? "{$note}\n— {$payload['note']}" : $payload['note'];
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
     * Retire la ligne « — Source (statut) : … » d'une note antérieure : une
     * nouvelle correction de statut remplace la source précédente au lieu de
     * l'empiler. La source collée à la ligne « Dates confirmées » n'est pas
     * touchée ici (elle part avec cette ligne via retirerLigneDates).
     */
    public static function retirerLigneSourceStatut(?string $note): ?string
    {
        if (! $note) {
            return null;
        }
        $restantes = array_values(array_filter(
            preg_split('/\r\n|\r|\n/', $note) ?: [],
            fn (string $ligne) => ! str_starts_with(trim($ligne), '— Source (statut)'),
        ));

        return $restantes === [] ? null : implode("\n", $restantes);
    }

    /**
     * Applique une contribution (statut en_attente -> validee).
     *
     * Transaction + verrou pessimiste sur la ligne de contribution, avec
     * re-contrôle du statut DANS la transaction : deux modérateurs ne
     * peuvent plus traiter la même proposition simultanément (double
     * validation, validation/refus croisés), et toute exception en cours
     * de route annule l'ensemble des écritures (projet, communes,
     * vérification, statut, audit).
     */
    public function applyContribution(int $id, string $admin): array
    {
        return DB::transaction(function () use ($id, $admin): array {
            $c = Contribution::whereKey($id)->lockForUpdate()->first();
            if (! $c) {
                return ['ok' => false, 'error' => 'Contribution introuvable'];
            }
            if ($c->statut !== 'en_attente') {
                return ['ok' => false, 'error' => 'Contribution déjà traitée'];
            }

            return $this->applyContributionVerrouillee($c, $admin);
        });
    }

    /**
     * Corps de l'application : appelé avec la contribution déjà verrouillée
     * et vérifiée « en_attente » (voir applyContribution).
     */
    private function applyContributionVerrouillee(Contribution $c, string $admin): array
    {
        if ($c->type === 'nouveau_projet') {
            return $this->applyNouveauProjet($c, $admin);
        }

        if ($c->type === 'commune_ajout') {
            return $this->applyCommuneAjout($c, $admin);
        }

        if ($c->type === 'commune_retrait') {
            return $this->applyCommuneRetrait($c, $admin);
        }

        if ($c->type === 'signalement_inexistant') {
            return $this->applySignalementInexistant($c, $admin);
        }

        if ($c->type === 'structure_porteuse') {
            return $this->applyStructurePorteuse($c, $admin);
        }

        // M21 : une contribution « simple » sans contenu ne doit jamais
        // être appliquée — l'effet serait nul (ou destructeur pour
        // date_debut : la ligne « Dates confirmées » serait effacée sans
        // remplacement) alors que la contribution serait marquée
        // « validee ». Garde de défense en profondeur, en plus des
        // validations des contrôleurs (canaux inscrit et anonyme).
        $payload = self::payloadArray($c);
        $contenuManquant = match ($c->type) {
            'statut' => trim((string) ($payload['statut_suggere'] ?? '')) === '',
            'date_debut' => trim((string) ($payload['annee_debut_suggeree'] ?? '')) === '',
            'lien' => trim((string) ($payload['lien'] ?? '')) === '',
            'note' => trim((string) ($payload['note'] ?? '')) === '',
            'autre' => trim((string) ($payload['texte'] ?? '')) === '',
            default => false,
        };
        if ($contenuManquant) {
            return ['ok' => false, 'error' => 'Contribution sans contenu : rien à appliquer.'];
        }
        if ($c->type === 'date_debut') {
            $debut = (int) ($payload['annee_debut_suggeree'] ?? 0);
            $fin = (int) ($payload['annee_fin_suggeree'] ?? 0);
            if ($debut > 0 && $fin > 0 && $fin < $debut) {
                return ['ok' => false, 'error' => "L'année de fin ({$fin}) précède l'année de début ({$debut}) : correction refusée."];
            }
        }

        $avant = $this->projectStateOf($c->projet_id);
        $cible = $this->verificationTarget($c->type, $payload, $avant);

        $this->saveVerification($c->projet_id, $cible, $admin);

        if ($c->type === 'date_debut') {
            // L'année de fin absente est effacée (même pipeline que les
            // suggestions de type date_debut) ; le garde-fou ci-dessus
            // garantit que l'année de début est présente.
            Projet::where('id', $c->projet_id)->update([
                'annee_debut' => isset($payload['annee_debut_suggeree']) ? (int) $payload['annee_debut_suggeree'] : null,
                'annee_fin' => isset($payload['annee_fin_suggeree']) ? (int) $payload['annee_fin_suggeree'] : null,
            ]);
        }

        $apres = $this->projectStateOf($c->projet_id);
        $c->update(['statut' => 'validee', 'traite_par' => $admin, 'traite_le' => now()]);
        AuditLog::create([
            'contribution_id' => $c->id,
            'action' => 'validee',
            'avant' => json_encode($avant),
            'apres' => json_encode($apres),
            'par_admin' => $admin,
        ]);

        return ['ok' => true];
    }

    /**
     * Modifie une contribution publiée (admin / modérateur, a posteriori) :
     * remplace le payload par la version corrigée et recalcule l'effet sur
     * la vérification depuis l'état courant de la fiche — comme si la
     * correction éditée venait d'être publiée. Le payload d'origine et
     * l'état avant/après sont journalisés dans audit_log (action
     * « modifiee »), l'auteur d'origine reste crédité.
     *
     * @param  array<string, mixed>  $payload
     * @return array{ok: bool, error?: string}
     */
    public function modifierContribution(int $id, string $admin, array $payload, ?string $commentaire = null): array
    {
        return DB::transaction(function () use ($id, $admin, $payload, $commentaire): array {
            $c = Contribution::whereKey($id)->lockForUpdate()->first();
            if (! $c) {
                return ['ok' => false, 'error' => 'Contribution introuvable'];
            }

            return $this->modifierContributionVerrouillee($c, $admin, $payload, $commentaire);
        });
    }

    /**
     * Corps de la modification : appelé avec la contribution déjà
     * verrouillée (voir modifierContribution).
     *
     * @param  array<string, mixed>  $payload
     * @return array{ok: bool, error?: string}
     */
    private function modifierContributionVerrouillee(Contribution $c, string $admin, array $payload, ?string $commentaire): array
    {
        if (! in_array($c->type, self::TYPES_MODIFIABLES, true)) {
            return ['ok' => false, 'error' => 'Ce type de contribution ne peut pas être modifié : '.
                'retirez-la, puis appliquez la correction directement si besoin.'];
        }
        if ($c->statut !== 'validee') {
            return ['ok' => false, 'error' => 'Seule une contribution publiée peut être modifiée'];
        }

        if ($c->type === 'structure_porteuse') {
            return $this->modifierStructurePorteuse($c, $admin, $payload, $commentaire);
        }

        $ancienPayload = $this->payloadArray($c);
        $avant = $this->projectStateOf((string) $c->projet_id);

        // Type « autre » : l'ancien texte avait été ajouté à la note en fin
        // de ligne — on le retire pour que le nouveau texte le remplace.
        // Idem pour la note publique facultative des types « statut » et
        // « date_debut » (ajoutée avec ou sans préfixe « — »).
        $base = $avant;
        if ($c->type === 'autre' && trim((string) ($ancienPayload['texte'] ?? '')) !== '') {
            $base['note'] = $this->retirerLigneTexte($base['note'], (string) $ancienPayload['texte']);
        }
        if (in_array($c->type, ['statut', 'date_debut'], true) && trim((string) ($ancienPayload['note'] ?? '')) !== '') {
            $ancienneNote = (string) $ancienPayload['note'];
            $base['note'] = $this->retirerLigneTexte($base['note'], $ancienneNote);
            $base['note'] = $this->retirerLigneTexte($base['note'], '— '.$ancienneNote);
        }

        $cible = $this->verificationTarget($c->type, $payload, $base);
        $this->saveVerification((string) $c->projet_id, $cible, $admin);

        if ($c->type === 'date_debut') {
            $debut = isset($payload['annee_debut_suggeree']) ? (int) $payload['annee_debut_suggeree'] : null;
            $fin = isset($payload['annee_fin_suggeree']) ? (int) $payload['annee_fin_suggeree'] : null;
            if ($debut !== null || $fin !== null) {
                Projet::where('id', $c->projet_id)->update([
                    'annee_debut' => $debut,
                    'annee_fin' => $fin,
                ]);
            }
        }

        $apres = $this->projectStateOf((string) $c->projet_id);
        $c->update([
            'payload_json' => $payload,
            'commentaire' => $commentaire ?? $c->commentaire,
            'traite_par' => $admin,
            'traite_le' => now(),
        ]);
        AuditLog::create([
            'contribution_id' => $c->id,
            'action' => 'modifiee',
            // projet_id au premier niveau : le journal public résout la
            // fiche concernée même si la contribution venait à être
            // détachée ; l'état de vérification est imbriqué sous
            // « verification » pour ne jamais entrer en collision avec
            // les clés « projet* » que projetIdOf interprète comme des
            // identifiants.
            'avant' => json_encode([
                'projet_id' => (string) $c->projet_id,
                'payload' => $ancienPayload,
                'verification' => $avant,
            ]),
            'apres' => json_encode([
                'projet_id' => (string) $c->projet_id,
                'payload' => $payload,
                'verification' => $apres,
            ]),
            'par_admin' => $admin,
        ]);

        return ['ok' => true];
    }

    /**
     * Retire d'une note la ligne ajoutée par une contribution « autre »
     * (texte libre ajouté à la note), pour la remplacer.
     */
    public static function retirerLigneTexte(?string $note, string $texte): ?string
    {
        if (! $note) {
            return null;
        }
        $cible = trim($texte);
        $restantes = array_values(array_filter(
            preg_split('/\r\n|\r|\n/', $note) ?: [],
            fn (string $ligne) => trim($ligne) !== $cible,
        ));

        return $restantes === [] ? null : implode("\n", $restantes);
    }

    /**
     * Retire une contribution publiée (admin / modérateur, a posteriori).
     *
     * Transaction + verrou pessimiste comme applyContribution. Le retrait
     * des types qui portent l'état partagé (statut, dates, note, lien,
     * structure…) se fait dans l'ORDRE INVERSE de publication (LIFO) : on
     * refuse tant qu'une contribution plus récente existe encore, sinon
     * restaurer le snapshot « avant » écraserait l'effet de cette dernière
     * tout en la laissant « validee ».
     */
    public function revertContribution(int $id, string $admin): array
    {
        return DB::transaction(function () use ($id, $admin): array {
            $c = Contribution::whereKey($id)->lockForUpdate()->first();
            if (! $c) {
                return ['ok' => false, 'error' => 'Contribution introuvable'];
            }
            if ($c->statut !== 'validee') {
                return ['ok' => false, 'error' => 'Seule une contribution validée est réversible'];
            }

            return $this->revertContributionVerrouillee($c, $admin);
        });
    }

    /**
     * Corps du retrait : appelé avec la contribution déjà verrouillée et
     * vérifiée « validee » (voir revertContribution).
     */
    private function revertContributionVerrouillee(Contribution $c, string $admin): array
    {
        if ($refus = $this->retraitBloqueParContributionPosterieure($c)) {
            return $refus;
        }

        if ($c->type === 'nouveau_projet') {
            return $this->retirerNouveauProjet($c, $admin);
        }

        if ($c->type === 'commune_ajout') {
            return $this->revertCommuneAjout($c, $admin);
        }

        if ($c->type === 'commune_retrait') {
            return $this->revertCommuneRetrait($c, $admin);
        }

        if ($c->type === 'signalement_inexistant') {
            return $this->revertSignalementInexistant($c, $admin);
        }

        if ($c->type === 'structure_porteuse') {
            return $this->revertStructurePorteuse($c, $admin);
        }

        $audit = AuditLog::where('contribution_id', $c->id)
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
            // Pas de snapshot « avant » (donnée héritée) : on ne supprime
            // la vérification que si aucune autre contribution validée ne
            // porte le même état — sinon son effet serait perdu.
            $autrePorteur = Contribution::where('projet_id', $c->projet_id)
                ->whereKeyNot($c->id)
                ->where('statut', 'validee')
                ->whereIn('type', self::TYPES_MODIFIABLES)
                ->exists();
            if ($autrePorteur) {
                return ['ok' => false, 'error' => 'Retrait refusé : aucune trace « avant » dans le journal '
                   .'et une autre contribution validée porte cet état. Corrigez directement la fiche '
                   .'depuis le panneau de modération.'];
            }
            Verification::where('projet_id', $c->projet_id)->delete();
        }

        // M38 : ne restaurer les années que pour une contribution de dates
        // (un retrait de « note » ou « statut » ne doit jamais réécrire
        // annee_debut/annee_fin), et en préservant les null.
        if ($c->type === 'date_debut' && $avant
            && (array_key_exists('annee_debut', $avant) || array_key_exists('annee_fin', $avant))) {
            Projet::where('id', $c->projet_id)->update([
                'annee_debut' => $avant['annee_debut'] ?? null,
                'annee_fin' => $avant['annee_fin'] ?? null,
            ]);
        }

        $c->update(['statut' => 'retiree', 'traite_par' => $admin, 'traite_le' => now()]);
        AuditLog::create([
            'contribution_id' => $c->id,
            'action' => 'retiree',
            'avant' => $etatAvant ? json_encode($etatAvant) : null,
            'apres' => $avant ? json_encode($avant) : null,
            'par_admin' => $admin,
        ]);

        return ['ok' => true];
    }

    /**
     * C6 — garde-fou LIFO : refuse le retrait d'une contribution portant
     * l'état partagé (statut, dates, note, lien, texte, structure) tant
     * qu'une contribution PLUS RÉCENTE du même type d'état est encore
     * validée sur le projet. Restaurer le snapshot « avant » de l'ancienne
     * écraserait sinon l'effet de la récente, qui resterait « validee ».
     * Les retraits se font donc dans l'ordre inverse de publication.
     *
     * @return array{ok: false, error: string}|null
     */
    private function retraitBloqueParContributionPosterieure(Contribution $c): ?array
    {
        if (! in_array($c->type, self::TYPES_MODIFIABLES, true)) {
            return null;
        }

        $posterieure = Contribution::where('projet_id', $c->projet_id)
            ->whereKeyNot($c->id)
            ->where('statut', 'validee')
            ->whereIn('type', self::TYPES_MODIFIABLES)
            ->where('id', '>', $c->id)
            ->orderBy('id')
            ->first();

        if (! $posterieure) {
            return null;
        }

        return ['ok' => false, 'error' => "Retrait refusé : une contribution plus récente (#{$posterieure->id}, "
            ."type « {$posterieure->type} ») est encore publiée sur ce projet. Retirez-la d'abord : "
            .'les retraits se font dans l’ordre inverse de publication pour ne jamais écraser '
            .'un travail humain plus récent.'];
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

        // C14 — un ABC exclu par un admin ou fusionné (alias) ne doit
        // JAMAIS être recréé par une proposition : l'exclusion et la
        // fusion priment sur le guichet de proposition.
        if (ProjectExclusion::where('projet_id', $id)->exists()) {
            return ['ok' => false, 'error' => "Ce projet a été exclu de l'Observatoire ({$id}) : ".
                'la proposition est refusée, l exclusion reste prioritaire. '
                .'Si l exclusion est une erreur, levez-la depuis le panneau d administration.'];
        }
        if (ProjectAlias::where('alias_project_id', $id)->exists()) {
            return ['ok' => false, 'error' => "Ce projet a été fusionné avec un autre ABC ({$id}) : ".
                'la proposition est refusée, utilisez la fiche du projet canonique.'];
        }

        $statutSuggere = (string) ($payload['statut_suggere'] ?? '');
        $lien = $payload['lien'] ?? null;

        $communes = array_values($payload['communes'] ?? []);

        // M24/M19 : précharger les détails géographiques AVANT toute
        // écriture. Un code inconnu du référentiel (vraie 404) fait
        // refuser la proposition ; une indisponibilité amont (429/5xx/
        // réseau) avorte sans rien écrire — dans les deux cas aucune
        // commune fictive n'est publiée et l'auteur peut réessayer.
        $details = [];
        foreach ($communes as $commune) {
            $code = (string) ($commune['code'] ?? '');
            if ($code === '' || isset($details[$code])) {
                continue;
            }
            $detail = $this->geocode->communeDetail($code);
            if ($detail['statut'] === 'inconnu') {
                return ['ok' => false, 'error' => "Le code INSEE {$code} est inconnu du référentiel géographique "
                    .'français : vérifiez le code de la commune proposée.'];
            }
            if ($detail['statut'] === 'indisponible') {
                return ['ok' => false, 'error' => 'Le service de géocodage est momentanément indisponible : '
                    .'rien n\'a été publié, réessayez dans quelques instants.'];
            }
            $details[$code] = $detail;
        }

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

        $this->createCommunes($id, $communes, $details);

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
     * communes et son verdict partent en cascade). TOUTES les contributions
     * du projet sont détachées AVANT la suppression — la FK cascade les
     * effacerait, or le travail humain reste tracé (même pattern que
     * applySignalementInexistant) : la proposition d'origine comme les
     * corrections ultérieures conservent leur payload, leur auteur et leur
     * statut. Le retrait est refusé si le projet a été fusionné (alias) :
     * supprimer le canonique emporterait le travail fusionné.
     */
    protected function retirerNouveauProjet(Contribution $c, string $admin): array
    {
        $projetId = (string) $c->projet_id;
        $projet = Projet::find($projetId);
        if (! $projet) {
            return ['ok' => false, 'error' => 'Projet introuvable (déjà supprimé ?)'];
        }

        if (ProjectAlias::where('alias_project_id', $projetId)->exists()
            || ProjectAlias::where('project_id', $projetId)->exists()) {
            return ['ok' => false, 'error' => 'Ce projet a été fusionné avec un autre ABC : le retrait est refusé '
                .'pour ne pas perdre le travail humain fusionné (contributions, verdict, communes).'];
        }

        $avant = $this->projectStateOf($projetId);

        // Détacher toutes les contributions du projet avant la suppression
        // (la FK cascade les effacerait sinon).
        $detachees = Contribution::where('projet_id', $projetId)->pluck('id')->all();
        Contribution::where('projet_id', $projetId)->update(['projet_id' => null]);

        $c->update(['projet_id' => null, 'statut' => 'retiree', 'traite_par' => $admin, 'traite_le' => now()]);
        $projet->delete();

        AuditLog::create([
            'contribution_id' => $c->id,
            'action' => 'retiree',
            'avant' => $avant ? json_encode($avant) : null,
            'apres' => json_encode(['contributions_detachees' => $detachees], JSON_UNESCAPED_UNICODE),
            'par_admin' => $admin,
        ]);

        return ['ok' => true];
    }

    /**
     * Applique une contribution « commune_ajout » : ajoute au périmètre les
     * communes proposées (codes INSEE), via le même pipeline de géocodage
     * qu'une proposition d'ABC (createCommunes). Les codes déjà rattachés
     * au projet sont ignorés sans faire échouer la validation.
     */
    protected function applyCommuneAjout(Contribution $c, string $admin): array
    {
        $payload = $this->payloadArray($c);
        $projetId = (string) $c->projet_id;
        $demandees = $this->codesFromPayload($payload['communes'] ?? null);
        if ($demandees === []) {
            return ['ok' => false, 'error' => 'Aucune commune valide dans la suggestion'];
        }

        $existants = Commune::where('projet_id', $projetId)
            ->pluck('code_geographique')
            ->all();
        $nouveaux = array_values(array_diff($demandees, $existants));

        // M24/M19 : précharger les détails AVANT toute écriture — code
        // inconnu = refus, indisponibilité amont = abandon sans écriture.
        $details = [];
        foreach ($nouveaux as $code) {
            $detail = $this->geocode->communeDetail($code);
            if ($detail['statut'] === 'inconnu') {
                return ['ok' => false, 'error' => "Le code INSEE {$code} est inconnu du référentiel géographique "
                    .'français : ajout refusé.'];
            }
            if ($detail['statut'] === 'indisponible') {
                return ['ok' => false, 'error' => 'Le service de géocodage est momentanément indisponible : '
                    .'rien n\'a été modifié, réessayez dans quelques instants.'];
            }
            $details[$code] = $detail;
        }

        // Garde-fou d'anomalie géographique (même seuil que la détection du
        // collect) : une commune très éloignée du périmètre est presque
        // toujours un homonyme mal choisi. Revérifié à l'application : le
        // périmètre a pu changer entre la suggestion et la modération.
        if ($refus = $this->communeTropEloignee($projetId, $nouveaux, $details)) {
            return $refus;
        }

        if ($nouveaux !== []) {
            $this->createCommunes($projetId, array_map(
                fn (string $code) => ['code' => $code],
                $nouveaux,
            ), $details);
            // Commune::insert ne déclenche pas les événements de modèle :
            // le cache de l'API est invalidé explicitement, comme au collect.
            ApiCache::invalidate();
        }

        $c->update(['statut' => 'validee', 'traite_par' => $admin, 'traite_le' => now()]);
        AuditLog::create([
            'contribution_id' => $c->id,
            'action' => 'validee',
            'avant' => json_encode(['codes_existant' => $existants]),
            'apres' => json_encode(['codes_ajoutes' => $nouveaux]),
            'par_admin' => $admin,
        ]);

        return ['ok' => true, 'nb_ajoutees' => count($nouveaux)];
    }

    /**
     * Garde-fou d'anomalie : parmi les codes proposés, cherche une commune
     * trop éloignée du périmètre existant (seuil du collect). Retourne le
     * refus formaté (['ok' => false, 'error' => …]) ou null si tout est
     * cohérent. Les communes sans coordonnées exploitables (outre-mer sans
     * centre) ne sont pas jugées.
     *
     * @param  array<int, string>  $codes
     * @param  array<string, array{statut: string, nom: ?string, lon: float, lat: float}>  $details  détails déjà préchargés (évite un double appel HTTP)
     * @return array{ok: false, error: string}|null
     */
    protected function communeTropEloignee(string $projetId, array $codes, array $details = []): ?array
    {
        foreach ($codes as $code) {
            $detail = $details[$code] ?? $this->geocode->communeDetail($code);
            if ($detail['statut'] !== 'ok'
                || ((float) $detail['lat'] === 0.0 && (float) $detail['lon'] === 0.0)
            ) {
                continue;
            }
            $d = $this->anomalies->distanceHorsPerimetre($projetId, (float) $detail['lat'], (float) $detail['lon']);
            if ($d !== null) {
                $nom = $detail['nom'] ?? $code;

                return ['ok' => false, 'error' => "« {$nom} » ({$code}) est à environ {$d} km du périmètre actuel de ce projet : ".
                    'ajout refusé, la commune est géographiquement incohérente (même seuil que les anomalies '.
                    "des sources officielles). Si l'ABC couvre réellement un aussi vaste territoire, décrivez-le ".
                    "via le formulaire de contact : un administrateur l'étudiera."];
            }
        }

        return null;
    }

    /**
     * Applique une contribution « commune_retrait » : retire du périmètre
     * les communes proposées (codes INSEE). Les lignes supprimées sont
     * archivées dans le journal d'audit pour permettre le « retirer »
     * (réversibilité) ; les codes absents du projet sont ignorés.
     */
    protected function applyCommuneRetrait(Contribution $c, string $admin): array
    {
        $payload = $this->payloadArray($c);
        $projetId = (string) $c->projet_id;
        $codes = $this->codesFromPayload($payload['codes'] ?? null);
        if ($codes === []) {
            return ['ok' => false, 'error' => 'Aucune commune valide dans la suggestion'];
        }

        $lignes = Commune::where('projet_id', $projetId)
            ->whereIn('code_geographique', $codes)
            ->get()
            ->map(fn (Commune $commune) => collect($commune->getAttributes())
                ->except(['id'])
                ->all())
            ->all();
        $codesRetires = array_map(
            static fn (array $ligne) => (string) $ligne['code_geographique'],
            $lignes,
        );

        // Un ABC garde toujours au moins une commune : un retrait qui
        // viderait le périmètre entier relève du doublon ou du signalement
        // « n'existe pas », pas d'une correction de périmètre.
        if ($lignes !== [] && count($lignes) >= (int) Commune::where('projet_id', $projetId)->count()) {
            return ['ok' => false, 'error' => "Impossible de retirer toutes les communes d'un ABC : ".
                "s'il s'agit d'un doublon ou d'un projet erroné, utilisez le signalement « cet ABC n'existe pas »."];
        }

        $c->update(['statut' => 'validee', 'traite_par' => $admin, 'traite_le' => now()]);
        AuditLog::create([
            'contribution_id' => $c->id,
            'action' => 'validee',
            'avant' => json_encode(['communes_supprimees' => $lignes]),
            'apres' => json_encode(['codes_retrait' => $codesRetires]),
            'par_admin' => $admin,
        ]);

        if ($codesRetires !== []) {
            Commune::where('projet_id', $projetId)
                ->whereIn('code_geographique', $codesRetires)
                ->delete();
            // Suppression par query builder : pas d'événement de modèle,
            // le cache de l'API est invalidé explicitement.
            ApiCache::invalidate();
        }

        return ['ok' => true, 'nb_retrait' => count($lignes)];
    }

    /**
     * Applique un signalement « cet ABC n'existe pas » : fait disparaître
     * le projet de l'Observatoire. Selon son origine :
     * - proposé par un contributeur (source « contribution ») : suppression
     *   définitive, rien ne le recréera ;
     * - issu d'une source officielle (data.gouv, Fonds vert…) : exclusion
     *   (project_exclusions) pour que le prochain collect ne le
     *   ré-importe pas, comme la suppression admin classique.
     * Les contributions rattachées sont détachées avant la suppression :
     * la FK cascade les effacerait, or le travail humain reste tracé.
     */
    protected function applySignalementInexistant(Contribution $c, string $admin): array
    {
        $projet = Projet::find($c->projet_id);
        if (! $projet) {
            return ['ok' => false, 'error' => 'Projet introuvable (déjà supprimé ?)'];
        }

        $payload = $this->payloadArray($c);
        $motif = trim((string) ($payload['texte'] ?? '')) ?: 'ABC signalé inexistant par un contributeur';
        $projetId = (string) $projet->id;
        $avant = [
            'projet_id' => $projetId,
            'nom' => $projet->nom,
            'source' => $projet->source,
        ];

        $exclu = $projet->source !== 'contribution';
        if ($exclu) {
            ProjectExclusion::updateOrCreate(
                ['projet_id' => $projetId],
                [
                    'motif' => "Signalement « ABC inexistant » : {$motif}",
                    'par_admin' => $admin,
                ],
            );
        }

        // Détacher avant la suppression (la FK cascade les effacerait) :
        // la contribution qui signale, comme les précédentes, reste tracée.
        Contribution::where('projet_id', $projetId)->update(['projet_id' => null]);

        $projet->delete();

        $c->update(['projet_id' => null, 'statut' => 'validee', 'traite_par' => $admin, 'traite_le' => now()]);
        AuditLog::create([
            'contribution_id' => $c->id,
            'action' => 'validee',
            'avant' => json_encode($avant),
            'apres' => json_encode(['action' => $exclu ? 'projet_exclu' : 'projet_supprime']),
            'par_admin' => $admin,
        ]);

        return ['ok' => true, 'projet_exclu' => $exclu];
    }

    /**
     * Applique une contribution « structure_porteuse » : renseigne la
     * structure porteuse d'un projet dont la source ne la porte pas (registre
     * OFB incomplet). La valeur humaine prime ensuite sur la source : le
     * collect ne l'écrasera pas (ProjetRepository::hasStructurePorteuseHumaine).
     */
    protected function applyStructurePorteuse(Contribution $c, string $admin): array
    {
        $payload = $this->payloadArray($c);
        $structure = trim((string) ($payload['structure_porteuse'] ?? ''));
        if ($structure === '') {
            return ['ok' => false, 'error' => 'Structure porteuse absente de la suggestion'];
        }

        $projetId = (string) $c->projet_id;
        $projet = Projet::find($projetId);
        if (! $projet) {
            return ['ok' => false, 'error' => 'Projet introuvable'];
        }

        $avant = ['projet_id' => $projetId, 'structure_porteuse' => $projet->structure_porteuse];
        $projet->update(['structure_porteuse' => $structure]);

        $c->update(['statut' => 'validee', 'traite_par' => $admin, 'traite_le' => now()]);
        AuditLog::create([
            'contribution_id' => $c->id,
            'action' => 'validee',
            'avant' => json_encode($avant, JSON_UNESCAPED_UNICODE),
            'apres' => json_encode(['projet_id' => $projetId, 'structure_porteuse' => $structure], JSON_UNESCAPED_UNICODE),
            'par_admin' => $admin,
        ]);

        return ['ok' => true];
    }

    /**
     * Retrait d'une contribution « structure_porteuse » validée : restaure
     * la structure porteuse antérieure (archivée dans l'audit), la protection
     * contre le collect disparaît avec la contribution.
     */
    protected function revertStructurePorteuse(Contribution $c, string $admin): array
    {
        $projetId = (string) $c->projet_id;
        $log = AuditLog::where('contribution_id', $c->id)
            ->where('action', 'validee')
            ->latest('id')
            ->first();
        $avant = $log && $log->avant ? json_decode($log->avant, true) : [];
        $avant = is_array($avant) ? $avant : [];
        $ancienne = array_key_exists('structure_porteuse', $avant) ? $avant['structure_porteuse'] : null;

        Projet::where('id', $projetId)->update(['structure_porteuse' => $ancienne]);

        $c->update(['statut' => 'retiree', 'traite_par' => $admin, 'traite_le' => now()]);
        AuditLog::create([
            'contribution_id' => $c->id,
            'action' => 'retiree',
            'avant' => json_encode(['projet_id' => $projetId, 'structure_porteuse' => $ancienne], JSON_UNESCAPED_UNICODE),
            'apres' => null,
            'par_admin' => $admin,
        ]);

        return ['ok' => true];
    }

    /**
     * Modifie une contribution « structure_porteuse » publiée : la nouvelle
     * valeur remplace l'ancienne sur le projet (journalisée avant/après).
     */
    protected function modifierStructurePorteuse(Contribution $c, string $admin, array $payload, ?string $commentaire): array
    {
        $structure = trim((string) ($payload['structure_porteuse'] ?? ''));
        if ($structure === '') {
            return ['ok' => false, 'error' => 'La structure porteuse ne peut pas être vide.'];
        }

        $projetId = (string) $c->projet_id;
        $projet = Projet::find($projetId);
        if (! $projet) {
            return ['ok' => false, 'error' => 'Projet introuvable'];
        }

        $ancienPayload = $this->payloadArray($c);
        $structureAvant = $projet->structure_porteuse;
        $projet->update(['structure_porteuse' => $structure]);
        $c->update([
            'payload_json' => $payload,
            'commentaire' => $commentaire ?? $c->commentaire,
            'traite_par' => $admin,
            'traite_le' => now(),
        ]);
        AuditLog::create([
            'contribution_id' => $c->id,
            'action' => 'modifiee',
            'avant' => json_encode([
                'projet_id' => $projetId,
                'payload' => $ancienPayload,
                'structure_porteuse' => $structureAvant,
            ], JSON_UNESCAPED_UNICODE),
            'apres' => json_encode(['projet_id' => $projetId, 'payload' => $payload, 'structure_porteuse' => $structure], JSON_UNESCAPED_UNICODE),
            'par_admin' => $admin,
        ]);

        return ['ok' => true];
    }

    /**
     * Retrait d'une contribution « commune_ajout » validée : supprime les
     * communes qui avaient été ajoutées (codes archivés dans l'audit).
     */
    protected function revertCommuneAjout(Contribution $c, string $admin): array
    {
        $codes = $this->auditValue($c->id, 'apres', 'codes_ajoutes') ?? [];
        $codes = is_array($codes) ? $codes : [];

        $c->update(['statut' => 'retiree', 'traite_par' => $admin, 'traite_le' => now()]);
        if ($codes !== []) {
            Commune::where('projet_id', $c->projet_id)
                ->whereIn('code_geographique', $codes)
                ->delete();
            ApiCache::invalidate();
        }
        AuditLog::create([
            'contribution_id' => $c->id,
            'action' => 'retiree',
            'avant' => json_encode(['codes_ajoutes' => $codes]),
            'apres' => null,
            'par_admin' => $admin,
        ]);

        return ['ok' => true];
    }

    /**
     * Retrait d'une contribution « commune_retrait » validée : ré-insère
     * les lignes de communes supprimées (archivées dans l'audit).
     */
    protected function revertCommuneRetrait(Contribution $c, string $admin): array
    {
        $lignes = $this->auditValue($c->id, 'avant', 'communes_supprimees') ?? [];
        $lignes = is_array($lignes) ? $lignes : [];

        $c->update(['statut' => 'retiree', 'traite_par' => $admin, 'traite_le' => now()]);
        if ($lignes !== []) {
            Commune::insert($lignes);
            ApiCache::invalidate();
        }
        AuditLog::create([
            'contribution_id' => $c->id,
            'action' => 'retiree',
            'avant' => json_encode(['codes_retrait' => array_map(
                static fn (array $ligne) => (string) ($ligne['code_geographique'] ?? ''),
                $lignes,
            )]),
            'apres' => json_encode(['communes_restaurees' => count($lignes)]),
            'par_admin' => $admin,
        ]);

        return ['ok' => true];
    }

    /**
     * Retrait d'un signalement « ABC inexistant » validé : lève l'exclusion
     * pour que le prochain collect ré-importe le projet (source officielle).
     * Un projet supprimé parce qu'il venait d'une contribution ne peut pas
     * être recréé automatiquement : le retrait est refusé.
     */
    protected function revertSignalementInexistant(Contribution $c, string $admin): array
    {
        $action = $this->auditValue($c->id, 'apres', 'action');
        $projetId = $this->auditValue($c->id, 'avant', 'projet_id');

        if ($action !== 'projet_exclu') {
            return ['ok' => false, 'error' => 'Ce projet avait été proposé par un contributeur et a été supprimé : '.
                "l'action n'est pas réversible (recréez l'ABC via /proposer-abc au besoin)."];
        }

        ProjectExclusion::where('projet_id', $projetId)->delete();
        $c->update(['statut' => 'retiree', 'traite_par' => $admin, 'traite_le' => now()]);
        AuditLog::create([
            'contribution_id' => $c->id,
            'action' => 'retiree',
            'avant' => json_encode(['action' => 'projet_exclu', 'projet_id' => $projetId]),
            'apres' => json_encode(['action' => 'exclusion_levee']),
            'par_admin' => $admin,
        ]);

        return ['ok' => true, 'message' => 'Exclusion levée : le projet sera ré-importé au prochain collect.'];
    }

    /**
     * Extrait une valeur du journal d'audit de la contribution
     * (dernier log d'une action donnée).
     *
     * @return mixed|null
     */
    protected function auditValue(int $contributionId, string $colonne, string $cle)
    {
        $log = AuditLog::where('contribution_id', $contributionId)
            ->where('action', 'validee')
            ->latest('id')
            ->first();

        if (! $log || ! $log->{$colonne}) {
            return null;
        }
        $json = json_decode((string) $log->{$colonne}, true) ?: [];

        return $json[$cle] ?? null;
    }

    /**
     * URL stricte http/https pour les champs « lien » (lien officiel,
     * lien de vérification) : la règle Laravel « url » accepte tout
     * schéma (javascript:, data:…), il faut donc vérifier le schéma
     * explicitement — un lien stocké devient un href cliquable dans les
     * fiches, les popups et le panneau de modération.
     */
    public static function urlHttpValide(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $value = trim($value);
        if ($value === '' || mb_strlen($value) > 500) {
            return false;
        }

        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        return in_array(parse_url($value, PHP_URL_SCHEME), ['http', 'https'], true);
    }

    /**
     * Décode le payload d'une contribution en tableau, qu'il soit déjà
     * décodé par le cast Eloquent ou stocké en chaîne JSON brute.
     *
     * @return array<string, mixed>
     */
    public static function payloadArray(Contribution $c): array
    {
        $payload = $c->payload_json ?? [];
        $payload = is_array($payload) ? $payload : (json_decode((string) $payload, true) ?: []);

        return is_array($payload) ? $payload : [];
    }

    /**
     * Normalise une liste de communes en codes INSEE distincts : accepte
     * « communes » d'un ajout ([{code, nom}…]) comme « codes » d'un
     * retrait (["34087"]…), en ignorant les entrées invalides.
     *
     * @return array<int, string>
     */
    protected function codesFromPayload(mixed $entrees): array
    {
        if (! is_array($entrees)) {
            return [];
        }
        $codes = [];
        foreach ($entrees as $entree) {
            $code = is_array($entree) ? (string) ($entree['code'] ?? '') : (string) $entree;
            if ($code !== '' && ! in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * Crée les communes d'un projet issu d'une contribution : libellé,
     * département, région, EPCI, coordonnées et démographie depuis
     * geo.api.gouv.fr (mis en cache dans geo_cache comme le collect).
     *
     * M24 : les détails sont PRÉCHARGÉS par l'appelant (avant toute
     * écriture) — un code inconnu ou une indisponibilité amont a déjà
     * fait échouer l'application en amont, aucune commune fictive n'est
     * insérée sur un null.
     *
     * @param  array<int, array{code?: string, nom?: string}>  $communes
     * @param  array<string, array{statut: string, nom: ?string, lon: float, lat: float, population: ?int, surface_km2: ?float, departement: ?string, region: ?string, epci: ?string}>  $details  détails préchargés indexés par code INSEE
     */
    protected function createCommunes(string $projetId, array $communes, array $details = []): void
    {
        $rows = [];
        $seen = [];
        foreach ($communes as $commune) {
            $code = (string) ($commune['code'] ?? '');
            if ($code === '' || isset($seen[$code])) {
                continue;
            }
            $seen[$code] = true;

            // Repli défensif : un code sans détail préchargé est resynchronisé
            // ici ; s'il est inconnu ou si l'API est indisponible, la commune
            // n'est PAS insérée (jamais de publication sur un null, M24).
            $detail = $details[$code] ?? $this->geocode->communeDetail($code);
            if ($detail['statut'] !== 'ok') {
                continue;
            }

            $rows[] = [
                'projet_id' => $projetId,
                'code_geographique' => $code,
                'libelle_geographique' => $detail['nom'] ?? ($commune['nom'] ?? null),
                'epci' => $detail['epci'] ?? null,
                'departement' => $detail['departement'] ?? null,
                'libelle_departement' => $detail['departement'] !== null
                    ? $this->departements->label($detail['departement'])
                    : null,
                'region' => isset($detail['region']) ? $this->regions->normalizeToLabel($detail['region']) : null,
                'lon' => $detail['lon'],
                'lat' => $detail['lat'],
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
            // M38 : préserver les null — (int) null === 0 écrirait
            // « annee_debut = 0 » lors d'une restauration de snapshot.
            'annee_debut' => $p !== null && $p->annee_debut !== null ? (int) $p->annee_debut : null,
            'annee_fin' => $p !== null && $p->annee_fin !== null ? (int) $p->annee_fin : null,
        ];
    }

    public static function payloadFromInput(array $input): array
    {
        $p = [];
        foreach (['statut_suggere', 'annee_debut_suggeree', 'annee_fin_suggeree', 'structure_porteuse', 'note', 'lien', 'texte', 'source'] as $key) {
            if (! empty($input[$key])) {
                $p[$key] = (string) $input[$key];
            }
        }

        // Périmètre géographique : les listes de communes (ajout) et de
        // codes INSEE (retrait) restent des tableaux dans le payload.
        if (! empty($input['communes']) && is_array($input['communes'])) {
            $p['communes'] = array_values(array_map(
                fn (array $c) => ['code' => (string) $c['code'], 'nom' => $c['nom'] ?? null],
                $input['communes'],
            ));
        }
        if (! empty($input['codes']) && is_array($input['codes'])) {
            $p['codes'] = array_values(array_map('strval', $input['codes']));
        }

        return $p;
    }

    public function formatDate(?string $value): ?string
    {
        return $value ? Carbon::parse($value)->toDateTimeString() : null;
    }
}

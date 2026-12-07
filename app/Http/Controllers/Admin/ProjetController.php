<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ProjectAlias;
use App\Models\ProjectExclusion;
use App\Models\Projet;
use App\Services\DoublonSuspectService;
use App\Services\ProjectMergeService;
use App\Support\LocalTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProjetController extends Controller
{
    /**
     * Fusionne un projet doublon (résolu par l'URL) dans un projet
     * canonique : alias + union des données sans perte, redirection 301
     * de l'ancien slug, snapshot de rollback et journal d'audit.
     */
    public function fusion(Request $request, Projet $projet, ProjectMergeService $service): JsonResponse
    {
        $validated = $request->validate([
            // projets.id est un string(1000) : les id legacy dépassent 120 caractères.
            'canonique_id' => ['required', 'string', 'max:1000'],
            'motif' => ['nullable', 'string', 'max:500'],
        ]);

        $result = $service->merge(
            $projet->id,
            $validated['canonique_id'],
            $validated['motif'] ?? null,
            'panneau-admin',
            $request->user()?->email,
        );

        if (! $result['ok']) {
            return response()->json(['error' => $result['error'] ?? 'Fusion impossible.'], 400);
        }

        return response()->json(['ok' => true, 'stats' => $result['stats']]);
    }

    /**
     * Bouton « Ce n'est pas un doublon » de /verify : un admin tranche que
     * les projets homonymes sont des ABC distincts. Les notes automatiques
     * « Doublon suspect » du groupe sont retirées et ne seront pas
     * recréées au collect suivant ; la décision est journalisée.
     */
    public function nonDoublon(Request $request, Projet $projet, DoublonSuspectService $service): JsonResponse
    {
        $validated = $request->validate([
            'motif' => ['nullable', 'string', 'max:500'],
        ]);

        $result = $service->marquerNonDoublon(
            $projet->id,
            $validated['motif'] ?? null,
            $request->user()?->email,
        );

        if (! $result['ok']) {
            return response()->json(['error' => $result['error'] ?? 'Action impossible.'], 400);
        }

        return response()->json([
            'ok' => true,
            'homonymes' => $result['homonymes'],
            'notes_retirees' => $result['notes_retirees'],
        ]);
    }

    /**
     * Renomme un projet dont le nom source est générique ou erroné (ex. « Atlas
     * de la Biodiversité Communale » pour l'ABC de Vitré en cours). Réservé
     * aux admins et modérateurs (le renommage change le slug, donc l'URL). La
     * correction va dans `nom_corrige` : le nom brut de la source reste intact
     * et le collect ne l'écrasera jamais. Le slug est régénéré d'après le nom
     * affiché et l'ancien slug devient un alias (redirection 301, jamais de
     * 404). Si le nom saisi est identique au nom source, la correction est
     * simplement retirée. Journal d'audit systématique.
     */
    public function renommer(Request $request, Projet $projet, DoublonSuspectService $doublons): JsonResponse
    {
        $validated = $request->validate([
            // projets.nom est un text : les noms longs (communes multiples) dépassent 120 caractères.
            'nom' => ['required', 'string', 'max:1000'],
            'motif' => ['nullable', 'string', 'max:500'],
        ]);

        $nom = trim($validated['nom']);
        $avant = [
            'projet_id' => $projet->id,
            'nom' => $projet->nom,
            'nom_corrige' => $projet->nom_corrige,
            'slug' => $projet->slug,
        ];

        $projet->nom_corrige = $nom === $projet->nom ? null : $nom;

        $nouveauSlug = Projet::makeUniqueSlug($projet->nom_affiche, $projet->id);
        if ($nouveauSlug !== $projet->slug) {
            ProjectAlias::updateOrCreate(
                ['alias_slug' => $projet->slug],
                [
                    'project_id' => $projet->id,
                    'alias_project_id' => null,
                    'source' => 'renommage',
                    'motif' => $validated['motif'] ?? null,
                    'created_by' => $request->user()?->email,
                ],
            );
            $projet->slug = $nouveauSlug;
        }
        $projet->save();

        // La correction humaine du nom tranche l'ambiguïté « Doublon
        // suspect » portée par le nom source (générique ou homonyme).
        $notesRetirees = $doublons->retirerNotesDoublonProjet($projet->id);

        AuditLog::create([
            'contribution_id' => null,
            'action' => 'projet_renomme',
            'avant' => json_encode($avant),
            'apres' => json_encode([
                'projet_id' => $projet->id,
                'nom' => $projet->nom,
                'nom_corrige' => $projet->nom_corrige,
                'slug' => $projet->slug,
                'notes_doublon_retirees' => $notesRetirees,
            ]),
            'par_admin' => $request->user()?->email,
        ]);

        return response()->json(['ok' => true, 'nom' => $projet->nom_affiche, 'slug' => $projet->slug, 'notes_retirees' => $notesRetirees]);
    }

    /**
     * Recherche de projets (id, nom, structure) pour choisir le projet
     * canonique lors d'une fusion depuis le panneau. Insensible à la
     * casse sur PostgreSQL comme sur SQLite. Cherche aussi dans le nom
     * corrigé : c'est le nom affiché publiquement.
     */
    public function recherche(Request $request): JsonResponse
    {
        $q = mb_strtolower(trim((string) $request->query('q', '')));

        $rows = Projet::query()
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w
                ->whereRaw('lower(COALESCE(nom_corrige, nom)) like ?', ["%{$q}%"])
                ->orWhereRaw('lower(structure_porteuse) like ?', ["%{$q}%"])))
            ->orderByRaw('lower(COALESCE(nom_corrige, nom))')
            ->limit(15)
            ->get(['id', 'nom', 'nom_corrige', 'structure_porteuse', 'annee_debut', 'annee_fin', 'statut', 'source'])
            ->map(fn (Projet $p) => [
                'id' => $p->id,
                'nom' => $p->nom_affiche,
                'nom_source' => $p->nom,
                'structure_porteuse' => $p->structure_porteuse,
                'annee_debut' => $p->annee_debut,
                'annee_fin' => $p->annee_fin,
                'statut' => $p->statut,
                'source' => $p->source,
            ]);

        return response()->json(['projets' => $rows]);
    }

    /**
     * Supprime un projet jugé erroné (cascade : communes, snapshots,
     * enrichissements, vérifications, contributions) et l'exclut du prochain
     * collect, avec trace d'audit.
     */
    public function destroy(Request $request, Projet $projet): JsonResponse
    {
        $motif = $request->input('motif');

        ProjectExclusion::updateOrCreate(
            ['projet_id' => $projet->id],
            [
                'motif' => $motif ?: null,
                'par_admin' => $request->user()?->email,
            ],
        );

        AuditLog::create([
            'contribution_id' => null,
            'action' => 'projet_supprime',
            'avant' => json_encode(['projet_id' => $projet->id, 'nom' => $projet->nom]),
            'apres' => null,
            'par_admin' => $request->user()?->email,
        ]);

        $projet->delete();

        return response()->json(['ok' => true]);
    }

    /**
     * Liste des exclusions en cours (avec le nom du projet s'il existe encore,
     * sinon un projet « fantôme » supprimé mais toujours exclu).
     */
    public function index(): JsonResponse
    {
        $rows = ProjectExclusion::query()
            ->orderByDesc('created_at')
            ->get()
            ->map(function (ProjectExclusion $e) {
                return [
                    'projet_id' => $e->projet_id,
                    'motif' => $e->motif,
                    'par_admin' => $e->par_admin,
                    'cree_le' => LocalTime::heure($e->created_at),
                    'existe' => Projet::whereKey($e->projet_id)->exists(),
                ];
            });

        return response()->json(['exclusions' => $rows]);
    }

    /**
     * Lève une exclusion (laisse le collect ré-importer le projet).
     */
    public function unexclude(Request $request, string $projet): JsonResponse
    {
        ProjectExclusion::where('projet_id', $projet)->delete();

        AuditLog::create([
            'contribution_id' => null,
            'action' => 'exclusion_retiree',
            'avant' => json_encode(['projet_id' => $projet]),
            'apres' => null,
            'par_admin' => $request->user()?->email,
        ]);

        return response()->json(['ok' => true]);
    }

    /**
     * Export CSV du journal d'audit (fusions, suppressions, levées
     * d'exclusion, tranchages « non-doublon », vérifications manuelles)
     * pour contrôle.
     */
    public function export(Request $request): StreamedResponse
    {
        $logs = AuditLog::query()
            ->whereIn('action', ['fusion', 'projet_supprime', 'projet_renomme', 'exclusion_retiree', 'doublon_non_confirme', 'verification'])
            ->orderByDesc('created_at')
            ->get();
        $exclusions = ProjectExclusion::query()->orderByDesc('created_at')->get();
        $now = LocalTime::heure(now());

        $stream = function () use ($logs, $exclusions, $now) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Journal ABC - export du '.$now], ';');
            fputcsv($out, ['']);
            fputcsv($out, ['ACTIONS']);
            fputcsv($out, ['date', 'action', 'projet_id', 'nom', 'par_admin'], ';');
            foreach ($logs as $log) {
                $avant = json_decode($log->avant ?? 'null', true) ?: [];
                $apres = json_decode($log->apres ?? 'null', true) ?: [];
                fputcsv($out, [
                    LocalTime::heure($log->created_at),
                    $log->action,
                    $apres['projet_id'] ?? $avant['projet_id'] ?? $avant['doublon']['id'] ?? $log->contribution_id ?? '',
                    $apres['nom'] ?? $avant['nom'] ?? $avant['doublon']['nom'] ?? '',
                    $log->par_admin ?? '',
                ], ';');
            }
            fputcsv($out, ['']);
            fputcsv($out, ['EXCLUSIONS EN COURS']);
            fputcsv($out, ['date', 'projet_id', 'motif', 'par_admin'], ';');
            foreach ($exclusions as $e) {
                fputcsv($out, [
                    LocalTime::heure($e->created_at),
                    $e->projet_id,
                    $e->motif ?? '',
                    $e->par_admin ?? '',
                ], ';');
            }
            fclose($out);
        };

        $filename = 'audit-abc-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload($stream, $filename, ['Content-Type' => 'text/csv; charset=utf-8; header=present']);
    }
}

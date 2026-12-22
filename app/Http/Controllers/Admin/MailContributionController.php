<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Contribution;
use App\Models\Projet;
use App\Models\User;
use App\Services\ContributionService;
use App\Support\ContributionDiff;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Boutons Valider / Refuser des mails de notification : URLs signées
 * (expiration 7 jours). La validation ne s'applique plus en GET : le lien
 * signé ouvre une page de confirmation (connexion requise avec le compte
 * destinataire « pour »), et c'est un POST authentifié + CSRF qui applique
 * la correction. Un scanner de messagerie, un préchargement de client mail
 * ou un lien transféré ne peuvent donc plus publier une proposition sans
 * action humaine authentifiée.
 *
 * Le bouton Refuser ne rejette pas directement : le choix de la ou des
 * raisons se fait dans la file « En attente » du panneau.
 */
class MailContributionController extends Controller
{
    /**
     * Page de confirmation de la validation (GET signé) : renvoi vers la
     * connexion si le visiteur n'est pas authentifié, refus de tout compte
     * autre que le destinataire « pour » (ou sans rôle de modération),
     * puis récapitulatif de la proposition et formulaire de confirmation.
     */
    public function confirmer(Request $request, int $id, int $pour): View|RedirectResponse
    {
        if (! $request->user()) {
            // redirect()->guest mémorise l'URL prévue : après connexion,
            // le modérateur revient sur cette page de confirmation.
            return redirect()->guest(route('login'));
        }

        $this->verifierDestinataire($request->user(), $pour);

        $contribution = Contribution::find($id);
        if (! $contribution || $contribution->statut !== 'en_attente') {
            return $this->retour('deja');
        }

        return view('mail-contribution-confirm', [
            'contribution' => $contribution,
            'projet' => $contribution->projet_id !== null ? Projet::query()->find($contribution->projet_id) : null,
            'lignes' => ContributionDiff::lignes($contribution),
            'source' => (string) (ContributionService::payloadArray($contribution)['source'] ?? '—'),
            'pour' => $pour,
        ]);
    }

    /**
     * Validation effective (POST authentifié + CSRF) : réservée au compte
     * destinataire du mail, toujours habilité à la modération. L'action est
     * créditée à ce compte.
     */
    public function valider(Request $request, ContributionService $service, int $id, int $pour): RedirectResponse
    {
        $this->verifierDestinataire($request->user(), $pour);

        $contribution = Contribution::find($id);
        if (! $contribution || $contribution->statut !== 'en_attente') {
            return $this->retour('deja');
        }

        $result = $service->applyContribution($id, $request->user()->name);
        if (! ($result['ok'] ?? false)) {
            return $this->retour('erreur');
        }

        return $this->retour('validee');
    }

    public function refuser(int $id, int $pour): RedirectResponse
    {
        $this->destinataire($pour);

        $contribution = Contribution::find($id);
        if (! $contribution || $contribution->statut !== 'en_attente') {
            return $this->retour('deja');
        }

        // Le choix des raisons de refus se fait dans le panneau : on
        // atterrit sur la file « En attente » avec le formulaire de refus
        // directement ouvert sur la proposition (paramètre cid).
        return $this->retour('refuser', $id);
    }

    /**
     * Le visiteur authentifié doit être le destinataire « pour » du mail,
     * avec un rôle de modération toujours valide : un lien transféré à un
     * tiers (même connecté) ne fait rien.
     */
    private function verifierDestinataire(User $user, int $pour): void
    {
        abort_unless($user->id === $pour, 403);
        abort_unless($user->hasRole('admin') || $user->hasRole('moderateur'), 403);
    }

    /**
     * Le compte destinataire du mail doit toujours être habilité à la
     * modération : un lien transféré à un tiers non habilité ne fait rien.
     */
    private function destinataire(int $id): User
    {
        $user = User::findOrFail($id);
        abort_unless($user->hasRole('admin') || $user->hasRole('moderateur'), 403);

        return $user;
    }

    private function retour(string $mail, ?int $cid = null): RedirectResponse
    {
        $url = '/admin/contributions?statut=en_attente&mail='.$mail;
        if ($cid !== null) {
            $url .= '&cid='.$cid;
        }

        return redirect()->to($url);
    }
}

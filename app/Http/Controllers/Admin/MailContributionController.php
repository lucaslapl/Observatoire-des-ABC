<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Contribution;
use App\Models\User;
use App\Services\ContributionService;
use Illuminate\Http\RedirectResponse;

/**
 * Boutons Valider / Refuser des mails de notification : URLs signées à
 * usage unique (expiration 7 jours, middleware « signed »). L'URL porte
 * l'identifiant du destinataire (« pour ») : l'action est créditée au
 * modérateur qui clique, et refuse de s'exécuter pour un compte qui
 * n'est plus habilité.
 *
 * Le bouton Refuser ne rejette pas directement : le choix de la ou des
 * raisons se fait dans la file « En attente » du panneau.
 */
class MailContributionController extends Controller
{
    public function valider(ContributionService $service, int $id, int $pour): RedirectResponse
    {
        $admin = $this->destinataire($pour);

        $contribution = Contribution::find($id);
        if (! $contribution || $contribution->statut !== 'en_attente') {
            return $this->retour('deja');
        }

        $result = $service->applyContribution($id, $admin->name);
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

<?php

namespace App\Mail;

use App\Models\Contribution;
use App\Models\Projet;
use App\Models\User;
use App\Services\ContributionService;
use App\Support\ContributionDiff;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\URL;

/**
 * Notification d'une nouvelle proposition anonyme à chaque admin et
 * modérateur actif : diff avant/après, source et boutons Valider /
 * Refuser via des URLs signées (expiration 7 jours).
 *
 * L'URL porte l'identifiant du destinataire (« pour ») : le lien signé
 * ouvre une page de confirmation et la validation effective est un POST
 * authentifié réservé à ce compte (jamais appliquée en GET — ni scanner
 * de messagerie ni lien transféré ne peuvent publier à la place du
 * modérateur).
 */
class ContributionAnonymeRecue extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Contribution $contribution,
        public readonly User $destinataire,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(config('abc.contact_email'), config('mail.from.name')),
            subject: 'Observatoire des ABC — proposition anonyme à modérer',
        );
    }

    public function content(): Content
    {
        $c = $this->contribution;
        $projet = Projet::query()->find($c->projet_id);
        $payload = ContributionService::payloadArray($c);

        $lignes = '';
        foreach (ContributionDiff::lignes($c) as $ligne) {
            $lignes .= '<tr>'
                .'<td style="padding: 4px 12px 4px 0; color: #6b7280;">'.e($ligne['champ']).'</td>'
                .'<td style="padding: 4px 12px; color: #b91c1c; text-decoration: line-through;">'.e((string) $ligne['actuel']).'</td>'
                .'<td style="padding: 4px 0 4px 12px; color: #14532d; font-weight: bold;">'.e($ligne['propose']).'</td>'
                .'</tr>';
        }

        $source = e((string) ($payload['source'] ?? '—'));
        $commentaire = $c->commentaire ? '<p style="border-left: 3px solid #94a3b8; padding-left: 12px; color: #475569;">'.nl2br(e($c->commentaire)).'</p>' : '';
        $reference = e((string) $c->reference);
        $nomProjet = $projet !== null ? e($projet->nom_affiche) : e((string) $c->projet_id);
        $lienProjet = $projet !== null
            ? '<a href="'.e(route('abc.show', $projet->slug)).'">'.$nomProjet.'</a>'
            : $nomProjet;

        $valider = URL::temporarySignedRoute('admin.mail.contributions.valider', now()->addDays(7), [
            'id' => $c->id,
            'pour' => $this->destinataire->id,
        ]);
        $refuser = URL::temporarySignedRoute('admin.mail.contributions.refuser', now()->addDays(7), [
            'id' => $c->id,
            'pour' => $this->destinataire->id,
        ]);

        return new Content(htmlString: <<<HTML
        <!DOCTYPE html>
        <html lang="fr">
        <body style="font-family: sans-serif; color: #1f2937;">
            <h2 style="margin-bottom: 4px;">Proposition anonyme en attente de modération</h2>
            <p style="color: #6b7280; margin-top: 0;">Observatoire des ABC — référence {$reference}</p>
            <p>Un visiteur sans compte propose une correction sur la fiche
                {$lienProjet}.</p>
            <table style="border-collapse: collapse; margin: 12px 0;">
                <tr>
                    <th align="left" style="padding: 4px 12px 4px 0; color: #6b7280;">Champ</th>
                    <th align="left" style="padding: 4px 12px; color: #b91c1c;">Actuel</th>
                    <th align="left" style="padding: 4px 0 4px 12px; color: #14532d;">Proposé</th>
                </tr>
                {$lignes}
            </table>
            <p><strong>Source :</strong> {$source}</p>
            {$commentaire}
            <p style="margin: 24px 0;">
                <a href="{$valider}" style="background: #15803d; color: #fff; padding: 10px 18px; border-radius: 6px; text-decoration: none; margin-right: 8px;">Valider</a>
                <a href="{$refuser}" style="background: #b91c1c; color: #fff; padding: 10px 18px; border-radius: 6px; text-decoration: none;">Refuser</a>
            </p>
            <p style="color: #6b7280; font-size: 13px;">
                Ces liens expirent dans 7 jours. Le bouton « Valider » ouvre une page de
                confirmation : connectez-vous avec le compte destinataire de ce mail puis
                confirmez — la correction n'est jamais publiée par le seul clic sur le lien.
                Une proposition ne peut être traitée qu'une fois : une fois validée ou refusée,
                tout clic ultérieur affiche « déjà traitée ».
                Le bouton « Refuser » ouvre la file d'attente du panneau d'administration
                avec le formulaire de refus de cette proposition directement ouvert.
                Vous pouvez aussi modérer depuis <a href="{route('admin.contributions')}?statut=en_attente">le panneau</a>.
            </p>
        </body>
        </html>
        HTML);
    }
}

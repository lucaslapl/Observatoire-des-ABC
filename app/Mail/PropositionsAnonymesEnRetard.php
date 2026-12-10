<?php

namespace App\Mail;

use App\Models\Contribution;
use App\Models\Projet;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Rappel automatique : propositions anonymes en attente depuis plus de
 * 7 jours, envoyé à chaque admin et modérateur actif. Le contributeur
 * ne peut pas être relancé (aucune donnée de contact collectée) : la
 * file ne doit pas dormir.
 *
 * @phpstan-type Proposition Contribution
 */
class PropositionsAnonymesEnRetard extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, Contribution>  $propositions
     */
    public function __construct(
        public readonly array $propositions,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(config('abc.contact_email'), config('mail.from.name')),
            subject: 'Observatoire des ABC — propositions anonymes en attente depuis plus de 7 jours',
        );
    }

    public function content(): Content
    {
        $lignes = '';
        foreach ($this->propositions as $c) {
            $nom = Projet::query()->whereKey($c->projet_id)->value('nom');
            $lignes .= '<tr>'
                .'<td style="padding: 4px 12px 4px 0;">'.e((string) $c->reference).'</td>'
                .'<td style="padding: 4px 12px;">'.e($nom ?? (string) $c->projet_id).'</td>'
                .'<td style="padding: 4px 0 4px 12px; color: #6b7280;">'.e($c->created_at?->format('d/m/Y')).'</td>'
                .'</tr>';
        }

        $file = route('admin.contributions').'?statut=en_attente';

        return new Content(htmlString: <<<HTML
        <!DOCTYPE html>
        <html lang="fr">
        <body style="font-family: sans-serif; color: #1f2937;">
            <h2 style="margin-bottom: 4px;">Propositions anonymes en attente depuis plus de 7 jours</h2>
            <p style="color: #6b7280; margin-top: 0;">Observatoire des ABC — rappel automatique</p>
            <p>Ces propositions de correction sans compte attendent une modération :</p>
            <table style="border-collapse: collapse; margin: 12px 0;">
                <tr>
                    <th align="left" style="padding: 4px 12px 4px 0; color: #6b7280;">Référence</th>
                    <th align="left" style="padding: 4px 12px; color: #6b7280;">Fiche visée</th>
                    <th align="left" style="padding: 4px 0 4px 12px; color: #6b7280;">Reçue le</th>
                </tr>
                {$lignes}
            </table>
            <p>La file d'attente est accessible dans le <a href="{$file}">panneau d'administration</a>.</p>
        </body>
        </html>
        HTML);
    }
}

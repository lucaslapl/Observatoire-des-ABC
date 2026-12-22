<?php

namespace App\Services;

use App\Mail\ContributionAnonymeRecue;
use App\Models\AuditLog;
use App\Models\Contribution;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Canal de contribution anonyme : tout visiteur, sans compte, peut
 * proposer une correction sur une fiche projet. La proposition part en
 * file (statut « en_attente ») et n'est appliquée qu'après validation
 * par un admin ou modérateur — contrairement aux inscrits vérifiés dont
 * les corrections sont publiées immédiatement (modération a posteriori).
 *
 * Le canal ne collecte aucune donnée personnelle : ni nom, ni email, ni
 * compte. L'IP est hashée en HMAC (secret applicatif) pour le seul
 * plafond anti-spam, purgée après 30 jours, et ne sort jamais de la
 * table (ni journal d'audit, ni exports, ni API, ni pages publiques).
 */
class ContributionAnonymeService
{
    /**
     * Liste fermée des champs correctibles sans compte (règle serveur,
     * pas seulement un choix de liste déroulante) : statut de la
     * démarche, dates, porteur, périmètre/communes, lien officiel.
     * Interdits sans compte : création d'ABC, notes libres, signalement
     * « n'existe pas », et a fortiori les blocs patrimoine INPN,
     * actualités et financements (aucun type de contribution ne les
     * porte : ils ne sont pas attaquables par construction).
     */
    public const TYPES_ANONYMES = ['statut', 'date_debut', 'structure_porteuse', 'lien', 'commune_ajout', 'commune_retrait'];

    /** Plafond anti-spam : propositions anonymes sur 7 jours glissants par IP hashée. */
    public const MAX_ANONYMES_7J = 20;

    /** Délai de purge du hash d'IP (jours) : base légale, intérêt légitime. */
    public const PURGE_IP_JOURS = 30;

    /** Durée de validité du défi captcha maison (secondes). */
    public const CAPTCHA_TTL = 600;

    /** Délai minimal de remplissage du formulaire (secondes). */
    public const DELAI_REMPLISSAGE_S = 3;

    /** Raisons de refus sélectionnables par la modération (codes => libellés publics). */
    public const RAISONS_REFUS = [
        'statut_incorrect' => 'statut incorrect',
        'dates_incorrectes' => 'dates incorrectes',
        'porteur_incorrect' => 'porteur incorrect',
        'perimetre_incorrect' => 'périmètre / communes incorrects',
        'lien_invalide' => 'lien officiel invalide ou incorrect',
        'source_insuffisante' => 'source insuffisante, incorrecte ou peu fiable',
        'contreverification_negative' => 'contrevérification négative (la source ne confirme pas la correction)',
        'doublon' => "doublon d'une proposition déjà traitée",
        'hors_perimetre' => 'hors périmètre des corrections autorisées',
        'inapproprie_spam' => 'contenu inapproprié / spam',
    ];

    /**
     * Raison « contenu inapproprié / spam » : affichage public générique,
     * sans reproduire le contenu proposé.
     */
    public const RAISON_SPAM = 'inapproprie_spam';

    public const TEXTE_SPAM_PUBLIC = 'proposition non conforme aux règles de contribution';

    /**
     * HMAC de l'IP avec le secret applicatif (APP_KEY) : jamais d'IP en
     * clair sur le canal anonyme. Le hash ne permet pas de remonter à
     * l'IP, il sert uniquement au plafond anti-spam.
     */
    public static function hashIp(string $ip): string
    {
        return hash_hmac('sha256', $ip, (string) config('app.key'));
    }

    /**
     * Défi captcha maison (somme de deux chiffres), signé en HMAC et
     * borné dans le temps : aucun service tiers, aucun état serveur.
     *
     * @return array{a: int, b: int, expire: int, sig: string}
     */
    public function challenge(): array
    {
        $a = random_int(1, 9);
        $b = random_int(1, 9);
        $expire = (int) now()->getTimestamp() + self::CAPTCHA_TTL;

        return [
            'a' => $a,
            'b' => $b,
            'expire' => $expire,
            'sig' => $this->signatureChallenge($a, $b, $expire),
        ];
    }

    /**
     * Vérifie la réponse au captcha : signature HMAC valide, défi non
     * expiré, somme exacte.
     */
    public function captchaValide(int $a, int $b, int $expire, string $sig, int $reponse): bool
    {
        if ($expire < (int) now()->getTimestamp() || ! hash_equals($this->signatureChallenge($a, $b, $expire), $sig)) {
            return false;
        }

        return $reponse === $a + $b;
    }

    private function signatureChallenge(int $a, int $b, int $expire): string
    {
        return hash_hmac('sha256', "{$a}|{$b}|{$expire}", (string) config('app.key'));
    }

    /**
     * Contrôle de la source : longueur plafonnée ; toute valeur qui se
     * présente comme une URL (schéma présent) doit être bien formée et en
     * http/https uniquement — tout autre schéma (javascript:, data:…) est
     * refusé. Une référence textuelle (ex. « arrêté du 12 mars 2025 »)
     * reste acceptée.
     */
    public static function sourceValide(string $source): bool
    {
        $source = trim($source);

        if ($source === '' || mb_strlen($source) > 500) {
            return false;
        }

        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $source) === 1 || preg_match('~^www\.~i', $source) === 1) {
            if (preg_match('~^www\.~i', $source) === 1) {
                $source = 'https://'.$source;
            }

            return (bool) filter_var($source, FILTER_VALIDATE_URL)
                && in_array(parse_url($source, PHP_URL_SCHEME), ['http', 'https'], true);
        }

        return true;
    }

    /**
     * Plafond anti-spam atteint pour cette IP hashée ?
     */
    public function plafondAtteint(string $ipHash): bool
    {
        return Contribution::query()
            ->where('ip_hash', $ipHash)
            ->where('created_at', '>=', now()->subDays(7))
            ->count() >= self::MAX_ANONYMES_7J;
    }

    /**
     * Numéro de référence court et lisible (ex. « A-7KD3M9 ») : alphabet
     * sans caractères ambigus, unicité garantie en base.
     */
    public static function nouvelleReference(): string
    {
        do {
            $reference = 'A-'.strtoupper(Str::random(6));
        } while (Contribution::query()->where('reference', $reference)->exists());

        return $reference;
    }

    /**
     * Enregistre une proposition anonyme : statut « en_attente », aucune
     * donnée personnelle (IP hashée uniquement, jamais en clair), entrée
     * au journal d'audit, notification des admins et modérateurs actifs.
     *
     * @param  array<string, mixed>  $payload  payload validé (porte la source)
     */
    public function proposer(string $projetId, string $type, array $payload, ?string $commentaire, string $ip, ?string $userAgent): Contribution
    {
        return DB::transaction(function () use ($projetId, $type, $payload, $commentaire, $ip, $userAgent): Contribution {
            $contribution = Contribution::create([
                'projet_id' => $projetId,
                'user_id' => null,
                'type' => $type,
                'payload_json' => $payload,
                'commentaire' => $commentaire,
                // Aucune IP en clair sur le canal anonyme : uniquement le
                // hash HMAC, purgé après 30 jours.
                'ip' => null,
                'ip_hash' => self::hashIp($ip),
                'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 200) : null,
                'statut' => 'en_attente',
                'licence_acceptee' => true,
                'tracking_token' => Str::random(48),
                'reference' => self::nouvelleReference(),
            ]);

            // Toute proposition anonyme entre au journal d'audit : aucun
            // hash d'IP n'y figure, uniquement l'identifiant interne.
            AuditLog::create([
                'contribution_id' => $contribution->id,
                'action' => 'proposition_anonyme',
                'avant' => null,
                'apres' => json_encode([
                    'projet_id' => $projetId,
                    'type' => $type,
                    'reference' => $contribution->reference,
                ], JSON_UNESCAPED_UNICODE),
                'par_admin' => null,
            ]);

            return $contribution;
        });
    }

    /**
     * Notifie chaque admin et modérateur actif d'une nouvelle proposition
     * anonyme : diff, source, et boutons Valider / Refuser via des URLs
     * signées à usage unique (7 jours d'expiration).
     */
    public function notifierModerateurs(Contribution $contribution): void
    {
        foreach ($this->moderateursActifs() as $user) {
            Mail::to($user->email)->send(new ContributionAnonymeRecue($contribution, $user));
        }
    }

    /**
     * Comptes actifs habilités à la modération : admins et modérateurs.
     *
     * @return array<int, User>
     */
    public function moderateursActifs(): array
    {
        return User::query()
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['admin', 'moderateur']))
            ->get()
            ->all();
    }

    /**
     * Refuse une proposition anonyme en attente : raisons choisies dans
     * la liste fermée (plusieurs possibles), reformulation publique
     * facultative, entrée au journal d'audit. Aucun email au contributeur
     * (pas de donnée de contact) : il suit sa proposition via le lien à
     * jeton et l'historique public.
     *
     * @param  array<int, string>  $raisons
     */
    public function refuser(Contribution $contribution, string $admin, array $raisons, ?string $note): void
    {
        DB::transaction(function () use ($contribution, $admin, $raisons, $note): void {
            // Verrou pessimiste + re-contrôle du statut DANS la transaction :
            // une validation concurrente (panneau ou lien email) ne peut
            // plus être écrasée par un refus tardif — et inversement via
            // applyContribution. Si la proposition a été traitée entre-
            // temps, on échoue explicitement plutôt que d'écrire un statut
            // contradictoire.
            $c = Contribution::whereKey($contribution->id)->lockForUpdate()->first();
            if (! $c || $c->statut !== 'en_attente') {
                throw ValidationException::withMessages([
                    'contribution' => ['Cette proposition a déjà été traitée entre-temps : rechargez la file d attente.'],
                ]);
            }

            $raisons = array_values(array_intersect($raisons, array_keys(self::RAISONS_REFUS)));

            $c->update([
                'statut' => 'refusee',
                'traite_par' => $admin,
                'traite_le' => now(),
                'raisons_refus_json' => $raisons,
                'note_admin' => $note,
            ]);

            AuditLog::create([
                'contribution_id' => $c->id,
                'action' => 'refusee',
                'avant' => json_encode(['projet_id' => $c->projet_id, 'statut' => 'en_attente']),
                'apres' => json_encode([
                    'projet_id' => $c->projet_id,
                    'raisons' => $raisons,
                ], JSON_UNESCAPED_UNICODE),
                'par_admin' => $admin,
            ]);
        });
    }

    /**
     * Libellés publics des raisons d'un refus : la raison « spam » est
     * affichée en texte générique, sans reproduire le contenu.
     *
     * @return array<int, string>
     */
    public static function raisonsPubliques(?array $raisons): array
    {
        $raisons = is_array($raisons) ? $raisons : [];

        return array_map(
            fn (string $code) => $code === self::RAISON_SPAM
                ? self::TEXTE_SPAM_PUBLIC
                : (self::RAISONS_REFUS[$code] ?? $code),
            array_values(array_intersect($raisons, array_keys(self::RAISONS_REFUS))),
        );
    }

    /**
     * Le contenu d'une proposition refusée « spam » n'est jamais
     * reproduit publiquement.
     */
    public static function estRefusSpam(?array $raisons): bool
    {
        return is_array($raisons) && in_array(self::RAISON_SPAM, $raisons, true);
    }

    /**
     * Propositions anonymes en attente depuis plus de N jours (rappel
     * automatique aux admins).
     *
     * @return array<int, Contribution>
     */
    public function enAttenteDepuis(int $jours): array
    {
        return Contribution::query()
            ->whereNull('user_id')
            ->where('statut', 'en_attente')
            ->where('created_at', '<', now()->subDays($jours))
            ->orderBy('created_at')
            ->get()
            ->all();
    }
}

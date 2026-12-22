<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Confirmation de modération — Observatoire des ABC</title>
    {{-- Page autonome (aucun asset Vite) : elle doit rester utilisable même
         si le build front est périmé, puisqu'elle est atteinte depuis un
         email. Tout est échappé avec e(). --}}
    <style>
        body { font-family: system-ui, sans-serif; color: #1f2937; max-width: 720px; margin: 32px auto; padding: 0 16px; line-height: 1.5; }
        h1 { font-size: 1.35rem; margin-bottom: 4px; }
        .ref { color: #6b7280; margin-top: 0; }
        table { border-collapse: collapse; margin: 16px 0; width: 100%; }
        th, td { text-align: left; padding: 6px 12px 6px 0; vertical-align: top; border-bottom: 1px solid #e5e7eb; }
        th { color: #6b7280; font-weight: 600; }
        .actuel { color: #b91c1c; text-decoration: line-through; }
        .propose { color: #14532d; font-weight: bold; }
        .source { border-left: 3px solid #94a3b8; padding-left: 12px; color: #475569; word-break: break-all; }
        form { margin: 24px 0; }
        button { background: #15803d; color: #fff; border: 0; padding: 10px 18px; border-radius: 6px; font-size: 1rem; cursor: pointer; }
        button:hover { background: #166534; }
        .annuler { margin-left: 12px; color: #6b7280; }
        .note { color: #6b7280; font-size: 0.85rem; }
    </style>
</head>
<body>
    <h1>Confirmation de modération</h1>
    <p class="ref">Observatoire des ABC — proposition {{ e((string) $contribution->reference) }}</p>

    <p>
        Vous êtes sur le point de <strong>valider</strong> la correction proposée sur la fiche
        @if ($projet)
            <a href="{{ route('abc.show', $projet->slug) }}">{{ e($projet->nom_affiche) }}</a>
        @else
            <strong>{{ e((string) $contribution->projet_id) }}</strong>
        @endif
        . La correction sera <strong>publiée immédiatement</strong> et l'action créditée à
        <strong>{{ e(auth()->user()->name) }}</strong>.
    </p>

    @if (count($lignes) > 0)
        <table>
            <tr>
                <th>Champ</th>
                <th>Actuel</th>
                <th>Proposé</th>
            </tr>
            @foreach ($lignes as $ligne)
                <tr>
                    <td>{{ e((string) $ligne['champ']) }}</td>
                    <td class="actuel">{{ e((string) $ligne['actuel']) }}</td>
                    <td class="propose">{{ e((string) $ligne['propose']) }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    <p class="source"><strong>Source :</strong> {{ e($source) }}</p>

    @if ($contribution->commentaire)
        <p class="source">{!! nl2br(e((string) $contribution->commentaire)) !!}</p>
    @endif

    <form method="POST" action="{{ route('admin.mail.contributions.valider.confirm', ['id' => $contribution->id, 'pour' => $pour]) }}">
        @csrf
        <button type="submit">Confirmer la validation</button>
        <a class="annuler" href="/admin/contributions?statut=en_attente">Annuler (retour au panneau)</a>
    </form>

    <p class="note">
        Cette page est atteinte via un lien signé reçu par email (validité 7 jours).
        La validation n'est appliquée qu'après ce clic de confirmation, en étant connecté
        avec le compte destinataire du mail. Vous pouvez aussi modérer depuis
        <a href="/admin/contributions?statut=en_attente">le panneau d'administration</a>.
    </p>
</body>
</html>

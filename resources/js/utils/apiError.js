// Traduction en français des erreurs axios pour les formulaires
// (corrections, verdicts, administration) : le message brut d'axios
// (« Request failed with status code 429 ») n'est pas présentable tel quel.

/**
 * Message d'erreur en français pour une erreur axios.
 * Le message fourni par le serveur (data.error / data.message) reste
 * prioritaire quand il existe et n'est pas le 429 générique de Laravel.
 *
 * @param {unknown} err erreur axios (ou autre)
 * @param {string} [prefixe='Erreur'] préfixe conservé pour compatibilité
 * @returns {string} message en français
 */
export function messageErreurApi(err, prefixe = 'Erreur') {
    const statut = err?.response?.status;
    const data = err?.response?.data;
    const serveur = (data && (data.error || data.message)) || null;

    if (statut === 429) {
        // Le limiteur renvoie l'en-tête Retry-After (secondes).
        const delai = Number(err.response.headers?.['retry-after']);
        const attente = Number.isFinite(delai) && delai > 0
            ? ` Patientez ${delai} seconde${delai > 1 ? 's' : ''} avant de réessayer.`
            : ' Patientez quelques instants avant de réessayer.';
        return `Trop de requêtes envoyées d’un coup.${attente}`;
    }
    if (statut === 401) return serveur ? `${prefixe} : ${serveur}` : `${prefixe} : connexion requise.`;
    if (statut === 403) return serveur ? `${prefixe} : ${serveur}` : `${prefixe} : action non autorisée.`;
    if (statut === 404) return serveur ? `${prefixe} : ${serveur}` : `${prefixe} : ressource introuvable.`;
    if (statut === 419) return `${prefixe} : votre session a expiré, rechargez la page.`;
    if (statut === 422) return serveur ? `${prefixe} : ${serveur}` : `${prefixe} : le formulaire est invalide.`;
    if (typeof statut === 'number' && statut >= 500) {
        return serveur ? `${prefixe} : ${serveur}` : `${prefixe} : une erreur est survenue de notre côté, réessayez dans un instant.`;
    }
    if (!err?.response) {
        return `${prefixe} : impossible de joindre le serveur, vérifiez votre connexion.`;
    }
    return `${prefixe} : ${serveur || `une erreur est survenue (code ${statut}).`}`;
}

// Clé localStorage et événement partagés entre ConsentBanner.vue et les liens
// « Cookies » des pieds de page : permettent de retirer son consentement à la
// mesure d'audience aussi simplement qu'il a été donné.
export const CONSENT_STORAGE_KEY = 'abc-consent';
export const CONSENT_REOPEN_EVENT = 'abc:consent:reopen';

export function reopenConsentChoice() {
    if (typeof window === 'undefined') {
        return;
    }

    window.localStorage.removeItem(CONSENT_STORAGE_KEY);
    window.dispatchEvent(new CustomEvent(CONSENT_REOPEN_EVENT));
}

/**
 * Chemins portant un secret dans l'URL : jeton de suivi d'une proposition
 * anonyme, URLs signées des mails de modération, jeton de réinitialisation
 * de mot de passe, lien de vérification d'email. Ces URL ne doivent
 * JAMAIS partir dans la mesure d'audience (Matomo) — ni au chargement de
 * la page, ni lors des navigations SPA.
 */
const SENSITIVE_PATHS = [
    '/contributions/suivi/',
    '/admin/mail/contributions/',
    '/reset-password/',
    '/verify-email/',
];

export function isSensitivePath(url) {
    try {
        // Base factice : seule la partie « pathname » nous intéresse, et
        // window n'existe pas pendant le SSR.
        const path = new URL(String(url || ''), 'https://example.invalid').pathname;
        return SENSITIVE_PATHS.some((prefix) => path.startsWith(prefix));
    } catch {
        return false;
    }
}

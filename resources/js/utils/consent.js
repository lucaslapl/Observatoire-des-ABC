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

// --- Chargement Matomo en singleton (M4) ---
// Drapeau au niveau MODULE : il survit aux démontages/remontages des
// composants lors des navigations SPA Inertia. L'ancienne variable locale à
// ConsentBanner était réinitialisée à chaque remontage → réinsertion de
// matomo.js et double comptage des pageviews (avec le handler `navigate`
// d'app.js). Désormais : UN seul responsable de l'initialisation et de la
// pageview initiale (ici), UN seul responsable des navigations (app.js).
let matomoCharge = false;

export function matomoEstCharge() {
    return matomoCharge;
}

/**
 * Charge le traceur Matomo UNE seule fois par session (script + pageview
 * initiale). Sans effet pendant le SSR, sur les chemins portant un secret,
 * ou si le traceur est déjà présent dans le DOM.
 */
export function loadMatomoOnce(tracking) {
    if (typeof window === 'undefined' || typeof document === 'undefined') {
        return; // SSR : jamais de traceur côté serveur
    }
    if (matomoCharge || !tracking?.matomo_url || !tracking?.matomo_site_id) {
        return;
    }
    // Pages à secret dans l'URL (jeton de suivi, liens signés, reset de mot
    // de passe) : ne jamais y charger le traceur, l'URL serait enregistrée.
    if (isSensitivePath(window.location.pathname)) {
        return;
    }
    // Garde additionnelle : le script ne doit exister qu'une fois dans le DOM.
    if (document.querySelector('script[data-abc-matomo]')) {
        matomoCharge = true;
        return;
    }

    matomoCharge = true;
    const url = tracking.matomo_url.replace(/\/$/, '');
    window._paq = window._paq || [];
    window._paq.push(['setTrackerUrl', url + '/matomo.php']);
    window._paq.push(['setSiteId', String(tracking.matomo_site_id)]);
    window._paq.push(['trackPageView']);
    window._paq.push(['enableLinkTracking']);
    const s = document.createElement('script');
    s.async = true; s.defer = true;
    s.src = url + '/matomo.js';
    s.dataset.abcMatomo = '1';
    document.head.appendChild(s);
}

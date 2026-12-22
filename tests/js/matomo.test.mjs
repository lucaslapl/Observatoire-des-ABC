import { test } from 'node:test';
import assert from 'node:assert/strict';

// Stub DOM minimal AVANT l'import du module : le drapeau du singleton est au
// niveau module, il persiste donc entre les tests de ce fichier (l'ordre
// compte : le test « chemin sensible » ne doit pas avoir chargé le traceur).
const scripts = [];
globalThis.window = {
    location: { pathname: '/contributions/suivi/jeton-secret' },
    _paq: undefined,
};
globalThis.document = {
    head: { appendChild: (s) => scripts.push(s) },
    createElement: () => ({ dataset: {} }),
    querySelector: (sel) => (scripts.length > 0 && sel.includes('data-abc-matomo') ? {} : null),
};

const { loadMatomoOnce, matomoEstCharge } = await import('../../resources/js/utils/consent.js');

const tracking = { matomo_url: 'https://stats.example.fr/', matomo_site_id: 3 };

test('loadMatomoOnce : jamais de traceur sur un chemin portant un secret', () => {
    loadMatomoOnce(tracking);
    assert.equal(scripts.length, 0);
    assert.equal(matomoEstCharge(), false);
    assert.equal(window._paq, undefined);
});

test('loadMatomoOnce : singleton — un seul script et une seule pageview initiale (M4)', () => {
    window.location.pathname = '/';

    loadMatomoOnce(tracking);
    // Remontage du composant en navigation SPA simulé : ne recharge rien.
    loadMatomoOnce(tracking);
    loadMatomoOnce(tracking);

    assert.equal(scripts.length, 1, 'le script matomo.js ne doit être inséré qu\'une fois');
    assert.equal(scripts[0].src, 'https://stats.example.fr/matomo.js');
    assert.equal(matomoEstCharge(), true);

    const pageviews = window._paq.filter((p) => p[0] === 'trackPageView');
    assert.equal(pageviews.length, 1, 'une seule pageview initiale, les navigations sont trackées par app.js');
});

test('loadMatomoOnce : sans configuration, rien ne se passe', () => {
    // Module déjà chargé : on vérifie juste que les gardes ne jettent pas.
    assert.doesNotThrow(() => loadMatomoOnce({}));
    assert.doesNotThrow(() => loadMatomoOnce(null));
});

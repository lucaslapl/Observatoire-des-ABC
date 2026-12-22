import './bootstrap';
import '../css/app.css';

import { createInertiaApp, router } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createSSRApp, h } from 'vue';
import { ZiggyVue } from '../../vendor/tightenco/ziggy';
import { isSensitivePath } from './utils/consent';

// Suivi Matomo des navigations SPA (le traceur est chargé par défaut, sauf
// refus — RGPD, voir ConsentBanner.vue). Les URL portant un secret (jeton
// de suivi, liens signés, reset de mot de passe) ne sont jamais trackées.
router.on('navigate', (event) => {
    if (!window._paq || isSensitivePath(event.detail.page.url)) {
        return;
    }
    window._paq.push(['setCustomUrl', event.detail.page.url]);
    window._paq.push(['setDocumentTitle', event.detail.page.props.site?.title ?? document.title]);
    window._paq.push(['trackPageView']);
});

// Anti-FOUC : les navigations Vite injectent les CSS des chunks au moment
// de l'import dynamique de la page. Si la feuille de style d'entrée
// (Bootstrap, layout) n'est pas encore appliquée à ce moment-là, le
// navigateur peut peindre la page re-rendue « brute » — seuls les chunks
// (bandeau InfoBanner, etc.) sont stylés (flash vu en production le
// 2026-12-03, cf. profils Firefox et captures CDP). On bloque donc
// l'import de la page tant que les <link rel="stylesheet"> du head ne
// sont pas chargés : les chunks ne peuvent ainsi jamais précéder la
// feuille d'entrée. En dev (Vite injecte le CSS via JS, pas de <link>)
// l'attente est immédiate ; en cas d'échec de chargement (404…), on
// continue après 3 s pour ne pas laisser une page blanche.
async function waitForEntrystyleSheet() {
    const links = [...document.querySelectorAll('link[rel="stylesheet"]')];
    if (links.length === 0) {
        return;
    }
    const deadline = Date.now() + 3000;
    while (links.some((link) => !link.sheet) && Date.now() < deadline) {
        await new Promise((resolve) => setTimeout(resolve, 10));
    }
}

createInertiaApp({
    resolve: async (name) => {
        await waitForEntrystyleSheet();
        return resolvePageComponent(
            `./Pages/${name}.vue`,
            import.meta.glob('./Pages/**/*.vue'),
        );
    },
    setup({ el, App, props, plugin }) {
        // M6 : createSSRApp hydrate le HTML rendu par le serveur SSR au lieu
        // de le détruire puis re-rendre (createApp). Sans SSR (local,
        // INERTIA_SSR_ENABLED=false), le conteneur #app est vide et Vue
        // 3.5 bascule automatiquement sur un montage client complet
        // (avertissement en dev uniquement) — le comportement local est
        // donc inchangé. Cf. ssr.js qui utilise déjà createSSRApp.
        return createSSRApp({ render: () => h(App, props) })
            .use(plugin)
            .use(ZiggyVue)
            .mount(el);
    },
    progress: {
        color: '#198754',
    },
});

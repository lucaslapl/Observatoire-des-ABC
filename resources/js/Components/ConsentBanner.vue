<script setup>
import { onMounted, onUnmounted, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { CONSENT_REOPEN_EVENT, CONSENT_STORAGE_KEY, loadMatomoOnce, matomoEstCharge } from '../utils/consent';

const page = usePage();
const tracking = page.props.site?.tracking || {};
const open = ref(false);

function showIfNeeded() {
    if (!hasTracking() || localStorage.getItem(CONSENT_STORAGE_KEY)) {
        return;
    }
    open.value = true;
}

function hasTracking() {
    return Boolean(tracking.matomo_url && tracking.matomo_site_id);
}

function choose(ok) {
    if (!hasTracking()) {
        return;
    }
    localStorage.setItem(CONSENT_STORAGE_KEY, ok ? 'accepted' : 'refused');
    if (ok) {
        loadMatomoOnce(tracking);
    } else if (matomoEstCharge() && window._paq) {
        // Arrête la mesure pour le reste de la session ; le refus mémorisé
        // empêche le chargement du traceur aux visites suivantes.
        window._paq.push(['optOut']);
    }
    open.value = false;
}

onMounted(() => {
    // Mesure d'audience anonyme exemptée de consentement (RGPD) : chargée
    // par défaut, sauf refus explicite. Singleton (M4) : un remontage du
    // composant en navigation SPA ne recharge rien.
    if (localStorage.getItem(CONSENT_STORAGE_KEY) !== 'refused') {
        loadMatomoOnce(tracking);
    }
    showIfNeeded();
    document.addEventListener('DOMContentLoaded', showIfNeeded);
    window.addEventListener(CONSENT_REOPEN_EVENT, showIfNeeded);
});

onUnmounted(() => {
    document.removeEventListener('DOMContentLoaded', showIfNeeded);
    window.removeEventListener(CONSENT_REOPEN_EVENT, showIfNeeded);
});
</script>

<template>
    <div v-if="open" class="consent-banner" role="dialog" aria-label="Consentement à la mesure d'audience">
        <div class="consent-body">
            <p>
                Ce site utilise une mesure d'audience anonyme (Matomo auto-hébergé) pour
                améliorer ses contenus : statistiques agrégées de fréquentation, sans revente
                ni recoupement de données. Elle est active par défaut et exemptée de
                consentement au titre de la mesure d'audience (RGPD). Vous pouvez vous y
                opposer à tout moment via le bouton « Refuser » ou le lien « Cookies » en pied
                de page — votre choix est mémorisé dans votre navigateur. Plus de détails dans
                la <a href="/confidentialite">politique de confidentialité</a>.
            </p>
            <div class="consent-actions">
                <button type="button" class="btn btn-sm btn-success" @click="choose(true)">Accepter</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" @click="choose(false)">Refuser</button>
            </div>
        </div>
    </div>
</template>

<style scoped>
.consent-banner {
    position: fixed; z-index: 1200; inset-inline: 0; bottom: 0;
    background: rgba(20, 40, 30, .97); color: #fff; padding: 12px 16px;
    box-shadow: 0 -3px 14px rgba(0, 0, 0, .35);
    display: flex; justify-content: center;
}
.consent-body { max-width: 900px; display: flex; gap: 16px; align-items: center; flex-wrap: wrap; font-size: .85rem; }
.consent-body p { margin: 0; flex: 1 1 280px; }
.consent-body a { color: #a7f3d0; }
.consent-actions { display: flex; gap: 8px; }
</style>

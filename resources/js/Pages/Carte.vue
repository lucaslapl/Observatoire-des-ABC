<script setup>
import Seo from '../Components/Seo.vue';
import MapExplorer from '../Components/MapExplorer.vue';
import ConsentBanner from '../Components/ConsentBanner.vue';
import InfoBanner from '../Components/InfoBanner.vue';

defineProps({
    meta: {
        type: Object,
        default: null,
    },
    isAdmin: {
        type: Boolean,
        default: false,
    },
});
</script>

<template>
    <div class="d-flex flex-column carte-page">
        <Seo
            title="Carte des Atlas de la Biodiversité Communale (ABC)"
            description="Carte interactive complète des Atlas de la Biodiversité Communale (ABC) en France : filtres par statut, région, période et commune, légende détaillée."
        />
        <!-- Bandeau de signalement en haut, comme sur les autres pages
             (le lien Contact reste aussi dans le pied de page via Layout). -->
        <InfoBanner />
        <MapExplorer :meta="meta" :is-admin="isAdmin" :compact-legend="false" :full-page="true" />

        <ConsentBanner />
    </div>
</template>

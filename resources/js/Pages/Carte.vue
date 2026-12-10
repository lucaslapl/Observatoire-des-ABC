<script setup>
import { computed, onMounted, ref } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import Seo from '../Components/Seo.vue';
import MapExplorer from '../Components/MapExplorer.vue';
import ConsentBanner from '../Components/ConsentBanner.vue';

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

const page = usePage();
const authUser = computed(() => page.props.auth?.user || null);

// Bandeau « contribuer » : masquable à la croix, choix persisté (localStorage).
const BANDEAU_CLE = 'abc.bandeau-contrib';
const bandeauMasque = ref(false);
onMounted(() => {
    bandeauMasque.value = window.localStorage.getItem(BANDEAU_CLE) === 'masque';
});
const fermerBandeau = () => {
    bandeauMasque.value = true;
    window.localStorage.setItem(BANDEAU_CLE, 'masque');
};
</script>

<template>
    <div class="d-flex flex-column carte-page">
        <Seo
            title="Carte des Atlas de la Biodiversité Communale (ABC)"
            description="Carte interactive complète des Atlas de la Biodiversité Communale (ABC) en France : filtres par statut, région, période et commune, légende détaillée."
        />
        <!-- Pas de bandeau de signalement de bug ici : la page /carte a déjà
             son propre bandeau « contribuer » (et le lien Contact reste dans
             le pied de page des autres pages via Layout). -->
        <div
            v-if="!bandeauMasque"
            class="alert alert-success rounded-0 mb-0 d-flex align-items-center gap-2"
            role="region"
            aria-label="Contribuer à l'Observatoire"
        >
            <i class="bi bi-pencil-square flex-shrink-0" aria-hidden="true"></i>
            <span class="flex-grow-1">
                Une erreur sur un projet ? Ouvrez sa fiche depuis la carte (« Signaler une correction ») :
                la correction peut être proposée <strong>avec ou sans compte</strong> — sans compte,
                elle est <strong>validée par un modérateur avant publication</strong>.
                <template v-if="!authUser">
                    <Link class="btn btn-light btn-sm ms-2" href="/register?raison=contribution">Créer un compte</Link>
                    pour publier immédiatement et être crédité.
                </template>
                <template v-else>
                    <Link class="btn btn-outline-light btn-sm ms-2" href="/profil">Gérer mes contributions</Link>
                </template>
            </span>
            <button type="button" class="btn-close flex-shrink-0" aria-label="Masquer ce bandeau" title="Masquer ce bandeau" @click="fermerBandeau"></button>
        </div>
        <MapExplorer :meta="meta" :is-admin="isAdmin" :compact-legend="false" :full-page="true" />
        <ConsentBanner />
    </div>
</template>

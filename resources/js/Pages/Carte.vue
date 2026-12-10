<script setup>
import { computed, onMounted, ref } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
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
        <InfoBanner />
        <MapExplorer :meta="meta" :is-admin="isAdmin" :compact-legend="false" :full-page="true" />

        <section v-if="!bandeauMasque" class="carte-contrib" aria-label="Contribuer">
            <div class="carte-contrib-inner">
                <i class="bi bi-pencil-square me-2" aria-hidden="true"></i>
                <p class="mb-0">
                    Une erreur sur un projet ? Ouvrez sa fiche depuis la carte (« Signaler une correction ») :
                    la correction peut être proposée <strong>avec ou sans compte</strong> — sans compte,
                    elle est <strong>validée par un modérateur avant publication</strong>.
                    <template v-if="!authUser">
                        <Link class="btn btn-success btn-sm ms-2" href="/register?raison=contribution">Créer un compte</Link>
                        pour publier immédiatement et être crédité.
                    </template>
                    <template v-else>
                        <Link class="btn btn-outline-success btn-sm ms-2" href="/profil">Gérer mes contributions</Link>
                    </template>
                </p>
                <button type="button" class="carte-contrib-close" aria-label="Masquer ce bandeau" title="Masquer ce bandeau" @click="fermerBandeau">
                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                </button>
            </div>
        </section>
        <ConsentBanner />
    </div>
</template>
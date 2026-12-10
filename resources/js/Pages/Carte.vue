<script setup>
import { computed } from 'vue';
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
</script>

<template>
    <div class="d-flex flex-column carte-page">
        <Seo
            title="Carte des Atlas de la Biodiversité Communale (ABC)"
            description="Carte interactive complète des Atlas de la Biodiversité Communale (ABC) en France : filtres par statut, région, période et commune, légende détaillée."
        />
        <InfoBanner />
        <MapExplorer :meta="meta" :is-admin="isAdmin" :compact-legend="false" :full-page="true" />

        <section class="carte-contrib" aria-label="Contribuer">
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
            </div>
        </section>
        <ConsentBanner />
    </div>
</template>

<style>
.carte-page { min-height: 100vh; }
.carte-contrib { background: #f0fdf4; border-top: 1px solid #bbf7d0; }
.carte-contrib-inner {
    max-width: 1140px; margin: 0 auto; padding: .8rem 1rem;
    font-size: .9rem; color: #14532d;
    display: flex; align-items: center; gap: .25rem; flex-wrap: wrap;
}
.carte-contrib-inner p { color: #1f2937; }
</style>
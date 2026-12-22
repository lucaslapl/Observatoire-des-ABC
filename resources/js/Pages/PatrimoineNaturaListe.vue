<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import Layout from '../Components/Layout.vue';
import Seo from '../Components/Seo.vue';
import Breadcrumbs from '../Components/Breadcrumbs.vue';
import PortailZnieffBanner from '../Components/PortailZnieffBanner.vue';
import { PORTAIL_ZNIEFF_URL } from '../utils/portailZnieff.js';

const props = defineProps({
    listing: { type: Object, required: true },
});

const crumbs = [
    { label: 'Patrimoine écologique', url: '/patrimoine' },
    { label: 'Sites Natura 2000' },
];

const typeLabel = (t) => (t === 'ZPS' ? 'ZPS' : 'ZSC');
const typeTitle = (t) =>
    t === 'ZPS'
        ? 'Zone de protection spéciale (directive Oiseaux)'
        : 'Zone spéciale de conservation (directive Habitats)';

const pageTitle = computed(() => `Sites Natura 2000 des communes ABC — page ${props.listing.page}`);
const pageDescription = computed(() =>
    `Liste des ${props.listing.total.toLocaleString('fr-FR')} sites Natura 2000 (ZSC et ZPS) touchant les communes ayant un Atlas de la Biodiversité Communale.`
);

/* Recherche en temps réel : saisie locale, requête serveur débouncée
   (seul moyen de couvrir toutes les pages de la liste paginée). */
const q = ref(props.listing.q ?? '');

let attente = null;
// M15 : annuler le minuteur au démontage — sinon le router.get() différé
// ramènerait l'utilisateur sur la page quittée.
onBeforeUnmount(() => clearTimeout(attente));
watch(q, (valeur) => {
    clearTimeout(attente);
    attente = setTimeout(() => {
        const courante = props.listing.q ?? '';
        if (valeur === courante) return;
        router.get('/patrimoine/natura', valeur ? { q: valeur } : {}, {
            preserveState: true,
            preserveScroll: true,
            only: ['listing'],
        });
    }, 300);
});

const pageUrl = (n) => {
    const chemin = n === 1 ? '/patrimoine/natura' : `/patrimoine/natura?page=${n}`;
    const courante = props.listing.q;

    return courante ? `${chemin}${chemin.includes('?') ? '&' : '?'}q=${encodeURIComponent(courante)}` : chemin;
};
</script>

<template>
    <Layout>
        <Seo :title="pageTitle" :description="pageDescription" />
        <div class="container py-4">
            <Breadcrumbs :items="crumbs" />
            <h1 class="h3 mb-2">Sites Natura 2000 des communes ABC</h1>
            <p class="text-muted">
                {{ listing.total.toLocaleString('fr-FR') }} sites Natura 2000
                (<a href="https://inpn.mnhn.fr" target="_blank" rel="noopener">INPN</a>) touchent au moins une
                commune ayant un ABC.
            </p>

            <PortailZnieffBanner
                :url="`${PORTAIL_ZNIEFF_URL}/natura`"
                texte="Les sites Natura 2000 ont aussi leur fiche sur znieff.fr →"
            />

            <div class="row mb-3">
                <div class="col-sm-6 col-md-4">
                    <label for="recherche-natura" class="visually-hidden">Rechercher un site Natura 2000 par son nom ou son code</label>
                    <input
                        id="recherche-natura"
                        v-model="q"
                        type="search"
                        class="form-control form-control-sm"
                        placeholder="Rechercher par nom ou code…"
                        autocomplete="off"
                    />
                </div>
            </div>
            <p v-if="listing.q" class="small text-muted">
                {{ listing.total.toLocaleString('fr-FR') }} résultat{{ listing.total > 1 ? 's' : '' }} pour « {{ listing.q }} »
            </p>

            <div class="table-responsive">
                <table class="table table-sm table-striped align-middle small">
                    <thead>
                        <tr><th>Site</th><th>Code</th><th>Type</th><th class="text-end">Communes ABC concernées</th></tr>
                    </thead>
                    <tbody>
                        <tr v-if="listing.items.length === 0">
                            <td colspan="4" class="text-center text-muted">Aucun site Natura 2000 ne correspond à cette recherche.</td>
                        </tr>
                        <tr v-for="s in listing.items" :key="s.sitecode">
                            <td><Link class="text-reset text-decoration-none" :href="`/patrimoine/natura/${s.sitecode}`">{{ s.nom || 'Site ' + s.sitecode }}</Link></td>
                            <td class="text-muted">{{ s.sitecode }}</td>
                            <td><span class="badge text-bg-light" :title="typeTitle(s.type_site)">{{ typeLabel(s.type_site) }}</span></td>
                            <td class="text-end">{{ s.nb_communes_abc }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <nav v-if="listing.pages > 1" aria-label="Pagination Natura 2000">
                <ul class="pagination pagination-sm">
                    <li class="page-item" :class="{ disabled: listing.page <= 1 }">
                        <Link class="page-link" :href="pageUrl(listing.page - 1)">Précédent</Link>
                    </li>
                    <li class="page-item disabled"><span class="page-link">Page {{ listing.page }} / {{ listing.pages }}</span></li>
                    <li class="page-item" :class="{ disabled: listing.page >= listing.pages }">
                        <Link class="page-link" :href="pageUrl(listing.page + 1)">Suivant</Link>
                    </li>
                </ul>
            </nav>
        </div>
    </Layout>
</template>

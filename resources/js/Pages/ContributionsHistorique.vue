<script setup>
import { Link } from '@inertiajs/vue3';
import Layout from '../Components/Layout.vue';
import Seo from '../Components/Seo.vue';

/*
 * Historique public des contributions : toutes les propositions (inscrits
 * et anonymes), récentes d'abord, filtrables par statut et par
 * commune/projet, pagination serveur. Page noindex.
 *
 * Disclosivité par statut (règle serveur, le front n'affiche que ce
 * qu'il reçoit) : « en attente » montre le projet et le champ visés
 * (pour limiter les doublons) mais jamais la valeur proposée ni la
 * source ; « refusée » montre champ, date et raisons ; « publiée »
 * montre la correction appliquée et sa source.
 */
const props = defineProps({
    contributions: { type: Object, required: true },
    statut: { type: String, default: 'toutes' },
    projet: { type: String, default: null },
    commune: { type: String, default: null },
    // noindex : piloté côté serveur, repris par <Seo>.
    noindex: { type: Boolean, default: true },
});

const STATUTS = [
    { key: 'toutes', label: 'Toutes' },
    { key: 'en_attente', label: 'En attente' },
    { key: 'validee', label: 'Publiées' },
    { key: 'refusee', label: 'Refusées' },
];

const ETAT_LABEL = { en_attente: 'en attente', validee: 'publiée', refusee: 'refusée', retiree: 'retirée par la modération' };
const ETAT_CLASSE = { en_attente: 'text-bg-warning', validee: 'text-bg-success', refusee: 'text-bg-danger', retiree: 'text-bg-secondary' };

const etatLabel = (s) => ETAT_LABEL[s] || s;
const lienStatut = (key) => {
    const params = new URLSearchParams();
    params.set('statut', key);
    if (props.projet) params.set('projet', props.projet);
    if (props.commune) params.set('commune', props.commune);

    return `/contributions?${params.toString()}`;
};
</script>

<template>
    <Layout>
        <Seo
            :noindex="noindex"
            title="Historique des contributions"
            description="Toutes les propositions de correction de l'Observatoire des ABC : en attente, publiées ou refusées, avec leurs sources et contributeurs."
        />
        <div class="container py-4" style="max-width: 900px;">
            <h1 class="h3 mb-2">Historique des contributions</h1>
            <p class="text-muted small mb-3">
                Toutes les propositions de correction des fiches ABC — des inscrits comme des
                contributeurs anonymes — les plus récentes d'abord. Une proposition sans compte
                n'est publiée qu'après validation par la modération ; les raisons d'un refus
                sont affichées telles quelles.
            </p>

            <ul class="nav nav-pills mb-3">
                <li v-for="t in STATUTS" :key="t.key" class="nav-item">
                    <Link class="nav-link" :class="{ active: statut === t.key }" :href="lienStatut(t.key)">{{ t.label }}</Link>
                </li>
            </ul>

            <p v-if="projet || commune" class="small text-muted mb-3">
                Filtré sur
                <template v-if="projet">la fiche « {{ projet }} »</template>
                <template v-if="commune">la commune {{ commune }}</template>
                — <Link href="/contributions?statut=toutes">voir toutes les propositions</Link>
            </p>

            <div v-if="contributions.data.length === 0" class="text-center text-muted py-5">
                Aucune proposition dans cette catégorie.
            </div>

            <div v-for="c in contributions.data" :key="c.id ?? `${c.date}-${c.champ}`" class="card shadow-sm mb-2">
                <div class="card-body py-2">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="badge rounded-pill" :class="ETAT_CLASSE[c.statut] || 'text-bg-light'">{{ etatLabel(c.statut) }}</span>
                        <span class="fw-semibold small">
                            <template v-if="c.projet?.slug"><Link :href="`/abc/${c.projet.slug}`">{{ c.projet.nom }}</Link></template>
                            <template v-else>{{ c.projet?.nom || 'Fiche supprimée' }}</template>
                        </span>
                        <span class="small">· {{ c.champ }}</span>
                        <span class="text-muted small ms-auto">{{ c.date }}</span>
                    </div>
                    <div class="small mt-1">
                        <span class="text-muted">par</span> {{ c.contributeur }}
                        <template v-if="c.contenu && c.statut === 'validee'">
                            — correction : <span class="fw-semibold">{{ c.contenu }}</span>
                        </template>
                    </div>
                    <div v-if="c.source && c.statut === 'validee'" class="small mt-1">
                        <i class="bi bi-link-45deg me-1" aria-hidden="true"></i>
                        <a v-if="/^https?:\/\//i.test(c.source)" :href="c.source" target="_blank" rel="noopener">{{ c.source }}</a>
                        <span v-else>Source : {{ c.source }}</span>
                    </div>
                    <div v-if="c.raisons && c.raisons.length" class="small mt-1 text-danger">
                        <i class="bi bi-x-circle me-1" aria-hidden="true"></i>
                        Motif du refus : {{ c.raisons.join(' ; ') }}<template v-if="c.note_refus"> — {{ c.note_refus }}</template>
                    </div>
                    <div v-else-if="c.note_refus" class="small mt-1 text-danger">{{ c.note_refus }}</div>
                </div>
            </div>

            <nav v-if="contributions.last_page > 1" aria-label="Pages de l'historique">
                <ul class="pagination pagination-sm justify-content-center mb-0">
                    <li v-for="l in contributions.links" :key="l.label" class="page-item" :class="{ disabled: !l.url, active: l.active }">
                        <Link v-if="l.url" class="page-link" :href="l.url" v-html="l.label"></Link>
                        <span v-else class="page-link" v-html="l.label"></span>
                    </li>
                </ul>
            </nav>
        </div>
    </Layout>
</template>

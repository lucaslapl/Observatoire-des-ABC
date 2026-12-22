<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import Layout from '../Components/Layout.vue';
import Seo from '../Components/Seo.vue';
import Breadcrumbs from '../Components/Breadcrumbs.vue';
import { formatDateProp } from '../utils/dates.js';

const props = defineProps({
    actualite: { type: Object, required: true },
});

const page = usePage();
const site = computed(() => page.props.site || {});

const a = computed(() => props.actualite);

// date_publication est un jour seul (« YYYY-MM-DD ») : pas de décalage de
// fuseau (M18), le rendu SSR (UTC) et le client affichent le même jour.
const formatDate = (d) => formatDateProp(d, { dateStyle: 'long' });

const crumbs = computed(() => [
    { label: 'Actualités', url: '/actualites' },
    { label: a.value.titre },
]);

// Meta description : extrait en texte brut, déjà limité à 160 caractères
// côté serveur (MarkdownService::toText).
const pageDescription = computed(() => a.value.extrait || '');

const jsonLd = computed(() => {
    const base = site.value.url || '';
    return [
        {
            '@context': 'https://schema.org',
            '@type': 'BreadcrumbList',
            itemListElement: [
                { '@type': 'ListItem', position: 1, name: 'Accueil', item: base + '/' },
                { '@type': 'ListItem', position: 2, name: 'Actualités', item: `${base}/actualites` },
                { '@type': 'ListItem', position: 3, name: a.value.titre },
            ],
        },
        {
            '@context': 'https://schema.org',
            '@type': 'NewsArticle',
            headline: a.value.titre,
            datePublished: a.value.date_publication,
            dateModified: a.value.date_publication,
            image: site.value.ogImage,
            publisher: {
                '@type': 'Organization',
                name: site.value.name,
                logo: { '@type': 'ImageObject', url: `${base}/favicon.png` },
            },
            ...(a.value.auteur ? { author: { '@type': 'Person', name: a.value.auteur } } : { author: { '@type': 'Organization', name: site.value.name } }),
        },
    ];
});
</script>

<template>
    <Layout>
        <Seo :title="a.titre" :description="pageDescription" :jsonLd="jsonLd" />
        <div class="container py-4">
            <article style="max-width: 760px;">
                <Breadcrumbs :items="crumbs" />
                <h1 class="h3 mb-2">{{ a.titre }}</h1>
                <p class="text-muted small mb-4">
                    {{ formatDate(a.date_publication) }}
                    <template v-if="a.auteur"> · {{ a.auteur }}</template>
                </p>
                <div class="actualite-contenu fs-6" v-html="a.contenu_html"></div>
                <p class="mt-4"><Link class="btn btn-outline-success btn-sm" href="/actualites">← Toutes les actualités</Link></p>
            </article>
        </div>
    </Layout>
</template>

<style scoped>
/* Images et citations du Markdown rendu : fluides et discrètes. */
.actualite-contenu :deep(img) {
    max-width: 100%;
    height: auto;
    border-radius: 0.25rem;
}

.actualite-contenu :deep(blockquote) {
    border-left: 3px solid var(--bs-success-border-subtle, #198754);
    padding-left: 1rem;
    color: var(--bs-secondary-color, #6c757d);
}
</style>

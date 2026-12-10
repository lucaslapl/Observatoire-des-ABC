<script setup>
import { Link } from '@inertiajs/vue3';
import Layout from '../Components/Layout.vue';
import Seo from '../Components/Seo.vue';

/*
 * Lien de suivi individuel d'une proposition anonyme : accessible sans
 * compte via un jeton aléatoire suffisamment long, montre la proposition
 * avec son statut et les raisons de refus en clair. Page noindex,
 * aucun cookie ni traceur, aucune donnée personnelle.
 */
const props = defineProps({
    contribution: { type: Object, required: true },
    noindex: { type: Boolean, default: true },
});

const ETAT_LABEL = { en_attente: 'En attente de modération', validee: 'Publiée', refusee: 'Refusée', retiree: 'Retirée par la modération' };
const ETAT_CLASSE = { en_attente: 'text-bg-warning', validee: 'text-bg-success', refusee: 'text-bg-danger', retiree: 'text-bg-secondary' };
</script>

<template>
    <Layout>
        <Seo
            :noindex="noindex"
            title="Suivi d'une proposition"
            description="Suivi d'une proposition de correction envoyée à l'Observatoire des ABC : statut et motifs de la modération."
        />
        <div class="container py-4" style="max-width: 720px;">
            <h1 class="h3 mb-2">Suivi de votre proposition</h1>
            <p class="text-muted small mb-4">
                Référence <span class="fw-semibold">{{ contribution.reference }}</span> · envoyée le {{ contribution.date }}.
                Ce lien personnel fonctionne sans compte : conservez-le pour suivre l'avancement.
            </p>

            <div class="card shadow-sm mb-3">
                <div class="card-body">
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                        <span class="badge rounded-pill" :class="ETAT_CLASSE[contribution.statut] || 'text-bg-light'">
                            {{ ETAT_LABEL[contribution.statut] || contribution.statut }}
                        </span>
                        <span class="fw-semibold small">
                            <template v-if="contribution.projet?.slug"><Link :href="`/abc/${contribution.projet.slug}`">{{ contribution.projet.nom }}</Link></template>
                            <template v-else>{{ contribution.projet?.nom || 'Fiche supprimée' }}</template>
                        </span>
                        <span class="small">· {{ contribution.champ }}</span>
                    </div>

                    <dl class="row small mb-0">
                        <dt class="col-sm-4">Valeur proposée</dt>
                        <dd class="col-sm-8 mb-1">{{ contribution.contenu || '—' }}</dd>
                        <template v-if="contribution.source">
                            <dt class="col-sm-4">Source</dt>
                            <dd class="col-sm-8 mb-1">
                                <a v-if="/^https?:\/\//i.test(contribution.source)" :href="contribution.source" target="_blank" rel="noopener">{{ contribution.source }}</a>
                                <span v-else>{{ contribution.source }}</span>
                            </dd>
                        </template>
                        <template v-if="contribution.commentaire">
                            <dt class="col-sm-4">Votre commentaire</dt>
                            <dd class="col-sm-8 mb-1">{{ contribution.commentaire }}</dd>
                        </template>
                        <dt class="col-sm-4">Crédit si publication</dt>
                        <dd class="col-sm-8 mb-1">{{ contribution.contributeur }}</dd>
                    </dl>
                </div>
            </div>

            <div v-if="contribution.statut === 'en_attente'" class="alert alert-warning small">
                Votre proposition attend la validation d'un modérateur. Aucune donnée ne vous
                identifiant n'ayant été collectée, aucun email ne peut vous être envoyé :
                revenez consulter ce lien, ou suivez l'ensemble des propositions sur
                <Link href="/contributions?statut=en_attente">l'historique public</Link>.
            </div>
            <div v-else-if="contribution.statut === 'validee'" class="alert alert-success small">
                Votre proposition a été validée : la correction est publiée sur la fiche.
            </div>
            <div v-else-if="contribution.statut === 'refusee' && contribution.raisons?.length" class="alert alert-danger small">
                <p class="mb-1 fw-semibold">Votre proposition a été refusée pour la ou les raisons suivantes :</p>
                <ul class="mb-1">
                    <li v-for="r in contribution.raisons" :key="r">{{ r }}</li>
                </ul>
                <p v-if="contribution.note_refus" class="mb-0">{{ contribution.note_refus }}</p>
            </div>
            <div v-else-if="contribution.statut === 'refusee'" class="alert alert-danger small">
                Votre proposition a été refusée : elle ne respecte pas les règles de contribution.
                <span v-if="contribution.note_refus">{{ contribution.note_refus }}</span>
            </div>
            <div v-else-if="contribution.statut === 'retiree'" class="alert alert-secondary small">
                La correction avait été publiée, puis retirée par la modération.
            </div>

            <p class="small text-muted">
                Une question ? <Link href="/contact">Contactez-nous</Link> en citant la référence
                {{ contribution.reference }}. <Link href="/contributions">← Historique des contributions</Link>
            </p>
        </div>
    </Layout>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import Layout from '../Components/Layout.vue';
import Seo from '../Components/Seo.vue';
import Breadcrumbs from '../Components/Breadcrumbs.vue';
import SuggestionModal from '../Components/SuggestionModal.vue';
import ProjetMap from '../Components/ProjetMap.vue';
import { badgeDepartement, crumbsProjet, descriptionProjet, jsonLdProjet, titleProjet } from '../seo/projetSeo.js';

const props = defineProps({
    projet: { type: Object, required: true },
    patrimoine_resume: { type: Object, required: true },
});

const page = usePage();
const site = computed(() => page.props.site || {});
const user = computed(() => page.props.auth?.user || null);
// Membre dont l'email est vérifié : peut envoyer une suggestion.
const peutSuggerer = computed(() => !!user.value?.email_verifie);
// Admin : la fiche offre la suppression directe, utile pour un projet sans
// point sur la carte (communes non géocodées) où le popup est le seul accès.
const estAdmin = computed(() => Array.isArray(user.value?.roles) && user.value.roles.includes('admin'));
// Admin et modérateur : la correction saisie sur la fiche est appliquée
// immédiatement, sans passer par la modération.
const peutTrancher = computed(() => Array.isArray(user.value?.roles)
    && (user.value.roles.includes('admin') || user.value.roles.includes('moderateur')));
// Le lien de vérification n'est affiché que s'il est en http(s) et s'il
// n'est pas déjà cité dans la note — jamais de schéma javascript: dans un href.
const lienVerifAffichable = computed(() => {
    const v = props.projet.verification || {};
    return !!(v.lien && /^https?:\/\//i.test(v.lien) && !(v.note && v.note.includes(v.lien)));
});

/* Modal de correction : la saisie se fait directement sur la fiche, sans
   redirection vers /verify. Le périmètre (communes de la fiche) est fourni
   au composant : aucune requête pour le retrait de commune. */
const correctionOuvert = ref(false);
const correctionType = ref('');
const ouvrirCorrection = (type = '') => {
    correctionType.value = type;
    correctionOuvert.value = true;
};

/* Correction appliquée (admin / modérateur) : la fiche se rafraîchit.
   Un signalement validé supprime le projet : retour à la carte. */
const correctionMessage = ref('');
const surAppliquee = ({ type, message }) => {
    if (type === 'signalement_inexistant') {
        correctionOuvert.value = false;
        router.visit('/');
        return;
    }
    // Le modal se referme seul après publication : la confirmation reste
    // affichée sur la fiche.
    correctionMessage.value = message || '';
    router.reload({ only: ['projet', 'patrimoine_resume'] });
};

async function supprimerProjet() {
    if (!window.confirm(`Supprimer le projet « ${props.projet.nom} » (${props.projet.id}) ?\nSa fiche (communes, vérifications, contributions) sera supprimée ET exclue du prochain collect.`)) return;
    const motif = window.prompt("Motif (optionnel, pour le journal d'audit) :");
    try {
        await axios.delete(`/api/admin/projets/${encodeURIComponent(props.projet.id)}`, { data: { motif: motif || null } });
        router.visit('/');
    } catch (err) {
        const msg = err.response?.data?.error ?? (err.response?.status === 401 ? 'Connexion admin requise.' : err.message);
        window.alert('Erreur lors de la suppression : ' + msg);
    }
}

/* Fil d'Ariane de la fiche : Région → Département (majoritaire du
   périmètre) → Projet. Le module fournit aussi le BreadcrumbList JSON-LD :
   les deux restent identiques par construction. */
const crumbs = computed(() => crumbsProjet(props.projet));

const statutClass = (s) =>
    ({ en_cours: 'badge-st-en_cours', a_venir: 'badge-st-a_venir', termine: 'badge-st-termine', inconnu: 'badge-st-inconnu' })[s] || 'badge-st-inconnu';

/* SEO de la fiche : title et description riches (commune principale,
   département, statut, porteur, faits INPN/démographie) — module pur testé
   dans tests/js/projetSeo.test.mjs. */
const pageTitle = computed(() => titleProjet(props.projet));
const pageDescription = computed(() => descriptionProjet(props.projet, props.patrimoine_resume));
const deptBadge = computed(() => badgeDepartement(props.projet));

const jsonLd = computed(() => jsonLdProjet(props.projet, site.value.url || ''));

const annee = (p) => (p.annee_debut
    ? `${p.annee_debut}${p.annee_fin ? '–' + p.annee_fin : ''}`
    : (p.annee_fin ? `inconnue (fin ${p.annee_fin})` : 'inconnue'));

/* Nombre au format français (espace fine pour les milliers, virgule décimale). */
const fmtNb = (v, decimales = 0) => Number(v).toLocaleString('fr-FR', { maximumFractionDigits: decimales });

const fmtHistoriqueDate = (d) => {
    if (!d) return '—';
    const dt = new Date(d.replace(' ', 'T'));
    return `${dt.toLocaleDateString('fr-FR', { day: 'numeric', month: 'short', year: 'numeric' })} à ${dt.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' })}`;
};

/* La mini-carte vit dans Components/ProjetMap.vue et n'est montée qu'une
   seule fois : en colonne de droite (sticky) sur desktop, juste sous
   l'encadré d'infos en mobile — d'où le suivi du breakpoint lg (992px).
   M7 : la valeur INITIALE est toujours `true` (branche desktop), identique
   côté SSR et côté client — sinon le client mobile (matchMedia false)
   produirait un arbre différent du HTML SSR et casserait l'hydratation
   (M6). La valeur réelle est appliquée au montage, puis suivie par le
   listener matchMedia. La carte étant du JS Leaflet, son apparition après
   le montage en mobile est sans consequence. */
const isDesktop = ref(true);
let mq = null;
const onMqChange = (e) => { isDesktop.value = e.matches; };
onMounted(() => {
    mq = window.matchMedia('(min-width: 992px)');
    isDesktop.value = mq.matches;
    mq.addEventListener('change', onMqChange);
});
onBeforeUnmount(() => {
    mq?.removeEventListener('change', onMqChange);
    mq = null;
});
</script>

<template>
    <Layout>
        <Seo
            :title="pageTitle"
            :description="pageDescription"
            :jsonLd="jsonLd"
        />
        <div class="container py-4">
            <Breadcrumbs :items="crumbs" />
            <div v-if="correctionMessage" class="alert alert-success py-2" role="status">
                {{ correctionMessage }}
                <button type="button" class="btn-close btn-close-sm float-end" aria-label="Fermer" @click="correctionMessage = ''"></button>
            </div>
            <div class="fiche-header d-flex flex-wrap align-items-baseline gap-2 mb-3">
                <h1 class="h3 mb-0">{{ projet.nom }}</h1>
                <small v-if="deptBadge" class="text-muted">{{ deptBadge }}</small>
                <span class="badge" :class="statutClass(projet.statut)">{{ projet.statut_label }}</span>
                <small v-if="!projet.statut_verifie" class="text-muted">d'après la source originale</small>
                <small v-else class="text-muted">statut vérifié manuellement</small>
                <span class="badge text-bg-light">{{ projet.source_label }}</span>
                <button
                    v-if="estAdmin"
                    type="button"
                    class="btn btn-outline-danger btn-sm ms-auto"
                    title="Supprimer ce projet et l'exclure du prochain collect"
                    @click="supprimerProjet"
                >
                    <i class="bi bi-trash" aria-hidden="true"></i> Supprimer ce projet
                </button>
            </div>

            <div class="row g-4">
                <div class="col-lg-7">
                    <div class="card shadow-sm mb-4">
                        <div class="card-body">
                            <table class="table table-sm mb-0 align-middle">
                                <tbody>
                                    <tr v-if="projet.structure_porteuse">
                                        <th scope="row" class="text-muted" style="width:200px">Structure porteuse</th>
                                        <td>{{ projet.structure_porteuse }} <template v-if="projet.type_de_structure_porteuse"> <small class="text-muted">({{ projet.type_de_structure_porteuse }})</small></template></td>
                                    </tr>
                                    <tr>
                                        <th scope="row" class="text-muted">Années</th>
                                        <td>{{ annee(projet) }}</td>
                                    </tr>
                                    <tr>
                                        <th scope="row" class="text-muted">Communes concernées</th>
                                        <td>{{ projet.communes.length }}<span v-if="projet.communes_anomalies"> (+ {{ projet.communes_anomalies }} écartée(s))</span></td>
                                    </tr>
                                    <template v-if="projet.demographie">
                                        <tr>
                                            <th scope="row" class="text-muted">{{ projet.demographie.mono_commune ? 'Population' : 'Population concernée (approx.)' }}</th>
                                            <td>
                                                <template v-if="!projet.demographie.mono_commune">≈ </template>{{ fmtNb(projet.demographie.population_totale) }} habitants
                                                <small v-if="!projet.demographie.mono_commune && projet.demographie.communes_avec_donnees < projet.communes.length" class="text-muted">(somme sur {{ projet.demographie.communes_avec_donnees }} communes géocodées)</small>
                                            </td>
                                        </tr>
                                        <tr v-if="projet.demographie.mono_commune && projet.demographie.superficie_km2">
                                            <th scope="row" class="text-muted">Superficie</th>
                                            <td>{{ fmtNb(projet.demographie.superficie_km2, 2) }} km²</td>
                                        </tr>
                                        <tr v-if="projet.demographie.mono_commune && projet.demographie.densite">
                                            <th scope="row" class="text-muted">Densité</th>
                                            <td>{{ fmtNb(projet.demographie.densite, 1) }} hab./km²</td>
                                        </tr>
                                    </template>
                                    <tr v-if="projet.pnrs?.length">
                                        <th scope="row" class="text-muted">{{ projet.pnrs.length > 1 ? 'Parcs naturels régionaux' : 'Parc naturel régional' }}</th>
                                        <td>{{ projet.pnrs.join(', ') }}</td>
                                    </tr>
                                    <tr>
                                        <th scope="row" class="text-muted">Source</th>
                                        <td>
                                            {{ projet.source_label }}<template v-if="projet.contributeur"> — proposé par <span class="fw-semibold">{{ projet.contributeur }}</span></template>
                                        </td>
                                    </tr>
                                    <tr v-if="projet.url_page">
                                        <th scope="row" class="text-muted">Lien source</th>
                                        <td><a :href="projet.url_page" target="_blank" rel="noopener">Page du registre <span aria-hidden="true">↗</span></a></td>
                                    </tr>
                                </tbody>
                            </table>
                            <p v-if="projet.demographie" class="small text-muted mb-0 mt-2">
                                Démographie : population légale (recensement <a href="https://www.insee.fr" target="_blank" rel="noopener">INSEE</a>),
                                superficie (IGN, référentiel Admin Express), via l'API
                                <a href="https://geo.api.gouv.fr" target="_blank" rel="noopener">geo.api.gouv.fr</a>.
                            </p>

                            <div v-if="projet.description" class="mt-3">
                                <h2 class="h6">Description</h2>
                                <p style="white-space: pre-wrap;" class="mb-0">{{ projet.description }}</p>
                            </div>

                            <div v-if="projet.verification" class="mt-3 small" style="white-space: pre-line;">
                                <span :class="projet.verification.etat === 'douteux' || projet.verification.etat === 'introuvable' ? 'text-danger' : 'text-success'" class="fw-semibold">{{ projet.verification.label }}</span>
                                <template v-if="projet.verification.note"> — {{ projet.verification.note }}</template>
                                <template v-if="lienVerifAffichable"><br>(<a :href="projet.verification.lien" target="_blank" rel="noopener">lien</a>)</template>
                            </div>
                            <div v-if="projet.contributeurs?.length" class="mt-3 small">
                                <i class="bi bi-people me-1" aria-hidden="true"></i>
                                {{ projet.contributeurs.length > 1 ? 'Corrections apportées par' : 'Correction apportée par' }}
                                <span class="fw-semibold">{{ projet.contributeurs.join(', ') }}</span>
                            </div>
                            <div v-if="projet.donnees_2022" class="alert alert-warning small mt-3 mb-0">
                                Statut figé à l'instantané des archives 2022 — site officiel hors ligne, statut possiblement obsolète.
                            </div>
                            <div v-else-if="projet.estime_termine" class="alert alert-info small mt-3 mb-0">
                                Projet débuté en {{ projet.annee_debut }} (il y a plus de 5 ans) : terminé selon l'estimation, statut officiel inconnu.
                            </div>
                            <div v-else-if="projet.potentiellement_termine" class="alert alert-light small mt-3 mb-0">
                                Début {{ projet.annee_debut }}, durée d'un ABC ≈ 3 ans : potentiellement terminé.
                            </div>
                            <div v-else-if="projet.potentiellement_en_cours" class="alert alert-light small mt-3 mb-0">
                                Début annoncé {{ projet.annee_debut }}, toujours « va débuter » d'après la source originale : potentiellement en cours.
                            </div>
                        </div>
                    </div>

                    <!-- Mobile : la carte du périmètre remonte juste sous
                         l'encadré d'infos (démographie comprise). -->
                    <ProjetMap v-if="!isDesktop" :projet="projet" class="mb-4 d-lg-none" />

                    <div v-if="patrimoine_resume.present" class="card shadow-sm mb-4">
                        <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-2">
                            <div>
                                <h2 class="h6 mb-1">
                                    <i class="bi bi-tree me-1" aria-hidden="true"></i>
                                    Patrimoine écologique du périmètre
                                </h2>
                                <p class="small text-muted mb-0">
                                    Inventaires nationaux (<a href="https://inpn.mnhn.fr" target="_blank" rel="noopener">INPN</a>) touchant les communes du périmètre :
                                    <template v-if="patrimoine_resume.nb_znieff"><strong>{{ patrimoine_resume.nb_znieff }}</strong> ZNIEFF<template v-if="patrimoine_resume.nb_natura || patrimoine_resume.nb_aires"> · </template></template>
                                    <template v-if="patrimoine_resume.nb_natura"><strong>{{ patrimoine_resume.nb_natura }}</strong> site(s) Natura 2000<template v-if="patrimoine_resume.nb_aires"> · </template></template>
                                    <template v-if="patrimoine_resume.nb_aires"><strong>{{ patrimoine_resume.nb_aires }}</strong> aire(s) protégée(s)</template>.
                                </p>
                            </div>
                            <Link
                                class="btn btn-success btn-sm text-nowrap"
                                :href="`/abc/${projet.slug}/patrimoine`"
                            >
                                Explorer le patrimoine
                                <i class="bi bi-arrow-right ms-1" aria-hidden="true"></i>
                            </Link>
                        </div>
                    </div>

                    <div class="card shadow-sm mb-4">
                        <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-2">
                            <div>
                                <h2 class="h6 mb-1">
                                    <i class="bi bi-lightbulb me-1" aria-hidden="true"></i>
                                    Une erreur ou une information incomplète sur cette fiche ?
                                </h2>
                                <p class="small text-muted mb-0">
                                    <template v-if="peutSuggerer">Votre correction est publiée immédiatement sur la fiche et la carte ; la modération peut ensuite la retirer ou la corriger.</template>
                                    <template v-else-if="user">Vérifiez votre adresse email (lien reçu à l'inscription) pour publier une correction immédiate — ou proposez ci-dessous une correction sans compte, vérifiée par un modérateur avant publication.</template>
                                    <template v-else>Vous pouvez proposer une correction sans compte : elle sera vérifiée par un modérateur avant publication. <Link href="/register?raison=contribution">Créez un compte gratuit</Link> pour la publier immédiatement et être crédité.</template>
                                </p>
                            </div>
                            <button
                                type="button"
                                class="btn btn-outline-success btn-sm text-nowrap"
                                @click="ouvrirCorrection()"
                            >
                                <i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Suggérer une correction
                            </button>
                            <button
                                v-if="peutSuggerer"
                                type="button"
                                class="btn btn-outline-danger btn-sm text-nowrap ms-1"
                                title="Signaler un doublon, une invention ou une ligne erronée d'un fichier officiel : la fiche sera supprimée immédiatement, la modération contrôlera a posteriori"
                                @click="ouvrirCorrection('signalement_inexistant')"
                            >
                                <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>Cet ABC n'existe pas
                            </button>
                            <Link class="btn btn-outline-secondary btn-sm text-nowrap ms-1" href="/proposer-abc">
                                <i class="bi bi-plus-circle me-1" aria-hidden="true"></i>Proposer un ABC manquant
                            </Link>
                        </div>
                    </div>

                    <h2 class="h5">Communes du périmètre</h2>
                    <p v-if="projet.communes.length === 0" class="text-muted small">Aucune commune répertoriée.</p>
                    <div class="d-flex flex-wrap gap-2 mb-4">
                        <Link
                            v-for="c in projet.communes"
                            :key="c.code"
                            :href="`/commune/${c.code}`"
                            class="list-group-item border rounded-3 px-3 py-2 small text-decoration-none text-reset"
                        >
                            {{ c.libelle }}
                            <template v-if="c.departement_label"><small class="text-muted"> · {{ c.departement_label }}</small></template>
                        </Link>
                    </div>

                    <div v-if="projet.voisins?.length" class="mb-4">
                        <h2 class="h5"><i class="bi bi-geo-alt me-1" aria-hidden="true"></i> ABC voisins</h2>
                        <p class="text-muted small">Projets dont au moins une commune est à moins de {{ projet.voisinage_km }} km du périmètre.</p>
                        <div class="d-flex flex-wrap gap-2">
                            <Link
                                v-for="v in projet.voisins"
                                :key="v.projet_id"
                                :href="`/abc/${v.slug}`"
                                class="list-group-item border rounded-3 px-3 py-2 small text-decoration-none text-reset"
                            >
                                {{ v.nom }}
                                <small class="text-muted">· {{ v.commune }}
                                    <template v-if="v.distance_km === 0">(commune partagée)</template>
                                    <template v-else>à {{ v.distance_km.toLocaleString('fr-FR') }} km</template>
                                </small>
                            </Link>
                        </div>
                    </div>

                    <section v-if="projet.historique?.length" class="mb-4" aria-label="Historique des modifications">
                        <h2 class="h5"><i class="bi bi-clock-history me-1" aria-hidden="true"></i> Historique des modifications</h2>
                        <div class="card shadow-sm">
                            <ul class="list-group list-group-flush historique-list">
                                <li v-for="(h, i) in projet.historique" :key="`${h.date}-${i}`" class="list-group-item small">
                                    <span class="date">{{ fmtHistoriqueDate(h.date) }}</span>
                                    <span class="label">{{ h.label }}</span>
                                    <span v-if="h.detail" class="detail">({{ h.detail }})</span>
                                    <span v-if="h.auteur" class="detail">· par {{ h.auteur }}</span>
                                </li>
                            </ul>
                        </div>
                    </section>
                </div>

                <div class="col-lg-5 d-none d-lg-block">
                    <ProjetMap v-if="isDesktop" :projet="projet" />
                </div>
            </div>

            <p class="mt-4">
                <Link class="btn btn-outline-success btn-sm" href="/">← Revenir à la carte</Link>
            </p>

            <!-- Modal de correction : la saisie reste sur la fiche, le
                 périmètre (communes de la fiche) est passé directement. -->
            <SuggestionModal
                v-if="correctionOuvert"
                :projet="{ id: projet.id, nom: projet.nom, structure_porteuse: projet.structure_porteuse, communes: projet.communes }"
                :peut-trancher="peutTrancher"
                :anonyme="!peutSuggerer"
                :type-initial="correctionType"
                @fermer="correctionOuvert = false"
                @appliquee="surAppliquee"
            />
        </div>
    </Layout>
</template>

<style scoped>
/* Badges de l'en-tête : alignés sur la ligne de base du titre, puis remontés
   de 0,25em pour compenser le padding sous la ligne de base de la pastille —
   sans ce décalage, la masse optique du badge paraît plus basse que le titre. */
.fiche-header .badge { position: relative; top: -0.25em; }
.historique-list .date { color: #94a3b8; font-variant-numeric: tabular-nums; margin-right: .5rem; }
.historique-list .label { color: #334155; }
.historique-list .detail { color: #64748b; }
</style>

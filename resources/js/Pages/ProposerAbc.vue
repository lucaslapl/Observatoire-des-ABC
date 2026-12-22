<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import Layout from '../Components/Layout.vue';
import Seo from '../Components/Seo.vue';

const page = usePage();
const flash = computed(() => page.props.flash || {});

const form = useForm({
    nom: '',
    structure_porteuse: '',
    statut_suggere: 'en_cours',
    annee_debut_suggeree: '',
    annee_fin_suggeree: '',
    communes: [],
    lien: '',
    commentaire: '',
    accepte_licence: false,
});

const STATUTS = [
    { value: 'va_debuter', label: 'Va débuter' },
    { value: 'en_cours', label: 'En cours' },
    { value: 'termine', label: 'Terminé' },
];

/* Recherche de communes (geo.api.gouv.fr, même API que le géocodage du site) */
const recherche = ref('');
const resultats = ref([]);
const rechercheEnCours = ref(false);
let minuteur = null;
// M15 : numéro de séquence (seule la réponse de la recherche courante est
// appliquée) + annulation du minuteur au démontage de la page.
let rechercheSeq = 0;

onBeforeUnmount(() => {
    clearTimeout(minuteur);
    rechercheSeq++;
});

const chercher = () => {
    const q = recherche.value.trim();
    if (q.length < 3) {
        rechercheSeq++; // invalide toute réponse encore en vol
        resultats.value = [];
        return;
    }
    clearTimeout(minuteur);
    minuteur = setTimeout(async () => {
        const seq = ++rechercheSeq;
        rechercheEnCours.value = true;
        try {
            const url = `https://geo.api.gouv.fr/communes?nom=${encodeURIComponent(q)}&limit=8&boost=population`;
            const res = await fetch(url);
            const json = await res.json();
            if (seq !== rechercheSeq) return;
            resultats.value = Array.isArray(json)
                ? json.filter((c) => !form.communes.some((x) => x.code === c.code))
                : [];
        } catch {
            if (seq === rechercheSeq) resultats.value = [];
        } finally {
            if (seq === rechercheSeq) rechercheEnCours.value = false;
        }
    }, 300);
};

const ajouter = (commune) => {
    if (form.communes.some((x) => x.code === commune.code)) return;
    form.communes.push({ code: commune.code, nom: commune.nom });
    recherche.value = '';
    resultats.value = [];
};

const retirer = (code) => {
    form.communes = form.communes.filter((x) => x.code !== code);
};

/* Aide à la nomenclature (non bloquante) : le nom d'un ABC doit désigner
   un territoire précis — « ABC de <commune> », « Atlas de la biodiversité
   communale de <territoire> ». La modération corrige après publication si
   besoin, mais un nom conforme évite toute retouche. */
const indicateurNom = computed(() => {
    const n = form.nom.trim();
    if (n.length < 5) return null;
    const bas = /(abc|atlas de la biodiversité)/i.test(n);
    const nBas = n.toLowerCase();
    const territoire = form.communes.length === 0
        || form.communes.some((c) => (c.nom || '').toLowerCase().split(/[\s-]/)[0].length > 2
            && nBas.includes((c.nom || '').toLowerCase().split(/[\s-]/)[0]));
    if (bas && territoire) {
        return { ok: true, message: 'Nom conforme à la nomenclature attendue.' };
    }
    if (! bas) {
        return { ok: false, message: "Pensez à faire figurer « ABC » dans le nom (ex. « ABC de Saint-Mathieu »)." };
    }

    return { ok: false, message: "Le nom ne semble pas mentionner le territoire couvert : précisez la commune ou l'intercommunalité concernée." };
});

const submit = () => {
    form.post('/proposer-abc', {
        onSuccess: () => {
            form.reset();
        },
    });
};
</script>

<template>
    <Layout>
        <Seo
            noindex
            title="Proposer un ABC manquant"
            description="Proposez un Atlas de la biodiversité communale absent des données officielles : votre proposition est publiée immédiatement sur la carte, la modération la contrôle a posteriori."
        />
        <div class="container py-4" style="max-width: 720px;">
            <h1 class="h3 mb-2">Proposer un ABC manquant</h1>
            <p class="text-muted">
                Un ABC existe dans votre commune ou votre intercommunalité mais n'apparaît pas sur la carte ?
                Décrivez-le ci-dessous : la fiche est créée et publiée <strong>immédiatement</strong> sur la
                carte et l'Observatoire. Une <strong>page de référence</strong> (site de la commune, de la
                structure porteuse, presse locale) est indispensable : la modération s'en sert pour
                contrôler la proposition a posteriori et peut corriger ou retirer la fiche si elle ne
                respecte pas les règles.
            </p>

            <div v-if="flash.success" class="alert alert-success">{{ flash.success }}</div>
            <div v-if="flash.error" class="alert alert-danger">{{ flash.error }}</div>

            <form class="card card-body shadow-sm mt-3" @submit.prevent="submit">
                <div class="mb-3">
                    <label class="form-label" for="nom">Nom de l'ABC</label>
                    <input id="nom" v-model="form.nom" type="text" class="form-control" required
                        minlength="5" maxlength="300"
                        placeholder="Ex. « Atlas de la biodiversité communale de Saint-Mathieu »" />
                    <p class="form-text small mb-1">
                        Nomenclature attendue : « ABC de &lt;commune ou territoire&gt; », ex. « ABC de Saint-Mathieu »,
                        « Atlas de la biodiversité communale du Pays de l'Orb ».
                    </p>
                    <div v-if="indicateurNom" class="small" :class="indicateurNom.ok ? 'text-success' : 'text-warning-emphasis'">
                        <i class="bi me-1" :class="indicateurNom.ok ? 'bi-check-circle' : 'bi-exclamation-triangle'" aria-hidden="true"></i>{{ indicateurNom.message }}
                    </div>
                    <div v-if="form.errors.nom" class="text-danger small mt-1">{{ form.errors.nom }}</div>
                </div>

                <div class="mb-3">
                    <label class="form-label" for="structure_porteuse">Structure porteuse <span class="text-muted">(facultatif)</span></label>
                    <input id="structure_porteuse" v-model="form.structure_porteuse" type="text" class="form-control"
                        maxlength="300" placeholder="Ex. « Commune de Saint-Mathieu », « Communauté de communes… »" />
                    <div v-if="form.errors.structure_porteuse" class="text-danger small mt-1">{{ form.errors.structure_porteuse }}</div>
                </div>

                <div class="mb-3">
                    <label class="form-label">Communes couvertes</label>
                    <input v-model="recherche" type="search" class="form-control" autocomplete="off"
                        placeholder="Tapez au moins 3 lettres du nom de commune…" @input="chercher" />
                    <div v-if="rechercheEnCours" class="form-text">Recherche…</div>
                    <ul v-if="resultats.length > 0" class="list-group position-static mt-1 shadow-sm">
                        <li v-for="r in resultats" :key="r.code" class="list-group-item list-group-item-action"
                            style="cursor: pointer;" @click="ajouter(r)">
                            {{ r.nom }} <span class="text-muted small">({{ r.code }})</span>
                        </li>
                    </ul>
                    <div v-if="form.communes.length > 0" class="d-flex flex-wrap gap-2 mt-2">
                        <span v-for="c in form.communes" :key="c.code" class="badge text-bg-light border d-inline-flex align-items-center gap-1">
                            {{ c.nom }} ({{ c.code }})
                            <button type="button" class="btn-close btn-close-sm" :aria-label="`Retirer ${c.nom}`"
                                @click="retirer(c.code)"></button>
                        </span>
                    </div>
                    <div v-if="form.errors.communes" class="text-danger small mt-1">{{ form.errors.communes }}</div>
                    <div v-if="form.errors.communes" class="small mt-1">
                        Une commune refusée mais réellement concernée ? Décrivez le territoire via le
                        <Link href="/contact">formulaire de contact</Link> : un administrateur l'étudiera.
                    </div>
                    <p class="form-text small">
                        Une seule commune pour un ABC communal, plusieurs pour un ABC intercommunal.
                    </p>
                </div>

                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="statut">État de l'ABC</label>
                        <select id="statut" v-model="form.statut_suggere" class="form-select" required>
                            <option v-for="s in STATUTS" :key="s.value" :value="s.value">{{ s.label }}</option>
                        </select>
                        <div v-if="form.errors.statut_suggere" class="text-danger small mt-1">{{ form.errors.statut_suggere }}</div>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="annee_debut">Début <span class="text-muted">(facultatif)</span></label>
                        <input id="annee_debut" v-model="form.annee_debut_suggeree" type="number" class="form-control"
                            min="1990" max="2040" placeholder="Ex. 2024" />
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="annee_fin">Fin <span class="text-muted">(facultatif)</span></label>
                        <input id="annee_fin" v-model="form.annee_fin_suggeree" type="number" class="form-control"
                            min="1990" max="2040" placeholder="Ex. 2027" />
                        <div v-if="form.errors.annee_debut_suggeree || form.errors.annee_fin_suggeree"
                            class="text-danger small mt-1">{{ form.errors.annee_debut_suggeree || form.errors.annee_fin_suggeree }}</div>
                    </div>
                </div>

                <div class="mt-3">
                    <label class="form-label" for="lien">Page de référence</label>
                    <input id="lien" v-model="form.lien" type="url" class="form-control" required
                        maxlength="500" placeholder="https://…" />
                    <div v-if="form.errors.lien" class="text-danger small mt-1">{{ form.errors.lien }}</div>
                    <p class="form-text small">
                        Page officielle décrivant l'ABC (site de la commune, de la structure porteuse, collectivité, presse).
                    </p>
                </div>

                <div class="mt-3">
                    <label class="form-label" for="commentaire">Précisions <span class="text-muted">(facultatif)</span></label>
                    <textarea id="commentaire" v-model="form.commentaire" class="form-control" rows="4"
                        maxlength="2000" placeholder="Contexte utile à la modération : portage financier, périmètre exact, contacts…"></textarea>
                    <div v-if="form.errors.commentaire" class="text-danger small mt-1">{{ form.errors.commentaire }}</div>
                </div>

                <div class="form-check mt-3">
                    <input id="accepte_licence" v-model="form.accepte_licence" type="checkbox" class="form-check-input" required />
                    <label class="form-check-label" for="accepte_licence">
                        J'accepte que ces informations soient publiées sous
                        <a href="https://www.etalab.gouv.fr/wp-content/uploads/2017/04/ETALAB-Licence-Ouverte-v2.0.pdf"
                            target="_blank" rel="noopener">Licence Ouverte 2.0</a>
                    </label>
                    <div v-if="form.errors.accepte_licence" class="text-danger small mt-1">{{ form.errors.accepte_licence }}</div>
                </div>

                <button class="btn btn-success mt-3" :disabled="form.processing">Envoyer la proposition</button>
            </form>
        </div>
    </Layout>
</template>

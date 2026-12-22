<script setup>
import { ref, computed, reactive, onMounted, nextTick, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { messageErreurApi } from '../utils/apiError.js';
import Layout from '../Components/Layout.vue';
import Seo from '../Components/Seo.vue';
import SuggestionModal from '../Components/SuggestionModal.vue';

const props = defineProps({
    projets: { type: Array, default: () => [] },
    compteurs: { type: Object, default: () => ({}) },
    candidats: { type: Array, default: () => [] },
});

const fmtMontant = (m) => {
    const n = Number(String(m ?? '').replace(',', '.'));
    return Number.isFinite(n) && n > 0 ? new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR', maximumFractionDigits: 0 }).format(n) : '';
};

const page = usePage();
const user = computed(() => page.props.auth?.user || null);
const isAdmin = computed(() => !!user.value?.roles?.includes('admin'));
const isModerateur = computed(() => !!user.value?.roles?.includes('moderateur'));
// Admin et modérateur (expert de confiance) : verdict direct, sourcé.
const peutTrancher = computed(() => isAdmin.value || isModerateur.value);
// Membre vérifié (contributeur) : publie immédiatement, sans file.
const peutPublier = computed(() => !!user.value?.email_verifie);
// Membre vérifié (contributeur) : peut suggérer, pas trancher.
const isContributeur = computed(() => peutPublier.value && !peutTrancher.value);

const ETATS = {
    a_verifier: { label: 'À vérifier', cls: '' },
    confirme_termine: { label: '✓ Confirmé terminé', cls: 'confirme_termine' },
    confirme_en_cours: { label: 'Confirmé en cours', cls: 'confirme_en_cours' },
    toujours_a_venir: { label: 'Toujours à venir', cls: 'toujours_a_venir' },
    confirme_date: { label: '✓ Date(s) vérifiée(s)', cls: 'confirme_termine' },
    statut_inconnu: { label: 'Statut inconnu', cls: 'statut_inconnu' },
    introuvable: { label: 'Introuvable', cls: 'introuvable' },
    douteux: { label: 'Incertain', cls: 'douteux' },
};
const ETAT_HELP = {
    a_verifier: "Remet le projet dans la liste à vérifier (annule le verdict actuel).",
    confirme_termine: "L'ABC est terminé : le projet a abouti et n'est plus en cours de réalisation.",
    confirme_en_cours: "L'ABC est en cours de réalisation.",
    toujours_a_venir: "Le projet n'a pas encore débuté, malgré une date annoncée antérieure.",
    confirme_date: "Corrige ou confirme les années du projet. L'année de début seule suffit si c'est tout ce que vous avez pu vérifier ; l'année de fin est optionnelle. Par défaut le statut reste celui calculé automatiquement : s'il est erroné, sélectionnez le statut constaté.",
    statut_inconnu: "Le statut du projet ne peut pas être déterminé malgré les recherches : la fiche et la carte affichent « Statut inconnu ».",
    introuvable: "Aucune trace du projet malgré les recherches (page disparue, bénéficiaire injoignable…).",
    douteux: "Sources contradictoires ou trop anciennes : le projet est signalé comme incertain.",
};
// Les motifs renvoyés par l'API (contrat parité, cf. GeoJsonParityTest)
// sont des libellés français ; on n'a ici que leur classe CSS.
const MOTIF_CLS = {
    'potentiellement terminé': 'termine',
    'potentiellement en cours': 'en_cours',
    'archives 2022': 'archives',
    'anomalie': 'anomalie',
};

const SUGG_STATUTS = { termine: 'Terminé', en_cours: 'En cours', va_debuter: 'À venir', inconnu: 'Statut inconnu' };
// Statut constaté choisi avec un verdict « confirme_date » → verdict de statut
// enregistré (même mapping que le backend, cf. StatusService).
const ETAT_POUR_STATUT = { termine: 'confirme_termine', en_cours: 'confirme_en_cours', va_debuter: 'toujours_a_venir', inconnu: 'statut_inconnu' };

const sMotif = ref('');
const sEtat = ref('a_verifier');
const sQ = ref('');

const forms = reactive({});
// Fabrique de formulaire de verdict. Le formulaire est recréé à CHAQUE
// ouverture du modal (ouvrirVerdict) depuis les props courantes : l'ancien
// cache forms[p.id], jamais resynchronisé après un router.reload(),
// réaffichait des valeurs d'avant reload et pouvait écraser une correction
// rechargée (M11).
const nouveauForm = (p) => ({ etat: p.etat, statut: '', note: p.note || '', lien: p.lien || '', annee_debut: p.annee_debut || '', annee_fin: p.annee_fin || '', structure_porteuse: p.structure_porteuse || '' });
const form = (p) => forms[p.id] || (forms[p.id] = nouveauForm(p));

// Modal de suggestion (composant SuggestionModal) : un seul projet à la
// fois, l'utilisateur se concentre sur la correction qu'il veut apporter.
const suggOuvert = ref(null);
const suggTypeInitial = ref('');
const ouvrirSuggestion = (p, type) => {
    suggOuvert.value = p;
    suggTypeInitial.value = type || '';
};
const fermerSuggestion = () => { suggOuvert.value = null; };

// Correction publiée immédiatement : bannière en haut de page et
// rafraîchissement des lignes (le modal se referme seul après un court
// délai, le temps de lire sa confirmation).
const surAppliquee = ({ message }) => {
    fache.type = 'success';
    fache.message = message;
    router.reload({ only: ['projets', 'compteurs'] });
};

// Proposition anonyme envoyée en file de modération : bannière d'info,
// la fiche ne change rien tant que la modération n'a pas validé.
const surProposee = () => {
    fache.type = 'info';
    fache.message = 'Proposition envoyée : elle sera vérifiée par un modérateur avant publication (suivi via le lien remis à l\'envoi).';
};

// Arrivée depuis la carte (popup « Signaler une correction ») : le projet
// ciblé est passé en paramètre d'URL — on affiche sa ligne et on ouvre
// la modale pour tout visiteur, avec ou sans compte vérifié.
onMounted(async () => {
    const pid = new URLSearchParams(window.location.search).get('projet');
    const p = pid ? props.projets.find((x) => x.id === pid) : null;
    if (!p) return;
    sMotif.value = '';
    sEtat.value = '';
    sQ.value = '';
    // La ligne visée peut être sur une autre page : on y va directement.
    const idx = filtered.value.findIndex((x) => x.id === pid);
    if (idx >= 0) currentPage.value = Math.floor(idx / perPage.value) + 1;
    await nextTick();
    document.querySelector(`tr[data-projet-id="${CSS.escape(p.id)}"]`)
        ?.scrollIntoView({ block: 'center' });
    // Arrivée depuis la carte (popup « Signaler une correction ») : le modal
    // s'ouvre pour tout visiteur — compte vérifié (publication immédiate)
    // comme visiteur sans compte (proposition en file de modération).
    ouvrirSuggestion(p, new URLSearchParams(window.location.search).get('type'));
});

// Modal de verdict (admin / modérateur), même principe.
const verdictOuvert = ref(null);
// Garde anti double-soumission du verdict (M10) : un double-clic envoyait
// deux POST /api/verifications et dupliquait l'audit.
const verdictSaving = ref(false);
const ouvrirVerdict = (p) => {
    forms[p.id] = nouveauForm(p);
    verdictOuvert.value = p;
};
const fermerVerdict = () => { verdictOuvert.value = null; };
const formActif = computed(() => verdictOuvert.value ? form(verdictOuvert.value) : null);

// Fusion d'un doublon suspect dans un projet canonique (admin uniquement).
const fusion = reactive({
    ouvert: false, projet: null, q: '', resultats: [], canoniqueId: '',
    motif: '', sending: false, message: '', ok: false,
});
const ouvrirFusion = (p) => {
    fusion.ouvert = true;
    fusion.projet = p;
    fusion.q = '';
    fusion.resultats = [];
    fusion.canoniqueId = '';
    fusion.motif = '';
    fusion.message = '';
    fusion.ok = false;
    chercherProjets('');
};
const fermerFusion = () => { fusion.ouvert = false; fusion.projet = null; };

// Tranchage « ce n'est pas un doublon » (admin) : la note automatique
// « Doublon suspect » est retirée pour tout le groupe d'homonymes et la
// décision est persistée — le collect ne la recréera pas.
const nonDoublon = reactive({
    ouvert: false, projet: null, motif: '', sending: false, message: '', ok: false,
});
const ouvrirNonDoublon = (p) => {
    nonDoublon.ouvert = true;
    nonDoublon.projet = p;
    nonDoublon.motif = '';
    nonDoublon.message = '';
    nonDoublon.ok = false;
};
const fermerNonDoublon = () => { nonDoublon.ouvert = false; nonDoublon.projet = null; };

const confirmerNonDoublon = async () => {
    if (!nonDoublon.projet || nonDoublon.sending) return;
    nonDoublon.message = '';
    nonDoublon.ok = false;
    nonDoublon.sending = true;
    try {
        const r = await axios.post(`/api/admin/projets/${encodeURIComponent(nonDoublon.projet.id)}/non-doublon`, {
            motif: nonDoublon.motif || null,
        });
        fermerNonDoublon();
        fache.type = 'success';
        fache.message = `Marqué non-doublon : ${r.data.notes_retirees ?? 0} note(s) « Doublon suspect » retirée(s)`
            + ` — le collect ne les recréera pas.`;
        router.reload({ only: ['projets', 'compteurs'] });
    } catch (err) {
        nonDoublon.ok = false;
        nonDoublon.message = messageErreurApi(err);
    } finally {
        nonDoublon.sending = false;
    }
};

// Renommage d'un projet au nom source générique ou erroné (admin) : la
// correction va dans nom_corrige (le collect ne l'écrasera pas), le slug
// est régénéré et l'ancien slug redirige en 301. Journalisé.
const renommage = reactive({
    ouvert: false, projet: null, nom: '', motif: '', sending: false, message: '', ok: false,
});
const ouvrirRenommage = (p) => {
    renommage.ouvert = true;
    renommage.projet = p;
    renommage.nom = p.nom || '';
    renommage.motif = '';
    renommage.message = '';
    renommage.ok = false;
};
const fermerRenommage = () => { renommage.ouvert = false; renommage.projet = null; };

const confirmerRenommage = async () => {
    if (!renommage.projet || renommage.sending) return;
    renommage.message = '';
    renommage.ok = false;
    renommage.sending = true;
    try {
        const r = await axios.post(`/api/admin/projets/${encodeURIComponent(renommage.projet.id)}/renommer`, {
            nom: renommage.nom,
            motif: renommage.motif || null,
        });
        fermerRenommage();
        fache.type = 'success';
        fache.message = `Projet renommé en « ${r.data.nom} » (${r.data.slug}) : ancien slug redirigé en 301, audit journalisé.`
            + ' Le collect ne touchera pas cette correction.';
        router.reload({ only: ['projets', 'compteurs'] });
    } catch (err) {
        renommage.ok = false;
        renommage.message = messageErreurApi(err);
    } finally {
        renommage.sending = false;
    }
};

let fusionTimer = null;
const chercherProjets = (q) => {
    if (fusionTimer) clearTimeout(fusionTimer);
    fusionTimer = setTimeout(async () => {
        try {
            const r = await axios.get('/api/admin/projets/recherche', { params: { q } });
            fusion.resultats = r.data.projets || [];
        } catch {
            fusion.resultats = [];
        }
    }, 250);
};

const fusionner = async () => {
    if (!fusion.projet || !fusion.canoniqueId) return;
    fusion.message = '';
    fusion.ok = false;
    fusion.sending = true;
    try {
        const r = await axios.post(`/api/admin/projets/${encodeURIComponent(fusion.projet.id)}/fusion`, {
            canonique_id: fusion.canoniqueId,
            motif: fusion.motif || null,
        });
        fusion.ok = true;
        fusion.message = `Fusion effectuée : ${r.data.stats?.communes_deplacees ?? 0} commune(s) unie(s), `
            + `${r.data.stats?.financements_deplaces ?? 0} financement(s) migré(s).`;
        fermerFusion();
        fache.type = 'success';
        fache.message = 'Doublon fusionné dans le projet canonique (alias créé, redirection 301, audit journalisé).';
        router.reload({ only: ['projets', 'compteurs'] });
    } catch (err) {
        fusion.ok = false;
        fusion.message = messageErreurApi(err);
    } finally {
        fusion.sending = false;
    }
};

const fache = reactive({ type: '', message: '', login: false });

const searchUrl = (p) => 'https://duckduckgo.com/?q=' + encodeURIComponent(p.requete);
// Lien cliquable uniquement en http(s) : un schéma javascript: stocké ne
// doit jamais devenir un href (cible privilégiée : les modérateurs).
const lienSur = (u) => typeof u === 'string' && /^https?:\/\//i.test(u);

const filtered = computed(() => {
    const q = sQ.value.trim().toLowerCase();
    return props.projets.filter((p) => {
        if (sMotif.value && !p.motifs.includes(sMotif.value)) return false;
        if (sEtat.value === 'verifies') {
            if (p.etat === 'a_verifier') return false;
        } else if (sEtat.value === 'a_verifier') {
            if (p.etat !== 'a_verifier' || p.motifs.length === 0) return false;
        } else if (sEtat.value && p.etat !== sEtat.value) return false;
        if (q) {
            const hay = `${p.nom} ${p.communes || ''} ${p.structure_porteuse || ''} ${p.departements || ''}`.toLowerCase();
            if (!hay.includes(q)) return false;
        }
        return true;
    });
});

const aVerifierCount = computed(() => props.projets.filter((p) => p.etat === 'a_verifier' && p.motifs.length > 0).length);
const verifiesCount = computed(() => props.projets.filter((p) => p.etat !== 'a_verifier').length);

// Pagination côté client : le tableau complet reste trop lourd à parcourir,
// surtout sur mobile où il faut en plus le faire défiler horizontalement.
const PAR_PAGE = [25, 50, 100];
const perPage = ref(25);
const currentPage = ref(1);
const totalPages = computed(() => Math.max(1, Math.ceil(filtered.value.length / perPage.value)));
const paged = computed(() => filtered.value.slice((currentPage.value - 1) * perPage.value, currentPage.value * perPage.value));
const plage = computed(() => ({
    debut: filtered.value.length === 0 ? 0 : (currentPage.value - 1) * perPage.value + 1,
    fin: Math.min(currentPage.value * perPage.value, filtered.value.length),
    total: filtered.value.length,
}));
const pagesList = computed(() => {
    const total = totalPages.value;
    const cur = currentPage.value;
    if (total <= 7) {
        return Array.from({ length: total }, (_, i) => i + 1);
    }
    const items = [1];
    if (cur > 3) items.push('…');
    for (let i = Math.max(2, cur - 1); i <= Math.min(total - 1, cur + 1); i++) items.push(i);
    if (cur < total - 2) items.push('…');
    items.push(total);
    return items;
});
watch([sMotif, sEtat, sQ], () => {
    currentPage.value = 1;
});
watch([totalPages, perPage], () => {
    if (currentPage.value > totalPages.value) currentPage.value = totalPages.value;
});
const allerPage = (n) => {
    currentPage.value = Math.min(Math.max(1, n), totalPages.value);
};

const faits = computed(() => {
    const c = props.compteurs;
    return (c.confirme_termine || 0) + (c.confirme_en_cours || 0) + (c.toujours_a_venir || 0) + (c.confirme_date || 0) + (c.statut_inconnu || 0) + (c.introuvable || 0) + (c.douteux || 0);
});

const rowClass = (p) => ({ 'table-success': p.etat === 'confirme_termine', 'table-danger': p.etat === 'douteux' });

const badges = (p) => {
    const etat = ETATS[p.etat] || ETATS.a_verifier;
    const list = p.etat !== 'a_verifier' ? [{ label: etat.label, cls: etat.cls }] : [];
    p.motifs.forEach((b) => list.push({ label: b, cls: MOTIF_CLS[b] || '' }));
    return list;
};

const formatDate = (d) => d ? new Date(d).toLocaleDateString('fr-FR') : '';

const save = async (p, f) => {
    if (verdictSaving.value) return;
    verdictSaving.value = true;
    fache.type = '';
    fache.message = '';
    fache.login = false;
    const body = { projet_id: p.id, etat: f.etat, note: f.note, lien: f.lien };
    if (f.etat === 'confirme_date') {
        const an = Number(f.annee_debut);
        if (an) body.annee_debut = an;
        const fin = Number(f.annee_fin);
        if (fin) body.annee_fin = fin;
        if (f.statut) body.statut_suggere = f.statut;
    }
    // Structure porteuse renseignée manuellement (registre OFB incomplet) :
    // envoyée seulement si elle change, appliquée au projet par le backend.
    if (f.structure_porteuse && f.structure_porteuse.trim() && f.structure_porteuse.trim() !== (p.structure_porteuse || '')) {
        body.structure_porteuse = f.structure_porteuse.trim();
    }
    try {
        await axios.post('/api/verifications', body);
        const target = props.projets.find((x) => x.id === p.id);
        // Avec un statut constaté, le backend enregistre le verdict de statut
        // correspondant au lieu de « confirme_date ».
        target.etat = (f.etat === 'confirme_date' && f.statut) ? ETAT_POUR_STATUT[f.statut] : f.etat;
        target.note = f.note;
        if (body.structure_porteuse) target.structure_porteuse = body.structure_porteuse;
        target.verifie_le = new Date().toISOString();
        target.verifie_par = user.value?.name || null;
        if (f.etat === 'confirme_date' && (Number(f.annee_debut) || Number(f.annee_fin))) {
            target.annee_debut = Number(f.annee_debut) || null;
            target.annee_fin = Number(f.annee_fin) || null;
        }
        fache.type = 'success';
        fache.message = 'Vérification enregistrée.';
        fermerVerdict();
    } catch (err) {
        fache.type = 'danger';
        if (err.response?.status === 401) {
            fache.message = 'Connexion requise : seuls les administrateurs et modérateurs peuvent enregistrer un verdict.';
            fache.login = true;
        } else {
            fache.message = messageErreurApi(err);
        }
    } finally {
        verdictSaving.value = false;
    }
};

</script>

<template>
    <Layout>
        <Seo noindex title="Vérification des ABC" description="Worklist de vérification manuelle des Atlas de la Biodiversité Communale." />
        <div class="container py-4">
            <div class="d-flex align-items-center justify-content-between mb-3">
                <h1 class="h4 mb-0">Vérification des ABC</h1>
                <span class="badge text-bg-light">{{ faits }}/{{ projets.length }} vérifiés</span>
            </div>

            <div v-if="!user" class="alert alert-info py-2">
                <i class="bi bi-person-plus me-1" aria-hidden="true"></i>
                Vous consultez la liste publique des projets à vérifier. Vous pouvez
                suggérer une correction sans compte : elle sera vérifiée par un
                modérateur avant publication.
                <a href="/register?raison=contribution">Créez un compte</a> ou
                <a href="/login">connectez-vous</a> pour la publier immédiatement et être crédité.
            </div>

            <div v-if="fache.message" class="alert alert-dismissible fade show pb-2 pt-2" :class="'alert-' + (fache.type || 'info')" role="alert">
                {{ fache.message }}
                <a v-if="fache.login" href="/login" class="btn btn-sm btn-dark ms-2">Se connecter</a>
                <button type="button" class="btn-close" @click="fache.message = ''"></button>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-3 py-2 mb-3 bg-white border rounded-3 px-3">
                <label class="d-flex align-items-center gap-2 me-2" style="font-size:13px; white-space:nowrap;">Motif
                    <select v-model="sMotif" class="form-select form-select-sm">
                        <option value="">Tous</option>
                        <option value="potentiellement terminé">Potentiellement terminé</option>
                        <option value="potentiellement en cours">Potentiellement en cours</option>
                        <option value="archives 2022">Archives 2022</option>
                        <option value="anomalie">Commune incohérente</option>
                        <option value="date inconnue">Date inconnue</option>
                    </select>
                </label>
                <label class="d-flex align-items-center gap-2 me-2" style="font-size:13px; white-space:nowrap;">État
                    <select v-model="sEtat" class="form-select form-select-sm">
                        <option value="a_verifier">À vérifier</option>
                        <option value="">Tous</option>
                        <option value="verifies">Vérifiés</option>
                        <option value="confirme_termine">Confirmé terminé</option>
                        <option value="confirme_en_cours">Confirmé en cours</option>
                        <option value="toujours_a_venir">Toujours à venir</option>
                        <option value="confirme_date">Date vérifiée</option>
                        <option value="statut_inconnu">Statut inconnu</option>
                        <option value="introuvable">Introuvable</option>
                        <option value="douteux">Incertain</option>
                    </select>
                </label>
                <label class="d-flex align-items-center gap-2 me-2" style="font-size:13px; white-space:nowrap;">Recherche
                    <input v-model="sQ" type="text" class="form-control form-control-sm" style="width:200px"
                        placeholder="Nom, commune, structure…" />
                </label>
                <div class="d-flex gap-2 flex-wrap">
                    <span class="badge text-bg-secondary">{{ aVerifierCount }} à vérifier</span>
                    <span v-if="verifiesCount" class="badge text-bg-light" title="Projets déjà vérifiés — visibles via le filtre État"><i class="bi bi-check-lg me-1" aria-hidden="true"></i>{{ verifiesCount }} vérifiés</span>
                    <span v-if="compteurs.confirme_termine" class="badge badge-st-termine"><i class="bi bi-check-lg me-1" aria-hidden="true"></i>{{ compteurs.confirme_termine }} terminés</span>
                    <span v-if="compteurs.confirme_en_cours" class="badge badge-st-en_cours">{{ compteurs.confirme_en_cours }} en cours</span>
                    <span v-if="compteurs.toujours_a_venir" class="badge badge-st-a_venir">{{ compteurs.toujours_a_venir }} à venir</span>
                    <span v-if="compteurs.confirme_date" class="badge text-bg-info">{{ compteurs.confirme_date }} dates vérifiées</span>
                    <span v-if="compteurs.statut_inconnu" class="badge badge-st-inconnu">{{ compteurs.statut_inconnu }} statut inconnu</span>
                    <span v-if="compteurs.introuvable" class="badge text-bg-secondary">{{ compteurs.introuvable }} introuvables</span>
                    <span v-if="compteurs.douteux" class="badge text-bg-danger">{{ compteurs.douteux }} incertains</span>
                </div>
            </div>

            <div class="small text-muted mb-2">
                Les projets déjà vérifiés restent consultables : passez le filtre
                « État » sur <b>Vérifiés</b> ou <b>Tous</b>. Une erreur sur un projet confirmé ?
                <template v-if="peutTrancher">Rouvrez « Modifier le verdict » pour statuer sur le projet, ou « Appliquer une correction » pour corriger une information sans verdict complet.</template>
                <template v-else-if="isContributeur">Utilisez le bouton « Suggérer une correction » de la ligne concernée — le lien « Signaler une correction » des popups de la carte vous amène directement ici, sur le projet visé.</template>
                <template v-else>Les membres connectés peuvent publier une correction, appliquée immédiatement.</template>
            </div>

            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle bg-white shadow-sm rounded-3 overflow-hidden mb-0">
                    <thead>
                        <tr>
                            <th>Projet</th>
                            <th>Communes</th>
                            <th>Début</th>
                            <th>Motif</th>
                            <th>Recherche</th>
                            <th v-if="peutTrancher">Verdict</th>
                            <th>Suggestion</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="p in paged" :key="p.id" :class="rowClass(p)" :data-projet-id="p.id">
                            <td>
                                <div class="nom">
                                    <Link v-if="p.slug" :href="`/abc/${p.slug}`" title="Ouvrir la fiche du projet">{{ p.nom }}</Link>
                                    <template v-else>{{ p.nom }}</template>
                                </div>
                                <div class="sub">{{ p.structure_porteuse || '—' }}{{ p.departements ? ' · ' + p.departements : '' }}</div>
                                <div v-if="p.note_auto" class="small text-muted mt-1" :title="p.note_auto">
                                    <div v-for="(ligne, i) in p.note_auto.split('\n')" :key="i">{{ ligne }}</div>
                                </div>
                                <div v-if="peutTrancher" class="d-flex gap-1 flex-wrap mt-1">
                                    <button
                                        type="button" class="btn btn-sm btn-outline-secondary"
                                        title="Corriger un nom source générique ou erroné (ex. « Atlas de la Biodiversité Communale »). Le slug est régénéré, l'ancienne URL redirige en 301"
                                        @click="ouvrirRenommage(p)"
                                    >
                                        <i class="bi bi-pencil me-1" aria-hidden="true"></i>Renommer
                                    </button>
                                </div>
                                <div v-if="isAdmin && p.note_auto && p.note_auto.includes('Doublon suspect')" class="d-flex gap-1 flex-wrap mt-1">
                                    <button
                                        type="button" class="btn btn-sm btn-outline-danger"
                                        @click="ouvrirFusion(p)"
                                    >
                                        <i class="bi bi-union me-1" aria-hidden="true"></i>Fusionner ce doublon
                                    </button>
                                    <button
                                        type="button" class="btn btn-sm btn-outline-secondary"
                                        title="Les projets homonymes sont des ABC distincts : la note automatique disparaît et ne sera pas recréée"
                                        @click="ouvrirNonDoublon(p)"
                                    >
                                        <i class="bi bi-x-circle me-1" aria-hidden="true"></i>Ce n'est pas un doublon
                                    </button>
                                </div>
                            </td>
                            <td class="communes" :title="p.communes || ''">{{ p.communes || '—' }}</td>
                            <td>{{ p.annee_debut || '—' }}</td>
                            <td>
                                <span v-for="(b, i) in badges(p)" :key="i" class="badge-cell" :class="b.cls">{{ b.label }}</span>
                            </td>
                            <td>
                                <a class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener" :href="searchUrl(p)"><i class="bi bi-search me-1" aria-hidden="true"></i>Rechercher</a>
                                <a v-if="lienSur(p.lien)" class="btn btn-sm btn-outline-secondary" :href="p.lien" target="_blank" rel="noopener"><i class="bi bi-globe me-1" aria-hidden="true"></i>Lien</a>
                            </td>
                            <td v-if="peutTrancher">
                                <button type="button" class="btn btn-sm" :class="p.etat === 'a_verifier' ? 'btn-outline-primary' : 'btn-outline-secondary'" @click="ouvrirVerdict(p)">
                                    <i class="bi bi-check2-square me-1" aria-hidden="true"></i>{{ p.etat === 'a_verifier' ? 'Rendre un verdict' : 'Modifier le verdict' }}
                                </button>
                                <div v-if="p.etat !== 'a_verifier' && p.verifie_le" class="saved">
                                    <i class="bi bi-check-lg me-1" aria-hidden="true"></i>{{ formatDate(p.verifie_le) }}<template v-if="p.verifie_par"> · {{ p.verifie_par }}</template>
                                </div>
                            </td>
                            <td>
                                <template v-if="user && !peutPublier">
                                    <div class="small text-muted">
                                        Vérifiez votre adresse email pour publier une correction immédiate.
                                    </div>
                                    <button type="button" class="btn btn-sm btn-outline-success mt-1" @click="ouvrirSuggestion(p)">
                                        <i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Suggérer sans compte
                                    </button>
                                </template>
                                <button v-else type="button" class="btn btn-sm btn-outline-success" @click="ouvrirSuggestion(p)">
                                    <i class="bi bi-pencil-square me-1" aria-hidden="true"></i>{{ peutTrancher ? 'Appliquer une correction' : 'Suggérer une correction' }}
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div v-if="filtered.length === 0" class="text-center text-body-secondary py-5">Aucun projet ne correspond aux filtres.</div>

            <div v-else-if="totalPages > 1" class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-3">
                <div class="small text-muted">
                    {{ plage.debut }}–{{ plage.fin }} sur {{ plage.total }}
                    <label class="d-inline-flex align-items-center gap-1 ms-2">
                        <span>Par page</span>
                        <select v-model.number="perPage" class="form-select form-select-sm w-auto d-inline-block" @change="allerPage(1)">
                            <option v-for="n in PAR_PAGE" :key="n" :value="n">{{ n }}</option>
                        </select>
                    </label>
                </div>
                <nav aria-label="Pagination des projets">
                    <ul class="pagination pagination-sm mb-0 flex-wrap">
                        <li class="page-item" :class="{ disabled: currentPage === 1 }">
                            <button type="button" class="page-link" :disabled="currentPage === 1" @click="allerPage(currentPage - 1)">Précédent</button>
                        </li>
                        <template v-for="(n, i) in pagesList" :key="`${n}-${i}`">
                            <li v-if="n === '…'" class="page-item disabled"><span class="page-link">…</span></li>
                            <li v-else class="page-item" :class="{ active: n === currentPage }">
                                <button type="button" class="page-link" @click="allerPage(n)">{{ n }}</button>
                            </li>
                        </template>
                        <li class="page-item" :class="{ disabled: currentPage === totalPages }">
                            <button type="button" class="page-link" :disabled="currentPage === totalPages" @click="allerPage(currentPage + 1)">Suivant</button>
                        </li>
                    </ul>
                </nav>
            </div>

            <div v-if="candidats.length" class="mt-5">
                <h2 class="h6">Candidats Fonds vert non rattachés ({{ candidats.length }})</h2>
                <p class="small text-muted">
                    Lignes « Atlas de la biodiversité communale » des listes Fonds vert (P113) qui ne
                    correspondent à aucun projet connu : probable doublon sous une autre appellation, ou
                    nouvel ABC financé pas encore recensé par l'OFB. Aucun projet n'est créé sans
                    vérification humaine — <Link href="/methodologie">voir la méthodologie</Link>.
                </p>
                <div class="table-responsive bg-white border rounded-3">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Projet financé</th>
                                <th>Bénéficiaire</th>
                                <th>Millésime</th>
                                <th class="text-end">Montant engagé</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="c in candidats" :key="c.ligne_id">
                                <td>
                                    <span class="nom">{{ c.nom }}</span>
                                    <span v-if="c.ambigu && c.ambigu.length" class="sub d-block">
                                        Plusieurs projets existants portent un nom proche : à départager.
                                    </span>
                                </td>
                                <td class="small">{{ c.beneficiaire || '—' }}</td>
                                <td class="small">{{ c.annee || '—' }}</td>
                                <td class="small text-end">{{ fmtMontant(c.montant) || '—' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <p class="foot">
                <i class="bi bi-lightbulb me-1" aria-hidden="true"></i>Une information erronée ou non vérifiée ? Les membres inscrits
                peuvent publier une correction : elle est appliquée immédiatement à la fiche et à la carte, puis contrôlée
                a posteriori par la modération.
                Votre adresse IP est conservée uniquement à des fins de modération (RGPD).
            </p>

            <div v-if="fusion.ouvert" class="sugg-backdrop" @click.self="fermerFusion">
                <div class="sugg-modal" role="dialog" aria-modal="true" aria-labelledby="fusion-titre" tabindex="-1" @keydown.esc="fermerFusion">
                    <div class="d-flex justify-content-between align-items-start mb-2">
                        <div>
                            <h2 id="fusion-titre" class="h6 mb-1">Fusionner un doublon</h2>
                            <div class="small text-muted">
                                <span class="nom">{{ fusion.projet?.nom }}</span>
                                <span class="text-danger"> — sera fusionné dans le projet canonique choisi ci-dessous</span>
                            </div>
                        </div>
                        <button type="button" class="btn-close" aria-label="Fermer" @click="fermerFusion"></button>
                    </div>

                    <p class="small text-muted mb-3">
                        À n'utiliser que si les deux projets décrivent le <b>même ABC réel</b>.
                        Le doublon devient un alias du canonique : communes, financements, contributions et
                        vérifications migrent sans perte, son slug redirige en 301, et tout est journalisé
                        (audit + snapshot de rollback). Si ce sont deux ABC distincts (même nom, territoires
                        différents), fermez cette fenêtre : rendez simplement un verdict et ignorez la note
                        automatique.
                    </p>

                    <label class="form-label small mb-1">Projet canonique <span class="text-danger">*</span></label>
                    <input
                        type="text" class="form-control mb-2" placeholder="Rechercher par nom ou structure…"
                        v-model="fusion.q" @input="chercherProjets(fusion.q)"
                    />
                    <div class="mb-3" style="max-height: 240px; overflow-y: auto;">
                        <label
                            v-for="c in fusion.resultats.filter((x) => x.id !== fusion.projet?.id)"
                            :key="c.id" class="sugg-projet"
                            :class="{ actif: fusion.canoniqueId === c.id }"
                        >
                            <input type="radio" class="form-check-input m-0" :value="c.id" v-model="fusion.canoniqueId" />
                            <span>
                                <b>{{ c.nom }}</b>
                                <span class="small text-muted"> · {{ c.structure_porteuse || '—' }}{{ c.annee_debut ? ' · ' + c.annee_debut : '' }}</span>
                                <span class="small text-muted d-block">{{ c.id }}</span>
                            </span>
                        </label>
                        <div v-if="fusion.resultats.length === 0" class="small text-muted">Aucun projet ne correspond.</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small mb-1">Motif <span class="text-muted">(journalisé, optionnel)</span></label>
                        <input type="text" class="form-control" placeholder="Ex. même ABC décrit sous deux noms dans deux sources" v-model="fusion.motif" />
                    </div>

                    <div v-if="fusion.message" class="small mb-2" :class="fusion.ok ? 'text-success' : 'text-danger'">{{ fusion.message }}</div>

                    <div class="d-flex justify-content-end gap-2">
                        <button type="button" class="btn btn-sm btn-outline-secondary" @click="fermerFusion">Fermer</button>
                        <button type="button" class="btn btn-sm btn-danger" :disabled="fusion.sending || !fusion.canoniqueId" @click="fusionner">
                            {{ fusion.sending ? 'Fusion…' : 'Fusionner' }}
                        </button>
                    </div>
                </div>
            </div>

            <div v-if="nonDoublon.ouvert" class="sugg-backdrop" @click.self="fermerNonDoublon">
                <div class="sugg-modal" role="dialog" aria-modal="true" aria-labelledby="non-doublon-titre" tabindex="-1" @keydown.esc="fermerNonDoublon">
                    <div class="d-flex justify-content-between align-items-start mb-2">
                        <div>
                            <h2 id="non-doublon-titre" class="h6 mb-1">Ce n'est pas un doublon</h2>
                            <div class="small text-muted">
                                <span class="nom">{{ nonDoublon.projet?.nom }}</span>
                            </div>
                        </div>
                        <button type="button" class="btn-close" aria-label="Fermer" @click="fermerNonDoublon"></button>
                    </div>

                    <p class="small text-muted mb-3">
                        À n'utiliser que si les projets portant ce nom sont des <b>ABC distincts</b>
                        (même nom, territoires différents). La note automatique « Doublon suspect »
                        disparaît pour tous les homonymes et ne sera pas recréée au prochain collect :
                        cette décision est journalisée et prime sur le signalement automatique.
                        Si c'est en réalité le même ABC, fermez cette fenêtre et utilisez plutôt
                        « Fusionner ce doublon ».
                    </p>

                    <div class="mb-3">
                        <label class="form-label small mb-1">Motif <span class="text-muted">(journalisé, optionnel)</span></label>
                        <input type="text" class="form-control" placeholder="Ex. deux ABC distincts, territoires différents" v-model="nonDoublon.motif" />
                    </div>

                    <div v-if="nonDoublon.message" class="small mb-2" :class="nonDoublon.ok ? 'text-success' : 'text-danger'">{{ nonDoublon.message }}</div>

                    <div class="d-flex justify-content-end gap-2">
                        <button type="button" class="btn btn-sm btn-outline-secondary" @click="fermerNonDoublon">Fermer</button>
                        <button type="button" class="btn btn-sm btn-secondary" :disabled="nonDoublon.sending" @click="confirmerNonDoublon">
                            {{ nonDoublon.sending ? 'Application…' : 'Confirmer : ce n\'est pas un doublon' }}
                        </button>
                    </div>
                </div>
            </div>

            <div v-if="renommage.ouvert" class="sugg-backdrop" @click.self="fermerRenommage">
                <div class="sugg-modal" role="dialog" aria-modal="true" aria-labelledby="renommage-titre" tabindex="-1" @keydown.esc="fermerRenommage">
                    <div class="d-flex justify-content-between align-items-start mb-2">
                        <div>
                            <h2 id="renommage-titre" class="h6 mb-1">Renommer le projet</h2>
                            <div class="small text-muted">
                                <span class="nom">{{ renommage.projet?.nom }}</span>
                                <span class="text-muted"> · {{ renommage.projet?.id }}</span>
                            </div>
                        </div>
                        <button type="button" class="btn-close" aria-label="Fermer" @click="fermerRenommage"></button>
                    </div>

                    <p class="small text-muted mb-3">
                        Pour un nom source générique ou erroné (ex. « Atlas de la Biodiversité Communale »
                        pour un ABC précis). La correction est enregistrée à part : <b>le nom brut de la source
                        reste intact</b> et le collect ne l'écrasera jamais. Le slug (l'URL /abc/…) est régénéré
                        d'après le nouveau nom et l'ancienne URL redirige en <b>301</b> — aucun lien perdu.
                        Saisissez le nom source tel quel pour simplement retirer une correction existante.
                    </p>

                    <div class="mb-3">
                        <label class="form-label small mb-1">Nouveau nom affiché <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" placeholder="Ex. ABC de Vitré 2026" v-model="renommage.nom" maxlength="120" />
                    </div>

                    <div class="mb-3">
                        <label class="form-label small mb-1">Motif <span class="text-muted">(journalisé, optionnel)</span></label>
                        <input type="text" class="form-control" placeholder="Ex. nom générique dans la source Fonds vert" v-model="renommage.motif" />
                    </div>

                    <div v-if="renommage.message" class="small mb-2" :class="renommage.ok ? 'text-success' : 'text-danger'">{{ renommage.message }}</div>

                    <div class="d-flex justify-content-end gap-2">
                        <button type="button" class="btn btn-sm btn-outline-secondary" @click="fermerRenommage">Fermer</button>
                        <button type="button" class="btn btn-sm btn-primary" :disabled="renommage.sending || !renommage.nom.trim()" @click="confirmerRenommage">
                            {{ renommage.sending ? 'Renommage…' : 'Renommer' }}
                        </button>
                    </div>
                </div>
            </div>

            <div v-if="verdictOuvert" class="sugg-backdrop" @click.self="fermerVerdict">
                <div class="sugg-modal" role="dialog" aria-modal="true" aria-labelledby="verdict-titre" tabindex="-1" @keydown.esc="fermerVerdict">
                    <div class="d-flex justify-content-between align-items-start mb-2">
                        <div>
                            <h2 id="verdict-titre" class="h6 mb-1">{{ verdictOuvert.etat === 'a_verifier' ? 'Rendre un verdict' : 'Modifier le verdict' }}</h2>
                            <div class="small text-muted">
                                <span class="nom">{{ verdictOuvert.nom }}</span>
                                <span v-if="verdictOuvert.structure_porteuse"> · {{ verdictOuvert.structure_porteuse }}</span>
                            </div>
                        </div>
                        <button type="button" class="btn-close" aria-label="Fermer" @click="fermerVerdict"></button>
                    </div>

                    <p class="small text-muted mb-3">
                        Ce verdict statue sur le projet à vérifier : ce qu'il est réellement (terminé, en cours,
                        dates…). Il est appliqué immédiatement et affiché sur la fiche et la carte.
                        Les corrections des contributeurs sont publiées immédiatement aussi : surveillez-les
                        dans le panneau d'administration. Précisez si possible un lien source qui étaye le verdict.
                    </p>

                    <div class="mb-2">
                        <label class="form-label small mb-1">Verdict</label>
                        <select class="form-select" v-model="formActif.etat">
                            <option v-for="(v, k) in ETATS" :key="k" :value="k">{{ v.label }}</option>
                        </select>
                    </div>
                    <div class="small text-muted mb-3">{{ ETAT_HELP[formActif.etat] }}</div>

                    <template v-if="formActif.etat === 'confirme_date'">
                        <div class="d-flex gap-2 mb-3">
                            <div class="flex-fill">
                                <label class="form-label small mb-1">Année de début</label>
                                <input type="number" min="1990" max="2040" class="form-control" placeholder="Ex. 2023" v-model="formActif.annee_debut" />
                            </div>
                            <div class="flex-fill">
                                <label class="form-label small mb-1">Année de fin <span class="text-muted">(optionnelle)</span></label>
                                <input type="number" min="1990" max="2040" class="form-control" v-model="formActif.annee_fin" />
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small mb-1">Statut constaté <span class="text-muted">(optionnel, si le statut calculé est erroné)</span></label>
                            <select class="form-select" v-model="formActif.statut">
                                <option value="">Laisser le statut calculé automatiquement</option>
                                <option v-for="(label, k) in SUGG_STATUTS" :key="k" :value="k">{{ label }}</option>
                            </select>
                            <div v-if="formActif.statut" class="small text-muted mt-1">
                                Le verdict enregistré sera « {{ ETATS[ETAT_POUR_STATUT[formActif.statut]].label }} » : les dates sont corrigées et le statut affiché sur la fiche et la carte devient celui constaté.
                            </div>
                        </div>
                    </template>

                    <div class="mb-3">
                        <label class="form-label small mb-1">Structure porteuse <span class="text-muted">(optionnelle — si absente du registre OFB, elle ne sera pas écrasée par les collects)</span></label>
                        <input type="text" class="form-control" maxlength="300" placeholder="Ex. Commune de X, Communauté de communes de Y…" v-model="formActif.structure_porteuse" />
                    </div>
                    <div class="mb-3">
                        <label class="form-label small mb-1">Note <span class="text-muted">(optionnelle)</span></label>
                        <input type="text" class="form-control" placeholder="Contexte du verdict" v-model="formActif.note" />
                    </div>
                    <div class="mb-3">
                        <label class="form-label small mb-1">Lien source <span class="text-muted">(optionnel)</span></label>
                        <input type="text" class="form-control" placeholder="https://…" v-model="formActif.lien" />
                    </div>

                    <div class="d-flex justify-content-end gap-2">
                        <button type="button" class="btn btn-sm btn-outline-secondary" @click="fermerVerdict">Fermer</button>
                        <button type="button" class="btn btn-sm btn-success" :disabled="verdictSaving" @click="save(verdictOuvert, formActif)">
                            {{ verdictSaving ? 'Enregistrement…' : 'Enregistrer le verdict' }}
                        </button>
                    </div>
                </div>
            </div>

            <SuggestionModal
                v-if="suggOuvert"
                :projet="suggOuvert"
                :peut-trancher="peutTrancher"
                :anonyme="!peutPublier"
                :type-initial="suggTypeInitial"
                @fermer="fermerSuggestion"
                @appliquee="surAppliquee"
                @proposee="surProposee"
            />
        </div>
    </Layout>
</template>

<style>
.badge-cell { font-size: 11px; padding: 2px 8px; border-radius: 999px; background: #e2e8f0; color: #334155; white-space: nowrap; }
.badge-cell.termine { background: #f0eae6; color: #7a5f57; }
.badge-cell.en_cours { background: #fff3e0; color: #b45309; }
.badge-cell.archives { background: #fde8e8; color: #7f1d1d; }
.badge-cell.anomalie { background: #fde8e8; color: #b91c1c; }
.badge-cell.confirme_termine { background: #e9f2ec; color: #2d6a4f; }
.badge-cell.statut_inconnu { background: #ececea; color: #57534e; }
.badge-cell.confirme_en_cours { background: #e9f2ec; color: #2d6a4f; }
.badge-cell.toujours_a_venir { background: #fff3e0; color: #b45309; }
.badge-cell.introuvable { background: #e2e8f0; color: #475569; }
.badge-cell.douteux { background: #fde8e8; color: #7f1d1d; }
.nom { font-weight: 600; }
.sub { color: #64748b; font-size: 12px; }
.communes { max-width: 240px; white-space: normal; word-break: break-word; }
.saved { font-size: 11px; color: #1b5e20; white-space: nowrap; }
/* Styles .sugg-* (backdrop, modal, type) : globaux dans resources/css/app.css,
   partagés avec le composant SuggestionModal (fiche ABC). */
.foot { font-size: 12px; color: #64748b; margin-top: 16px; line-height: 1.6; }
</style>

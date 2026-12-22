<script setup>
import { computed, onBeforeUnmount, onMounted, onUnmounted, reactive, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import axios from 'axios';
import { messageErreurApi } from '../utils/apiError.js';

/*
 * Modal de correction d'un ABC. Deux vitesses :
 * - inscrit vérifié (modération a posteriori) : publication immédiate,
 *   comportement inchangé ;
 * - visiteur sans compte (prop anonyme) : proposition mise en file,
 *   publiée uniquement après validation par un modérateur. Liste fermée
 *   de champs, source obligatoire, anti-spam maison (captcha, honeypot,
 *   temps de remplissage), aucune donnée d'identité collectée.
 *
 * Utilisé par la worklist /verify (périmètre chargé via l'API v1) et par
 * la fiche d'un ABC (périmètre fourni par le parent, aucune requête) :
 * on reste sur la page courante.
 */
const props = defineProps({
    // { id, nom, structure_porteuse?, nb_communes?, communes? }
    projet: { type: Object, required: true },
    peutTrancher: { type: Boolean, default: false },
    typeInitial: { type: String, default: '' },
    // Visiteur sans compte : proposition en file de modération.
    anonyme: { type: Boolean, default: false },
});

const emit = defineEmits(['fermer', 'appliquee', 'proposee']);

const SUGG_TYPES = {
    statut: 'Statut du projet',
    date_debut: 'Années de début / fin',
    structure_porteuse: 'Structure porteuse',
    note: 'Note',
    lien: 'Lien (URL)',
    commune_ajout: 'Ajouter une commune',
    commune_retrait: 'Retirer une commune',
    signalement_inexistant: "Cet ABC n'existe pas",
    autre: 'Autre information',
};
const SUGG_HELP = {
    statut: "Le statut affiché est inexact : indiquez celui que vous avez constaté (terminé, en cours, à venir), ou « Statut inconnu » si vous n'avez pas pu déterminer où en est l'ABC. La source est obligatoire sauf pour « Statut inconnu ». Une note publique facultative peut préciser la raison du choix.",
    date_debut: "Corrigez les années de l'ABC. L'année de début seule suffit si c'est tout ce que vous avez pu confirmer ; l'année de fin et le statut constaté sont optionnels. La source est obligatoire, sauf si le statut constaté est « Statut inconnu ». Précisez le statut si le recalcul automatique est faux (ex. ABC débuté en cours d'année encore affiché « à venir »). Une note publique facultative peut préciser la correction.",
    structure_porteuse: "La structure porteuse de cet ABC est absente ou erronée (souvent le cas quand le registre de l'OFB est incomplet) : indiquez qui porte réellement l'ABC (commune, communauté de communes, association…). La source est obligatoire.",
    note: 'Proposez la note qui devrait remplacer celle affichée.',
    lien: "Indiquez l'URL de la page officielle du projet (actuelle ou plus récente).",
    commune_ajout: "Une commune manque au périmètre de cet ABC (souvent le cas d'un ABC proposé par un contributeur) : recherchez-la par nom, elle sera ajoutée immédiatement. Une commune déjà rattachée est ignorée, une commune trop éloignée du périmètre est refusée (anomalie).",
    commune_retrait: "Une commune est rattachée à tort à cet ABC : cochez-la dans la liste du périmètre ci-dessous pour la retirer. Seules les communes réellement rattachées au projet sont proposées.",
    signalement_inexistant: "Cet ABC est un doublon, une invention ou une ligne erronée d'un fichier officiel : la fiche disparaît immédiatement de l'Observatoire (exclue du prochain collect si elle vient d'une source officielle). La modération contrôlera a posteriori : justifiez précisément.",
    autre: 'Décrivez la correction à apporter (nom, structure porteuse, communes…).',
};
const SUGG_STATUTS = { termine: 'Terminé', en_cours: 'En cours', va_debuter: 'À venir', inconnu: 'Statut inconnu' };

/* Canal anonyme : liste fermée des champs correctibles (règle serveur,
   miroir de ContributionAnonymeService::TYPES_ANONYMES). Interdits sans
   compte : création d'ABC, note libre, signalement — et a fortiori les
   blocs patrimoine INPN, actualités, financements. */
const TYPES_ANONYMES = ['statut', 'date_debut', 'structure_porteuse', 'lien', 'commune_ajout', 'commune_retrait'];

const s = reactive({
    type: SUGG_TYPES[props.typeInitial]
        && (!props.anonyme || TYPES_ANONYMES.includes(props.typeInitial)) ? props.typeInitial : 'statut',
    statut: 'termine', statut_date: '', annee_debut: '', annee_fin: '', source: '',
    structure: props.projet.structure_porteuse || '',
    note: '', lien: '', texte: '', commentaire: '', accepte: false, sending: false,
    message: '', ok: false, contact: false, publiee: false,
    communes: [], perimetre: [], perimetreCharge: false, perimetreEnCours: false, perimetreErreur: '',
    // Canal anonyme : honeypot, défi anti-spam à usage unique, temps de remplissage,
    // compréhension du parcours, écran de confirmation (référence + lien
    // de suivi à jeton).
    piege: '', captcha: null, captchaReponse: '', compris: false,
    envoyee: false, reference: '', suivi: '',
});

/* Horodatage du chargement du formulaire : le serveur rejette toute
   soumission trop rapide (robot). */
const tsChargement = Date.now();

/* Anti-spam (M1) : question dont la réponse n'est pas déductible de la
   réponse HTTP — défi stocké côté serveur sous un jeton à usage unique,
   chargé à l'ouverture du modal en mode anonyme. */
const captchaErreur = ref('');
const chargerCaptcha = async () => {
    captchaErreur.value = '';
    try {
        const r = await axios.get('/api/contributions-anonymes/challenge', { timeout: 10000 });
        s.captcha = { token: r.data.token, question: r.data.question, expire: r.data.expire };
    } catch {
        captchaErreur.value = "L'anti-spam n'a pas pu être chargé : réessayez dans un instant.";
    }
};
onMounted(() => {
    if (props.anonyme) chargerCaptcha();
});

/* Publication effective : le bouton se désactive (aucune soumission en
   double) et le modal se referme seul après un court délai, le temps de
   lire la confirmation — le message reste relayé aux parents. */
let fermetureMinuteur = null;
const fermerApresPublication = () => {
    if (fermetureMinuteur) clearTimeout(fermetureMinuteur);
    fermetureMinuteur = setTimeout(() => emit('fermer'), 2500);
};
onUnmounted(() => {
    if (fermetureMinuteur) clearTimeout(fermetureMinuteur);
});

/* Périmètre : fourni par le parent (fiche ABC) ou chargé depuis l'API v1
   (worklist /verify), avec timeout et message d'erreur concret — le
   chargement ne reste jamais bloqué. */
if (Array.isArray(props.projet.communes) && props.projet.communes.length > 0) {
    s.perimetre = props.projet.communes;
    s.perimetreCharge = true;
}

const chargerPerimetre = async () => {
    if (s.perimetreCharge || s.perimetreEnCours) return;
    s.perimetreErreur = '';
    s.perimetreEnCours = true;
    try {
        const r = await axios.get(`/api/v1/projets/${encodeURIComponent(props.projet.id)}`, { timeout: 15000 });
        s.perimetre = Array.isArray(r.data?.data?.communes) ? r.data.data.communes : [];
        s.perimetreCharge = true;
        if (s.perimetre.length === 0) {
            s.perimetreErreur = 'Aucune commune ne semble rattachée à ce projet.';
        }
    } catch (err) {
        s.perimetreErreur = 'Impossible de charger les communes du projet : '
            + (err?.response?.data?.message || err?.message || 'erreur réseau')
            + '. Vous pouvez réessayer.';
    } finally {
        s.perimetreEnCours = false;
    }
};

if (s.type === 'commune_retrait') chargerPerimetre();

/* Recherche de communes (geo.api.gouv.fr) pour l'ajout au périmètre. */
const communeRecherche = ref('');
const communeResultats = ref([]);
const communeEnCours = ref(false);
let communeMinuteur = null;
// M15 : numéro de séquence — seule la réponse de la recherche la plus
// récente est appliquée (une réponse « Paris » tardive n'écrase plus les
// résultats « Lyon »), et le minuteur est annulé au démontage de la modale.
let communeSeq = 0;

onBeforeUnmount(() => {
    clearTimeout(communeMinuteur);
    communeSeq++;
});

const chercherCommune = () => {
    const q = communeRecherche.value.trim();
    if (q.length < 3) {
        communeSeq++; // invalide toute réponse encore en vol
        communeResultats.value = [];
        return;
    }
    clearTimeout(communeMinuteur);
    communeMinuteur = setTimeout(async () => {
        const seq = ++communeSeq;
        communeEnCours.value = true;
        try {
            const url = `https://geo.api.gouv.fr/communes?nom=${encodeURIComponent(q)}&limit=8&boost=population`;
            const res = await fetch(url);
            const json = await res.json();
            if (seq !== communeSeq) return;
            communeResultats.value = Array.isArray(json)
                ? json.filter((c) => !s.communes.some((x) => x.code === c.code))
                : [];
        } catch {
            if (seq === communeSeq) communeResultats.value = [];
        } finally {
            if (seq === communeSeq) communeEnCours.value = false;
        }
    }, 300);
};

const ajouterCommune = (commune) => {
    if (s.communes.some((x) => x.code === commune.code)) return;
    s.communes.push({ code: commune.code, nom: commune.nom });
    communeRecherche.value = '';
    communeResultats.value = [];
};

const retirerCommune = (code) => {
    s.communes = s.communes.filter((x) => x.code !== code);
};

const basculerCommuneRetrait = (c) => {
    if (s.communes.some((x) => x.code === c.code)) {
        s.communes = s.communes.filter((x) => x.code !== c.code);
    } else {
        s.communes.push({ code: c.code, nom: c.libelle });
    }
};

/* Un ABC mono-communal n'a pas de commune à retirer : le type disparaît.
   En mode anonyme, seuls les champs de la liste fermée sont proposés. */
const nbCommunes = computed(() => {
    if (typeof props.projet.nb_communes === 'number') {
        return props.projet.nb_communes;
    }

    return Array.isArray(props.projet.communes) ? props.projet.communes.length : null;
});
const suggTypesDisponibles = computed(() => {
    let t = SUGG_TYPES;
    if (props.anonyme) {
        t = Object.fromEntries(TYPES_ANONYMES.filter((k) => SUGG_TYPES[k]).map((k) => [k, SUGG_TYPES[k]]));
    }
    if (nbCommunes.value != null && nbCommunes.value <= 1) {
        const copie = { ...t };
        delete copie.commune_retrait;

        return copie;
    }

    return t;
});

/* Le type ne change que par le clic sur un radio ou la présélection : le
 * chargement du périmètre y est déclenché directement. */
const onTypeChange = () => {
    if (s.type === 'commune_retrait') chargerPerimetre();
};

/* Message de retour d'une correction publiée immédiatement : précis selon
   le type et le détail renvoyé par l'API. */
const messageApplication = (type, data) => {
    if (type === 'commune_ajout') {
        if (data?.nb_ajoutees === 0) return 'Aucune commune ajoutée : celles proposées étaient déjà rattachées au projet.';
        return `${data?.nb_ajoutees ?? ''} commune(s) ajoutée(s) au périmètre.`;
    }
    if (type === 'commune_retrait') {
        if (data?.nb_retrait === 0) return 'Aucune commune retirée : celles proposées ne sont pas rattachées au projet.';
        return `${data?.nb_retrait ?? ''} commune(s) retirée(s) du périmètre.`;
    }
    if (type === 'signalement_inexistant') {
        return data?.projet_exclu
            ? "Signalement appliqué : le projet a été retiré de l'Observatoire et exclu du prochain collect."
            : "Signalement appliqué : le projet (proposé par un contributeur) a été supprimé de l'Observatoire.";
    }
    if (type === 'date_debut') return 'Dates corrigées et appliquées au projet.';
    if (type === 'statut') return 'Statut corrigé et appliqué au projet.';
    if (type === 'structure_porteuse') return 'Structure porteuse appliquée au projet.';
    if (type === 'note') return 'Note appliquée au projet.';
    if (type === 'lien') return 'Lien appliqué au projet.';

    return 'Correction appliquée au projet.';
};

const envoyer = async () => {
    if (s.publiee || s.envoyee) return;
    s.message = '';
    s.ok = false;
    s.contact = false;
    if (props.anonyme) {
        await envoyerAnonyme();

        return;
    }
    if (!s.accepte) {
        s.message = "Acceptez la publication de votre contribution sous Licence Ouverte 2.0 pour l'envoyer.";
        return;
    }
    const body = { projet_id: props.projet.id, type: s.type, accepte_licence: true };
    if (s.commentaire) body.commentaire = s.commentaire;
    // La source n'est obligatoire que pour un statut déterminé : avec
    // « Statut inconnu », on affirme justement ne pas avoir pu conclure.
    const sourceRequise = s.type === 'structure_porteuse'
        ? true
        : s.type === 'statut'
            ? s.statut !== 'inconnu'
            : s.type === 'date_debut' && s.statut_date !== 'inconnu';
    if (s.type === 'statut') {
        if (sourceRequise && !s.source.trim()) {
            s.message = 'Une source est obligatoire : indiquez la page ou le document qui confirme ce statut.';
            return;
        }
        body.statut_suggere = s.statut;
        if (s.source.trim()) body.source = s.source;
        if (s.note.trim()) body.note = s.note;
    }
    if (s.type === 'date_debut') {
        const an = Number(s.annee_debut);
        if (!an) {
            s.message = "Veuillez renseigner au moins l'année de début.";
            return;
        }
        if (sourceRequise && !s.source.trim()) {
            s.message = 'Une source est obligatoire : indiquez la page ou le document qui confirme ces dates.';
            return;
        }
        body.annee_debut_suggeree = an;
        const fin = Number(s.annee_fin);
        if (fin) body.annee_fin_suggeree = fin;
        if (s.source.trim()) body.source = s.source;
        if (s.statut_date) body.statut_suggere = s.statut_date;
        if (s.note.trim()) body.note = s.note;
    }
    if (s.type === 'structure_porteuse') {
        if (!s.structure.trim()) {
            s.message = 'Indiquez la structure porteuse de cet ABC (commune, communauté de communes, association…).';
            return;
        }
        if (!s.source.trim()) {
            s.message = 'Une source est obligatoire : indiquez la page ou le document qui confirme cette structure porteuse.';
            return;
        }
        body.structure_porteuse = s.structure.trim();
        body.source = s.source.trim();
    }
    if (s.type === 'note') body.note = s.note;
    if (s.type === 'lien') body.lien = s.lien;
    if (s.type === 'commune_ajout') {
        if (s.communes.length === 0) {
            s.message = 'Recherchez et sélectionnez au moins une commune à ajouter au périmètre.';
            return;
        }
        body.communes = s.communes.map(({ code, nom }) => ({ code, nom }));
    }
    if (s.type === 'commune_retrait') {
        if (s.communes.length === 0) {
            s.message = 'Sélectionnez au moins une commune à retirer du périmètre.';
            return;
        }
        body.codes = s.communes.map((c) => c.code);
    }
    if (s.type === 'signalement_inexistant') {
        if (s.texte.trim().length < 20) {
            s.message = "Décrivez pourquoi cet ABC n'existe pas (20 caractères minimum) : la fiche sera supprimée immédiatement, la modération contrôlera a posteriori.";
            return;
        }
        if (!window.confirm(`Appliquer ce signalement supprimera définitivement la fiche « ${props.projet.nom} » de l'Observatoire.\nContinuer ?`)) return;
        body.texte = s.texte;
    }
    if (s.type === 'autre') {
        if (!s.texte.trim()) {
            s.message = 'Décrivez la correction à apporter.';
            return;
        }
        body.texte = s.texte;
    }
    s.sending = true;
    try {
        const resp = await axios.post('/api/contributions', body);
        s.ok = true;
        s.publiee = true;
        s.commentaire = '';
        s.communes = [];
        s.texte = '';
        s.note = '';
        s.structure = '';
        s.message = messageApplication(s.type, resp.data);
        emit('appliquee', { type: s.type, message: s.message, data: resp.data });
        fermerApresPublication();
    } catch (err) {
        const statut = err.response?.status;
        // Commune trop éloignée du périmètre (anomalie) : le formulaire de
        // contact prend le relais si le territoire est réellement étendu.
        if (err.response?.data?.code === 'anomalie_distance') {
            s.contact = true;
        }
        if (statut === 401) {
            s.message = 'Connexion requise : seuls les membres inscrits peuvent suggérer une correction.';
        } else if (statut === 403) {
            s.message = 'Vérifiez votre adresse email (lien reçu par mail) pour pouvoir envoyer une suggestion.';
        } else {
            s.message = messageErreurApi(err);
        }
    } finally {
        s.sending = false;
    }
};

/* Envoi sur le canal anonyme (sans compte) : liste fermée de types,
   source obligatoire pour tout champ, honeypot et défi anti-spam, puis
   écran de confirmation avec référence et lien de suivi à jeton. */
const envoyerAnonyme = async () => {
    if (!s.compris) {
        s.message = 'Cochez la case : votre proposition sera vérifiée par un modérateur avant publication.';
        return;
    }
    if (!s.accepte) {
        s.message = "Acceptez la publication de votre correction sous Licence Ouverte 2.0 pour l'envoyer.";
        return;
    }
    if (!s.captcha) {
        s.message = captchaErreur.value || "L'anti-spam n'est pas chargé : réessayez dans un instant.";
        return;
    }

    const body = {
        projet_id: props.projet.id,
        type: s.type,
        // Source obligatoire pour tout champ corrigé sur le canal anonyme.
        source: s.source.trim(),
        compris_moderation: true,
        accepte_licence: true,
        site_web: s.piege,
        _ts: tsChargement,
        captcha_token: s.captcha.token,
        captcha_reponse: s.captchaReponse.trim(),
    };
    if (s.commentaire.trim()) body.commentaire = s.commentaire.trim().slice(0, 500);

    if (s.type === 'statut') {
        if (!s.source.trim()) {
            s.message = 'Une source est obligatoire : indiquez la page ou le document qui confirme ce statut.';
            return;
        }
        body.statut_suggere = s.statut;
    } else if (s.type === 'date_debut') {
        const an = Number(s.annee_debut);
        if (!an) {
            s.message = "Veuillez renseigner au moins l'année de début.";
            return;
        }
        if (!s.source.trim()) {
            s.message = 'Une source est obligatoire : indiquez la page ou le document qui confirme ces dates.';
            return;
        }
        body.annee_debut_suggeree = an;
        const fin = Number(s.annee_fin);
        if (fin) body.annee_fin_suggeree = fin;
        if (s.statut_date) body.statut_suggere = s.statut_date;
    } else if (s.type === 'structure_porteuse') {
        if (!s.structure.trim()) {
            s.message = 'Indiquez la structure porteuse de cet ABC (commune, communauté de communes, association…).';
            return;
        }
        if (!s.source.trim()) {
            s.message = 'Une source est obligatoire : indiquez la page ou le document qui confirme cette structure porteuse.';
            return;
        }
        body.structure_porteuse = s.structure.trim();
    } else if (s.type === 'lien') {
        if (!s.lien.trim()) {
            s.message = "Indiquez l'URL de la page officielle du projet.";
            return;
        }
        body.lien = s.lien.trim();
    } else if (s.type === 'commune_ajout') {
        if (s.communes.length === 0) {
            s.message = 'Recherchez et sélectionnez au moins une commune à ajouter au périmètre.';
            return;
        }
        body.communes = s.communes.map(({ code, nom }) => ({ code, nom }));
    } else if (s.type === 'commune_retrait') {
        if (s.communes.length === 0) {
            s.message = 'Sélectionnez au moins une commune à retirer du périmètre.';
            return;
        }
        body.codes = s.communes.map((c) => c.code);
    }

    if (s.captchaReponse.trim() === '') {
        s.message = 'Indiquez la réponse à la question anti-spam.';
        return;
    }

    s.sending = true;
    try {
        const resp = await axios.post('/api/contributions-anonymes', body);
        s.ok = true;
        s.envoyee = true;
        s.reference = resp.data.reference || '';
        s.suivi = resp.data.suivi || '';
        emit('proposee', { type: s.type });
    } catch (err) {
        const statut = err.response?.status;
        if (statut === 429) {
            s.message = err.response?.data?.error
                || 'Trop de propositions envoyées depuis cette adresse : reprenez plus tard.';
        } else {
            s.message = messageErreurApi(err);
        }
        // Le défi anti-spam est à usage unique côté serveur : on le recharge
        // après toute tentative, réussie ou non.
        chargerCaptcha();
    } finally {
        s.captchaReponse = '';
        s.sending = false;
    }
};
</script>

<template>
    <div class="sugg-backdrop" @click.self="emit('fermer')">
        <div class="sugg-modal" role="dialog" aria-modal="true" aria-labelledby="sugg-titre" tabindex="-1" @keydown.esc="emit('fermer')">
            <div class="d-flex justify-content-between align-items-start mb-2">
                <div>
                    <h2 id="sugg-titre" class="h6 mb-1">{{ peutTrancher ? 'Appliquer une correction' : 'Suggérer une correction' }}</h2>
                    <div class="small text-muted">
                        <span class="fw-semibold">{{ projet.nom }}</span>
                        <span v-if="projet.structure_porteuse"> · {{ projet.structure_porteuse }}</span>
                    </div>
                </div>
                <button type="button" class="btn-close" aria-label="Fermer" @click="emit('fermer')"></button>
            </div>

            <div v-if="s.envoyee" class="py-2">
                <div class="alert alert-success mb-3">
                    <i class="bi bi-check-circle me-1" aria-hidden="true"></i>
                    Votre proposition a bien été envoyée : elle sera vérifiée par un modérateur
                    avant publication. Suivez son avancement avec le lien ci-dessous.
                </div>
                <p class="small mb-2">
                    Numéro de référence : <span class="fw-semibold">{{ s.reference }}</span>
                </p>
                <p class="small mb-3">
                    Lien de suivi individuel (à conserver) :<br />
                    <Link :href="s.suivi" class="fw-semibold">{{ s.suivi }}</Link>
                </p>
                <p class="small text-muted mb-3">
                    Ce lien est personnel : il fonctionne sans compte. Vous pouvez aussi suivre
                    l'ensemble des contributions sur
                    <Link href="/contributions">l'historique public</Link>.
                </p>
                <div class="d-flex justify-content-end">
                    <button type="button" class="btn btn-sm btn-outline-secondary" @click="emit('fermer')">Fermer</button>
                </div>
            </div>

            <template v-else>
            <p class="small text-muted mb-3">
                Choisissez le type de correction, puis détaillez-la.
                <template v-if="peutTrancher">
                    En tant qu'administrateur ou modérateur, elle sera appliquée immédiatement au projet,
                    avec trace d'audit (réversible depuis le panneau d'administration).
                </template>
                <template v-else-if="anonyme">
                    Votre proposition portera le crédit « Contributeur anonyme ». Aucune donnée
                    personnelle n'est collectée : ni nom, ni email, ni compte.
                </template>
                <template v-else>
                    Votre correction sera publiée immédiatement sur la fiche et la carte ; la modération
                    peut ensuite la corriger ou la retirer si elle ne respecte pas les règles.
                </template>
            </p>

            <div v-if="anonyme" class="alert alert-info small py-2 mb-3">
                Votre correction sera vérifiée par un modérateur avant publication.
                <Link href="/register?raison=contribution">Créez un compte gratuit</Link>
                pour la publier immédiatement et être crédité.
            </div>

            <!-- Honeypot : champ caché, toute valeur soumise = rejet silencieux. -->
            <input type="text" name="site_web" class="sugg-honeypot" tabindex="-1" autocomplete="off" v-model="s.piege" aria-hidden="true" />

            <div class="mb-2">
                <div class="row g-2">
                    <div v-for="(label, k) in suggTypesDisponibles" :key="k" class="col-6 col-lg-4">
                        <label class="sugg-type" :class="{ actif: s.type === k }">
                            <input type="radio" class="d-none" :value="k" v-model="s.type" @change="onTypeChange" />
                            {{ label }}
                        </label>
                    </div>
                </div>
            </div>
            <div class="small text-muted mb-3">{{ SUGG_HELP[s.type] }}</div>

            <div v-if="s.type === 'statut'" class="mb-3">
                <label class="form-label small mb-1">Statut constaté</label>
                <select class="form-select" v-model="s.statut">
                    <option v-for="(label, k) in SUGG_STATUTS" :key="k" :value="k">{{ label }}</option>
                </select>
                <label class="form-label small mb-1 mt-2">
                    Source <span v-if="anonyme || s.statut !== 'inconnu'" class="text-danger">*</span>
                    <span v-if="!anonyme && s.statut === 'inconnu'" class="text-muted">(facultative : « Statut inconnu »)</span>
                    <span v-if="anonyme" class="text-muted">(page ou document qui confirme ce statut)</span>
                </label>
                <input type="text" class="form-control" placeholder="Page ou document qui confirme ce statut (https://…)" v-model="s.source" />
            </div>
            <template v-if="s.type === 'date_debut'">
                <div class="d-flex gap-2 mb-3">
                    <div class="flex-fill">
                        <label class="form-label small mb-1">Année de début <span class="text-danger">*</span></label>
                        <input type="number" min="1990" max="2040" class="form-control" placeholder="Ex. 2023" v-model="s.annee_debut" />
                    </div>
                    <div class="flex-fill">
                        <label class="form-label small mb-1">Année de fin <span class="text-muted">(optionnelle)</span></label>
                        <input type="number" min="1990" max="2040" class="form-control" v-model="s.annee_fin" />
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label small mb-1">
                        Source <span v-if="anonyme || s.statut_date !== 'inconnu'" class="text-danger">*</span>
                        <span class="text-muted">(page confirmant les dates<span v-if="!anonyme && s.statut_date === 'inconnu'"> — facultative si « Statut inconnu »</span>)</span>
                    </label>
                    <input type="text" class="form-control" placeholder="https://…" v-model="s.source" />
                </div>
                <div class="mb-3">
                    <label class="form-label small mb-1">Statut constaté <span class="text-muted">(optionnel)</span></label>
                    <select class="form-select" v-model="s.statut_date">
                        <option value="">Laisser le statut calculé automatiquement</option>
                        <option v-for="(label, k) in SUGG_STATUTS" :key="k" :value="k">{{ label }}</option>
                    </select>
                </div>
            </template>
            <div v-if="s.type === 'structure_porteuse'" class="mb-3">
                <label class="form-label small mb-1">Structure porteuse <span class="text-danger">*</span></label>
                <input type="text" class="form-control" maxlength="300" placeholder="Ex. Commune de X, Communauté de communes de Y…" v-model="s.structure" />
                <label class="form-label small mb-1 mt-2">Source <span class="text-danger">*</span></label>
                <input type="text" class="form-control" placeholder="Page ou document qui confirme cette structure porteuse (https://…)" v-model="s.source" />
            </div>
            <div v-if="s.type === 'note'" class="mb-3">
                <label class="form-label small mb-1">Note proposée</label>
                <textarea class="form-control" rows="3" placeholder="Texte qui devrait remplacer la note actuelle" v-model="s.note"></textarea>
            </div>
            <div v-if="s.type === 'statut' || s.type === 'date_debut'" class="mb-3">
                <label class="form-label small mb-1">Note publique <span class="text-muted">(optionnelle — ex. raison du statut choisi)</span></label>
                <textarea class="form-control" rows="2" placeholder="Précision affichée sur la fiche (ex. « statut inconnu : aucune trace du projet trouvée »)" v-model="s.note"></textarea>
            </div>
            <div v-if="s.type === 'lien'" class="mb-3">
                <label class="form-label small mb-1">URL du projet</label>
                <input type="text" class="form-control" placeholder="https://…" v-model="s.lien" />
            </div>
            <div v-if="s.type === 'commune_ajout'" class="mb-3">
                <label class="form-label small mb-1">Communes à ajouter <span class="text-danger">*</span></label>
                <input
                    type="text" class="form-control"
                    placeholder="Tapez au moins 3 lettres du nom de commune…"
                    v-model="communeRecherche" @input="chercherCommune"
                />
                <div v-if="communeEnCours" class="small text-muted mt-1">Recherche…</div>
                <div v-else-if="communeResultats.length" class="mt-2 border rounded-3 overflow-hidden">
                    <button
                        v-for="c in communeResultats" :key="c.code" type="button"
                        class="list-group-item list-group-item-action small text-start w-100"
                        @click="ajouterCommune(c)"
                    >
                        <b>{{ c.nom }}</b> <span class="text-muted">({{ c.code }})</span>
                    </button>
                </div>
                <div v-if="s.communes.length" class="d-flex flex-wrap gap-2 mt-2">
                    <span v-for="c in s.communes" :key="c.code" class="badge text-bg-light border d-inline-flex align-items-center gap-1">
                        {{ c.nom }} ({{ c.code }})
                        <button type="button" class="btn-close" style="font-size:.6rem" :aria-label="'Retirer ' + c.nom" @click="retirerCommune(c.code)"></button>
                    </span>
                </div>
            </div>
            <div v-if="s.type === 'commune_retrait'" class="mb-3">
                <label class="form-label small mb-1">Communes du périmètre à retirer <span class="text-danger">*</span></label>
                <div v-if="s.perimetreErreur" class="small text-danger mb-1">{{ s.perimetreErreur }}</div>
                <div v-if="!s.perimetreCharge" class="small text-muted">
                    <div v-if="s.perimetreEnCours">
                        <span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>
                        Chargement des communes du projet…
                    </div>
                    <button v-else type="button" class="btn btn-sm btn-outline-secondary" @click="chargerPerimetre()">
                        Réessayer le chargement
                    </button>
                </div>
                <template v-else>
                    <div style="max-height: 240px; overflow-y: auto;" class="border rounded-3 p-2">
                        <label
                            v-for="c in s.perimetre" :key="c.code"
                            class="d-flex align-items-center gap-2 px-2 py-1 rounded small"
                            :class="{ 'text-bg-light': s.communes.some((x) => x.code === c.code) }"
                        >
                            <input
                                type="checkbox" class="form-check-input m-0"
                                :checked="s.communes.some((x) => x.code === c.code)"
                                @change="basculerCommuneRetrait(c)"
                            />
                            <span>
                                <b>{{ c.libelle }}</b> <span class="text-muted">({{ c.code }})</span>
                                <span v-if="c.departement_label" class="text-muted"> · {{ c.departement_label }}</span>
                            </span>
                        </label>
                    </div>
                    <div class="small text-muted mt-1">
                        {{ s.communes.length }} commune(s) sélectionnée(s) sur {{ s.perimetre.length }}.
                    </div>
                </template>
            </div>
            <div v-if="s.type === 'signalement_inexistant'" class="mb-3">
                <div class="alert alert-warning small py-2 mb-2">
                    À réserver aux projets qui n'existent réellement pas (doublon déjà recensé,
                    invention, ligne erronée d'un fichier officiel) : à la validation, la fiche et ses
                    communes disparaissent de l'Observatoire. En cas de simple doute, préférez le
                    verdict « Incertain » ou une note.
                </div>
                <label class="form-label small mb-1">Pourquoi cet ABC n'existe pas <span class="text-danger">*</span></label>
                <textarea class="form-control" rows="3" placeholder="Ex. « Doublon de l'ABC de X, déjà recensé », « Aucune trace de cet ABC sur le site de la commune ni chez l'OFB »…" v-model="s.texte"></textarea>
            </div>
            <div v-if="s.type === 'autre'" class="mb-3">
                <label class="form-label small mb-1">Correction à apporter <span class="text-danger">*</span></label>
                <textarea class="form-control" rows="3" placeholder="Décrivez la correction (nom, structure porteuse, communes…)" v-model="s.texte"></textarea>
            </div>

            <div class="mb-3">
                <label class="form-label small mb-1">Commentaire pour la modération <span class="text-muted">(optionnel, 500 caractères max)</span></label>
                <input type="text" class="form-control" maxlength="500" placeholder="Contexte utile à la modération qui contrôlera votre contribution" v-model="s.commentaire" />
            </div>

            <template v-if="anonyme">
                <div class="form-check small mb-3">
                    <input class="form-check-input" type="checkbox" id="sugg-compris" v-model="s.compris" />
                    <label class="form-check-label" for="sugg-compris">
                        Je comprends que ma proposition sera vérifiée par un modérateur avant publication.
                    </label>
                </div>

                <div class="mb-3">
                    <label v-if="s.captcha" class="form-label small mb-1">
                        Anti-spam : {{ s.captcha.question }} <span class="text-danger">*</span>
                    </label>
                    <input type="text" class="form-control" placeholder="Votre réponse" v-model="s.captchaReponse" />
                    <div v-if="captchaErreur" class="small text-danger mt-1">
                        {{ captchaErreur }}
                        <button type="button" class="btn btn-sm btn-outline-secondary py-0 ms-1" @click="chargerCaptcha()">Réessayer</button>
                    </div>
                </div>
            </template>

            <div class="form-check small mb-3">
                <input class="form-check-input" type="checkbox" id="sugg-licence" v-model="s.accepte" />
                <label class="form-check-label" for="sugg-licence">
                    <template v-if="anonyme">
                        J'accepte que ma correction, si elle est validée par la modération, soit publiée
                        et réutilisée librement (y compris via l'API publique) sous
                        <a href="https://www.etalab.gouv.fr/wp-content/uploads/2017/04/ETALAB-Licence-Ouverte-v2.0.pdf" target="_blank" rel="noopener">Licence Ouverte 2.0 (Etalab)</a>,
                        créditée « Contributeur anonyme » — aucune donnée personnelle n'est collectée.
                    </template>
                    <template v-else>
                        J'accepte que ma contribution soit publiée et réutilisée librement (y compris
                        via l'API publique) sous
                        <a href="https://www.etalab.gouv.fr/wp-content/uploads/2017/04/ETALAB-Licence-Ouverte-v2.0.pdf" target="_blank" rel="noopener">Licence Ouverte 2.0 (Etalab)</a>,
                        créditée à mon nom — sauf si j'ai choisi de rendre mes contributions anonymes
                        dans mon espace membre (elles apparaîtront alors comme « par un contributeur anonyme »).
                    </template>
                </label>
            </div>

            <div v-if="s.message" class="small mb-2" :class="s.ok ? 'text-success' : 'text-danger'">
                {{ s.message }}
                <template v-if="s.contact">
                    <Link href="/contact" class="fw-semibold">Décrire le territoire réel via le formulaire de contact</Link>
                </template>
            </div>

            <div class="d-flex justify-content-end gap-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" @click="emit('fermer')">Fermer</button>
                <button type="button" class="btn btn-sm btn-success" :disabled="s.sending || s.publiee || s.envoyee" @click="envoyer()">
                    {{ s.publiee ? 'Correction publiée' : (s.envoyee ? 'Proposition envoyée' : (s.sending ? 'Envoi…' : (anonyme ? 'Envoyer la proposition' : (peutTrancher ? 'Appliquer la correction' : 'Publier la correction')))) }}
                </button>
            </div>
            </template>
        </div>
    </div>
</template>

<style scoped>
/* Honeypot : hors écran et hors tabulation, invisible pour un humain. */
.sugg-honeypot {
    position: absolute;
    left: -9999px;
    width: 1px;
    height: 1px;
    opacity: 0;
}
</style>

<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import AdminLayout from '../../Components/Admin/AdminLayout.vue';
import Seo from '../../Components/Seo.vue';
import Pagination from '../../Components/Admin/Pagination.vue';
import { STATUT_LABEL, VERDICT } from '../../map/constants.js';
import { parsePayload, payloadLines } from '../../utils/contributionDisplay.js';

const props = defineProps({
    isAdmin: { type: Boolean, default: false },
    recentes: { type: Number, default: 0 },
    enAttente: { type: Number, default: 0 },
    contributions: { type: Object, required: true },
    statut: { type: String, default: 'validee' },
    counts: { type: Object, default: () => ({}) },
    // Message des liens Valider/Refuser des mails de notification (URLs
    // signées) : validee | deja | refuser | erreur.
    mail: { type: String, default: '' },
    // Proposition ciblée par le bouton « Refuser » du mail : son formulaire
    // de refus s'ouvre directement.
    mailCid: { type: Number, default: null },
    // Raisons de refus sélectionnables (code => libellé public).
    raisonsRefus: { type: Object, default: () => ({}) },
});

const ETAT_LABEL = { validee: 'publiée', retiree: 'retirée', refusee: 'refusée', annulee: 'annulée', en_attente: 'en attente' };
const TYPE_LABEL = { statut: 'Statut', date_debut: 'Date de début', structure_porteuse: 'Structure porteuse', note: 'Note', lien: 'Lien', autre: 'Autre info', nouveau_projet: 'Nouvel ABC', commune_ajout: 'Ajout de commune(s)', commune_retrait: 'Retrait de commune(s)', signalement_inexistant: 'Signalement « ABC inexistant »' };
const STATUTS = { termine: 'Terminé', en_cours: 'En cours', va_debuter: 'Va débuter', inconnu: 'Statut inconnu' };
// Lien cliquable uniquement en http(s) : un schéma javascript: stocké ne
// doit jamais devenir un href (cible privilégiée : les modérateurs).
const lienSur = (u) => typeof u === 'string' && /^https?:\/\//i.test(u);
// Types éditables depuis le panneau (même liste que ContributionService::TYPES_MODIFIABLES).
const TYPES_MODIFIABLES = ['statut', 'date_debut', 'structure_porteuse', 'note', 'lien', 'autre'];

const tabs = [
    { key: 'en_attente', label: 'En attente' },
    { key: 'validee', label: 'Publiées' },
    { key: 'historique', label: 'Retirées / historique' },
    { key: 'toutes', label: 'Toutes' },
];

const MESSAGES_MAIL = {
    validee: 'Proposition validée depuis le mail : la correction est publiée sur la fiche.',
    deja: 'Cette proposition a déjà été traitée (lien à usage unique).',
    refuser: 'Choisissez la ou les raisons du refus dans la liste ci-dessous.',
    erreur: "La validation a échoué : ouvrez la proposition dans le panneau pour la traiter à la main.",
};

const busy = ref(false);
const actionMsg = ref('');
const actionOk = ref(true);

const etatLabel = (s) => ETAT_LABEL[s] || s;
const typeLabel = (t) => TYPE_LABEL[t] || t;
const verdictLabel = (v) => (VERDICT[v] || {}).label || v;

const errMsg = (e) => (e && e.response && e.response.data && (e.response.data.error || e.response.data.message)) || (e && e.message) || 'Erreur';

const cards = computed(() =>
    (props.contributions.data || []).map((c) => {
        const raw = parsePayload(c.payload_json);
        return {
            ...c,
            // Proposition d'ABC manquant non encore rattachée : le nom
            // proposé tient lieu d'intitulé de fiche.
            titre: c.projet_nom || (c.type === 'nouveau_projet' ? raw.nom : c.projet_id),
            raw,
            payload: payloadLines(raw),
            modifiable: c.statut === 'validee' && TYPES_MODIFIABLES.includes(c.type),
        };
    }),
);

async function act(c, action) {
    let body = {};
    if (action === 'retirer') {
        const confirmer = window.confirm(`Retirer cette contribution ${
            c.type === 'nouveau_projet' ? '(le projet créé, ses communes et son verdict seront supprimés)' : '(son effet sur la fiche sera annulé)'
        } ?`);
        if (!confirmer) return;
    }
    busy.value = true;
    actionMsg.value = '';
    try {
        const r = await axios.post(`/api/admin/contributions/${c.id}/${action}`, body);
        actionMsg.value = r.data?.message || 'Action effectuée.';
        actionOk.value = true;
        router.reload({ only: ['contributions', 'counts', 'recentes', 'enAttente'] });
    } catch (e) {
        actionMsg.value = 'Erreur : ' + errMsg(e);
        actionOk.value = false;
    } finally {
        busy.value = false;
    }
}

/* File d'attente des propositions anonymes : validation (publication
   immédiate via le pipeline standard, crédit « un contributeur anonyme »)
   et refus motivé (raisons affichées telles quelles au public). */
const refus = reactive({ id: null, sending: false, message: '', ok: true, raisons: [], note: '' });

const validerAttente = async (c) => {
    if (busy.value) return;
    busy.value = true;
    actionMsg.value = '';
    try {
        await axios.post(`/api/admin/contributions/${c.id}/valider`);
        actionMsg.value = 'Proposition validée : la correction est publiée sur la fiche (crédit « un contributeur anonyme »).';
        actionOk.value = true;
        router.reload({ only: ['contributions', 'counts', 'recentes', 'enAttente'] });
    } catch (e) {
        actionMsg.value = 'Erreur : ' + errMsg(e);
        actionOk.value = false;
    } finally {
        busy.value = false;
    }
};

const ouvrirRefus = (c) => {
    refus.id = c.id;
    refus.raisons = [];
    refus.note = '';
    refus.message = '';
    refus.ok = true;
};

// Arrivée depuis le bouton « Refuser » d'un mail de notification : le
// formulaire de refus de la proposition visée s'ouvre directement. Le
// contrôleur redirige vers la page qui contient la proposition (M14) ;
// si elle reste introuvable ici, afficher une erreur explicite au lieu
// d'un silence (proposition déjà traitée, autre onglet…).
const mailErreur = ref('');
watch(() => [props.mail, props.mailCid], () => {
    if (props.mail !== 'refuser' || !props.mailCid) return;
    const c = cards.value.find((x) => x.id === props.mailCid && x.statut === 'en_attente');
    if (c) {
        mailErreur.value = '';
        ouvrirRefus(c);
    } else {
        mailErreur.value = `Proposition n° ${props.mailCid} introuvable dans la file « En attente » : elle a probablement déjà été traitée.`;
    }
}, { immediate: true });

const envoyerRefus = async (c) => {
    if (refus.id == null || refus.sending) return;
    if (refus.raisons.length === 0) {
        refus.ok = false;
        refus.message = 'Choisissez au moins une raison de refus.';
        return;
    }
    refus.sending = true;
    refus.message = '';
    try {
        await axios.post(`/api/admin/contributions/${c.id}/refuser`, {
            raisons: refus.raisons,
            note: refus.note.trim() || null,
        });
        refus.id = null;
        actionMsg.value = 'Proposition refusée : les raisons sont visibles sur l\'historique public des contributions.';
        actionOk.value = true;
        router.reload({ only: ['contributions', 'counts', 'recentes', 'enAttente'] });
    } catch (e) {
        refus.ok = false;
        refus.message = 'Erreur : ' + errMsg(e);
    } finally {
        refus.sending = false;
    }
};

/* Édition d'une contribution publiée (types simples) : le payload corrigé
   est renvoyé à /modifier, le back recalcule l'effet sur la fiche. */
const edition = reactive({ id: null, sending: false, message: '', ok: true });
const champs = reactive({});

const ouvrirEdition = (c) => {
    edition.id = c.id;
    edition.message = '';
    edition.ok = true;
    champs.statut_suggere = c.raw.statut_suggere || 'termine';
    champs.annee_debut = c.raw.annee_debut_suggeree || '';
    champs.annee_fin = c.raw.annee_fin_suggeree || '';
    champs.statut_date = c.raw.statut_suggere || '';
    champs.structure_porteuse = c.raw.structure_porteuse || '';
    champs.source = c.raw.source || '';
    champs.note = c.raw.note || '';
    champs.lien = c.raw.lien || '';
    champs.texte = c.raw.texte || '';
    champs.commentaire = c.commentaire || '';
};

const envoyerEdition = async () => {
    if (edition.id == null || edition.sending) return;
    const c = cards.value.find((x) => x.id === edition.id);
    if (!c) return;

    const body = {};
    // Source obligatoire sauf si le statut constaté est « inconnu » : on
    // affirme justement ne pas avoir pu déterminer le statut.
    const sourceRequise = (c.type === 'statut' && champs.statut_suggere !== 'inconnu')
        || (c.type === 'date_debut' && champs.statut_date !== 'inconnu');
    if (c.type === 'statut') {
        body.statut_suggere = champs.statut_suggere;
        body.source = champs.source;
        if (sourceRequise && !champs.source.trim()) {
            edition.ok = false;
            edition.message = 'Une source est obligatoire pour une correction de statut.';
            return;
        }
        if (champs.note.trim()) body.note = champs.note;
    }
    if (c.type === 'date_debut') {
        if (!champs.annee_debut) {
            edition.ok = false;
            edition.message = "L'année de début est obligatoire.";
            return;
        }
        body.annee_debut_suggeree = Number(champs.annee_debut);
        if (champs.annee_fin) body.annee_fin_suggeree = Number(champs.annee_fin);
        if (champs.statut_date) body.statut_suggere = champs.statut_date;
        body.source = champs.source;
        if (sourceRequise && !champs.source.trim()) {
            edition.ok = false;
            edition.message = 'Une source est obligatoire pour une correction de dates.';
            return;
        }
        if (champs.note.trim()) body.note = champs.note;
    }
    if (c.type === 'structure_porteuse') {
        if (!champs.structure_porteuse.trim()) {
            edition.ok = false;
            edition.message = 'La structure porteuse ne peut pas être vide.';
            return;
        }
        if (!champs.source.trim()) {
            edition.ok = false;
            edition.message = 'Une source est obligatoire pour une correction de structure porteuse.';
            return;
        }
        body.structure_porteuse = champs.structure_porteuse.trim();
        body.source = champs.source;
    }
    if (c.type === 'note') {
        if (!champs.note.trim()) {
            edition.ok = false;
            edition.message = 'La note ne peut pas être vide.';
            return;
        }
        body.note = champs.note;
    }
    if (c.type === 'lien') {
        if (!champs.lien.trim()) {
            edition.ok = false;
            edition.message = 'Le lien ne peut pas être vide.';
            return;
        }
        body.lien = champs.lien;
    }
    if (c.type === 'autre') {
        if (!champs.texte.trim()) {
            edition.ok = false;
            edition.message = 'Le texte ne peut pas être vide.';
            return;
        }
        body.texte = champs.texte;
    }
    if (champs.commentaire !== (c.commentaire || '')) body.commentaire = champs.commentaire || '';

    edition.sending = true;
    edition.message = '';
    try {
        await axios.post(`/api/admin/contributions/${edition.id}/modifier`, body);
        edition.id = null;
        actionMsg.value = 'Contribution corrigée : la fiche a été mise à jour.';
        actionOk.value = true;
        router.reload({ only: ['contributions', 'counts', 'recentes'] });
    } catch (e) {
        edition.ok = false;
        edition.message = 'Erreur : ' + errMsg(e);
    } finally {
        edition.sending = false;
    }
};
</script>

<template>
    <AdminLayout :is-admin="isAdmin" :recentes="recentes" :en-attente="enAttente">
        <Seo noindex title="Administration — contributions" description="Registre des contributions publiées de l'Observatoire des ABC." />
        <div class="d-flex flex-wrap align-items-baseline gap-2 mb-1">
            <h1 class="h3 mb-0">Contributions</h1>
            <span class="text-muted">surveillance des contributions publiées par les inscrits</span>
        </div>
        <p class="text-muted small mb-3">
            Les contributions des inscrits vérifiés sont publiées immédiatement, sans file de modération.
            Vous pouvez les corriger ou les retirer a posteriori ; toute action est journalisée dans les journaux d'audit.
            Les propositions anonymes (sans compte), elles, attendent une validation ou un refus motivé dans l'onglet « En attente ».
        </p>

        <div v-if="mail && MESSAGES_MAIL[mail]" class="alert alert-info small py-2">{{ MESSAGES_MAIL[mail] }}</div>

        <ul class="nav nav-tabs mb-3">
            <li v-for="t in tabs" :key="t.key" class="nav-item">
                <Link
                    class="nav-link d-flex align-items-center gap-2"
                    :class="{ active: statut === t.key }"
                    :href="`/admin/contributions?statut=${t.key}`"
                    :aria-current="statut === t.key ? 'page' : null"
                >
                    {{ t.label }}
                    <span v-if="counts[t.key] != null" class="badge rounded-pill" :class="statut === t.key ? 'text-bg-success' : 'text-bg-light'">{{ counts[t.key] }}</span>
                </Link>
            </li>
        </ul>

        <div v-if="actionMsg" class="small mb-2" :class="actionOk ? 'text-success' : 'text-danger'">{{ actionMsg }}</div>
        <div v-if="mailErreur" class="alert alert-warning py-2 small mb-2">{{ mailErreur }}</div>

        <div v-if="cards.length === 0" class="text-center text-muted py-5">Aucune contribution dans cette catégorie.</div>
        <div v-for="c in cards" :key="c.id" class="card shadow-sm mb-2">
            <div class="card-header bg-white d-flex flex-wrap align-items-center gap-2 py-2">
                <span class="chip" :class="c.statut">{{ etatLabel(c.statut) }}</span>
                <span class="fw-semibold">{{ c.titre || (c.type === 'nouveau_projet' ? 'Nouvel ABC proposé' : c.projet_id) }}</span>
                <span class="text-muted small">· {{ typeLabel(c.type) }}</span>
                <span v-if="c.reference" class="badge text-bg-light border ms-auto">réf. {{ c.reference }}</span>
            </div>
            <div class="card-body py-2">
                <div class="small text-muted">
                    <template v-if="c.ip">IP {{ c.ip }} · </template>
                    <template v-else>Proposition anonyme (sans compte) · </template>
                    {{ c.created_at }}<template v-if="c.user_agent"> · {{ c.user_agent.slice(0, 60) }}</template>
                </div>
                <div v-if="c.commentaire" class="small text-muted mt-1"><i class="bi bi-chat-left-text me-1" aria-hidden="true"></i>{{ c.commentaire }}</div>

                <!-- File d'attente : diff visuel avant/après (la valeur
                     actuelle est lue sur la fiche au moment du rendu). -->
                <div v-if="c.statut === 'en_attente' && c.diff" class="payload">
                    <div v-for="(ligne, i) in c.diff" :key="i" class="mb-1">
                        <b>{{ ligne.champ }} :</b>
                        <span class="diff-avant">{{ ligne.actuel || '—' }}</span>
                        <i class="bi bi-arrow-right mx-1" aria-hidden="true"></i>
                        <span class="diff-apres">{{ ligne.propose }}</span>
                    </div>
                </div>
                <div v-else class="payload">
                    <template v-for="(line, i) in c.payload" :key="i">
                        <b>{{ line.label }} :</b>
                        <a v-if="line.link" :href="line.value" target="_blank" rel="noopener">{{ line.value }}</a>
                        <span v-else>{{ line.value }}</span>
                        <br v-if="i < c.payload.length - 1" />
                    </template>
                </div>
                <div v-if="c.raisons_refus_json && c.raisons_refus_json.length" class="small text-danger mt-1">
                    <i class="bi bi-x-circle me-1" aria-hidden="true"></i>Raisons du refus : {{ c.raisons_refus_json.map((r) => raisonsRefus[r] || r).join(' ; ') }}
                </div>
                <div v-if="c.note_admin" class="small text-muted mt-1">Note : {{ c.note_admin }}</div>
                <div v-if="c.traite_par" class="small text-muted">{{ c.traite_par }} le {{ c.traite_le }}</div>
                <div v-if="c.verif_etat && c.verif_etat !== 'a_verifier'" class="small text-muted">
                    Verdict actuel : {{ verdictLabel(c.verif_etat) }}
                    <template v-if="c.verif_note"> — {{ c.verif_note }}</template>
                    <template v-if="c.verif_lien"> · <a v-if="lienSur(c.verif_lien)" :href="c.verif_lien" target="_blank" rel="noopener">Lien source</a><span v-else class="text-muted">{{ c.verif_lien }}</span></template>
                </div>
                <div v-if="c.type === 'nouveau_projet' && c.statut === 'validee'" class="small text-info mt-1">
                    <i class="bi bi-info-circle me-1" aria-hidden="true"></i>
                    ABC créé par cette proposition : « Retirer » supprime le projet, ses communes et son verdict
                    (la proposition reste tracée dans l'historique).
                </div>
                <div v-else-if="c.type === 'signalement_inexistant' && c.statut === 'validee'" class="small text-info mt-1">
                    <i class="bi bi-info-circle me-1" aria-hidden="true"></i>
                    Signalement appliqué : le projet a disparu de l'Observatoire. « Retirer » lève l'exclusion
                    (projet ré-importé au prochain collect) ; un ABC proposé par un contributeur, lui, est irrécupérable.
                </div>

                <template v-if="edition.id === c.id">
                    <hr class="my-2" />
                    <div class="row g-2">
                        <div v-if="c.type === 'statut'" class="col-md-6">
                            <label class="form-label small mb-1">Statut constaté</label>
                            <select class="form-select form-select-sm" v-model="champs.statut_suggere">
                                <option v-for="(label, k) in STATUTS" :key="k" :value="k">{{ label }}</option>
                            </select>
                        </div>
                        <template v-if="c.type === 'date_debut'">
                            <div class="col-md-3">
                                <label class="form-label small mb-1">Année de début <span class="text-danger">*</span></label>
                                <input type="number" min="1990" max="2040" class="form-control form-control-sm" v-model="champs.annee_debut" />
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small mb-1">Année de fin</label>
                                <input type="number" min="1990" max="2040" class="form-control form-control-sm" v-model="champs.annee_fin" />
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small mb-1">Statut constaté</label>
                                <select class="form-select form-select-sm" v-model="champs.statut_date">
                                    <option value="">Statut calculé automatiquement</option>
                                    <option v-for="(label, k) in STATUTS" :key="k" :value="k">{{ label }}</option>
                                </select>
                            </div>
                        </template>
                        <div v-if="c.type === 'structure_porteuse'" class="col-12">
                            <label class="form-label small mb-1">Structure porteuse <span class="text-danger">*</span></label>
                            <input type="text" class="form-control form-control-sm" maxlength="300" placeholder="Ex. Commune de X…" v-model="champs.structure_porteuse" />
                        </div>
                        <div v-if="['statut', 'date_debut', 'structure_porteuse'].includes(c.type)" class="col-md-6">
                            <label class="form-label small mb-1">
                                Source
                                <span v-if="c.type === 'structure_porteuse' || (c.type === 'statut' && champs.statut_suggere !== 'inconnu') || (c.type === 'date_debut' && champs.statut_date !== 'inconnu')" class="text-danger">*</span>
                                <span v-else class="text-muted">(facultative : « Statut inconnu »)</span>
                            </label>
                            <input type="text" class="form-control form-control-sm" placeholder="https://…" v-model="champs.source" />
                        </div>
                        <div v-if="c.type === 'note'" class="col-12">
                            <label class="form-label small mb-1">Note <span class="text-danger">*</span></label>
                            <textarea class="form-control form-control-sm" rows="3" v-model="champs.note"></textarea>
                        </div>
                        <div v-if="c.type === 'statut' || c.type === 'date_debut'" class="col-12">
                            <label class="form-label small mb-1">Note publique <span class="text-muted">(optionnelle)</span></label>
                            <textarea class="form-control form-control-sm" rows="2" placeholder="Précision affichée sur la fiche (ex. raison d'un « statut inconnu »)" v-model="champs.note"></textarea>
                        </div>
                        <div v-if="c.type === 'lien'" class="col-12">
                            <label class="form-label small mb-1">Lien <span class="text-danger">*</span></label>
                            <input type="text" class="form-control form-control-sm" placeholder="https://…" v-model="champs.lien" />
                        </div>
                        <div v-if="c.type === 'autre'" class="col-12">
                            <label class="form-label small mb-1">Texte <span class="text-danger">*</span></label>
                            <textarea class="form-control form-control-sm" rows="3" v-model="champs.texte"></textarea>
                        </div>
                        <div class="col-12">
                            <label class="form-label small mb-1">Commentaire</label>
                            <input type="text" class="form-control form-control-sm" v-model="champs.commentaire" />
                        </div>
                    </div>
                    <div v-if="edition.message" class="small mt-2" :class="edition.ok ? 'text-success' : 'text-danger'">{{ edition.message }}</div>
                    <div class="d-flex gap-2 flex-wrap mt-2">
                        <button class="btn btn-sm btn-success" :disabled="edition.sending" @click="envoyerEdition()">
                            {{ edition.sending ? 'Enregistrement…' : 'Enregistrer la correction' }}
                        </button>
                        <button class="btn btn-sm btn-outline-secondary" @click="edition.id = null">Annuler</button>
                    </div>
                </template>

                <template v-else-if="c.statut === 'en_attente'">
                    <div class="d-flex gap-2 flex-wrap mt-2">
                        <button
                            class="btn btn-sm btn-success"
                            :disabled="busy"
                            title="Publie la correction sur la fiche (crédit « un contributeur anonyme »), via le pipeline standard : effet + journal d'audit, réversible par « Retirer »"
                            @click="validerAttente(c)"
                        ><i class="bi bi-check-lg me-1" aria-hidden="true"></i>Valider et publier</button>
                        <button
                            class="btn btn-sm btn-danger"
                            :disabled="busy"
                            title="Refuse la proposition : les raisons choisies sont affichées au public sur l'historique des contributions"
                            @click="ouvrirRefus(c)"
                        ><i class="bi bi-x-lg me-1" aria-hidden="true"></i>Refuser…</button>
                        <Link class="btn btn-sm btn-outline-secondary" :href="`/contributions?statut=en_attente`" title="Historique public : le projet et le champ visés sont visibles, jamais la valeur proposée">Historique public</Link>
                    </div>

                    <div v-if="refus.id === c.id" class="border rounded-3 p-2 mt-2">
                        <label class="form-label small mb-1">Raisons du refus <span class="text-danger">*</span> <span class="text-muted">(affichées telles quelles au public)</span></label>
                        <div v-for="(label, code) in raisonsRefus" :key="code" class="form-check">
                            <input
                                :id="`refus-${c.id}-${code}`" class="form-check-input" type="checkbox"
                                :value="code" v-model="refus.raisons"
                            />
                            <label class="form-check-label small" :for="`refus-${c.id}-${code}`">
                                {{ label }}<template v-if="code === 'inapproprie_spam'"> — affichage public générique, sans reproduire le contenu</template>
                            </label>
                        </div>
                        <label class="form-label small mb-1 mt-2">
                            Reformulation publique <span class="text-muted">(facultative, max 500 caractères — sobre, aucun élément personnel)</span>
                        </label>
                        <textarea class="form-control form-control-sm" rows="2" maxlength="500" v-model="refus.note"></textarea>
                        <div v-if="refus.message" class="small mt-2" :class="refus.ok ? 'text-success' : 'text-danger'">{{ refus.message }}</div>
                        <div class="d-flex gap-2 flex-wrap mt-2">
                            <button class="btn btn-sm btn-danger" :disabled="refus.sending" @click="envoyerRefus(c)">
                                {{ refus.sending ? 'Envoi…' : 'Confirmer le refus' }}
                            </button>
                            <button class="btn btn-sm btn-outline-secondary" @click="refus.id = null">Annuler</button>
                        </div>
                    </div>
                </template>

                <div v-else-if="c.statut === 'validee'" class="d-flex gap-2 flex-wrap mt-2">
                    <button
                        v-if="c.modifiable"
                        class="btn btn-sm btn-outline-primary"
                        :disabled="busy"
                        title="Corrige le contenu de la contribution et recalcule son effet sur la fiche"
                        @click="ouvrirEdition(c)"
                    ><i class="bi bi-pencil me-1" aria-hidden="true"></i>Modifier</button>
                    <button
                        v-else
                        class="btn btn-sm btn-outline-secondary" disabled
                        title="Ce type de contribution ne peut pas être édité : retirez-la et refaites la correction directement"
                    ><i class="bi bi-pencil me-1" aria-hidden="true"></i>Non modifiable</button>
                    <button
                        class="btn btn-sm btn-warning"
                        :disabled="busy"
                        :title="c.type === 'nouveau_projet' ? 'Supprime le projet créé (communes et verdict compris) ; la proposition reste tracée'
                            : c.type === 'signalement_inexistant' ? 'Lève l\'exclusion : le projet sera ré-importé au prochain collect (un projet proposé par un contributeur, lui, est irrécupérable)'
                            : c.type === 'commune_ajout' ? 'Retire les communes ajoutées'
                            : c.type === 'commune_retrait' ? 'Rétablit les communes retirées'
                            : 'Annule l\'effet de la contribution sur la fiche'"
                        @click="act(c, 'retirer')"
                    ><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Retirer</button>
                </div>
            </div>
        </div>

        <Pagination :paginator="contributions" />

        <p class="foot">
            RGPD : l'adresse IP des contributeurs est conservée uniquement pour le contrôle a posteriori des
            corrections et ne sert à aucun autre traitement.
        </p>
    </AdminLayout>
</template>

<style scoped>
.chip {
    display: inline-block;
    font-size: 11px;
    padding: 2px 8px;
    border-radius: 999px;
    background: #e2e8f0;
    color: #334155;
}
.chip.en_attente { background: #fef9c3; color: #854d0e; }
.chip.validee { background: #e8f5e9; color: #1b5e20; }
.chip.refusee { background: #fde8e8; color: #7f1d1d; }
.chip.retiree { background: #e2e8f0; color: #475569; }
.payload {
    margin-top: 6px;
    font-size: 13px;
    background: #f8fafc;
    border-radius: 6px;
    padding: 8px 10px;
    white-space: pre-wrap;
    word-break: break-word;
    border: 1px solid #e9ecef;
}
.payload b { color: #0f172a; }
/* Diff avant/après des propositions en attente. */
.diff-avant { color: #b91c1c; text-decoration: line-through; }
.diff-apres { color: #14532d; font-weight: 600; }
.foot {
    margin-top: 20px;
    font-size: 12px;
    color: #64748b;
    line-height: 1.6;
}
</style>

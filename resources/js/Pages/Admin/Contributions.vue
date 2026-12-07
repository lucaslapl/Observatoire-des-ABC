<script setup>
import { computed, reactive, ref } from 'vue';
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
    contributions: { type: Object, required: true },
    statut: { type: String, default: 'validee' },
    counts: { type: Object, default: () => ({}) },
});

const ETAT_LABEL = { validee: 'publiée', retiree: 'retirée', refusee: 'refusée', annulee: 'annulée', en_attente: 'en attente' };
const TYPE_LABEL = { statut: 'Statut', date_debut: 'Date de début', structure_porteuse: 'Structure porteuse', note: 'Note', lien: 'Lien', autre: 'Autre info', nouveau_projet: 'Nouvel ABC', commune_ajout: 'Ajout de commune(s)', commune_retrait: 'Retrait de commune(s)', signalement_inexistant: 'Signalement « ABC inexistant »' };
const STATUTS = { termine: 'Terminé', en_cours: 'En cours', va_debuter: 'Va débuter', inconnu: 'Statut inconnu' };
// Types éditables depuis le panneau (même liste que ContributionService::TYPES_MODIFIABLES).
const TYPES_MODIFIABLES = ['statut', 'date_debut', 'structure_porteuse', 'note', 'lien', 'autre'];

const tabs = [
    { key: 'validee', label: 'Publiées' },
    { key: 'historique', label: 'Retirées / historique' },
    { key: 'toutes', label: 'Toutes' },
];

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
        router.reload({ only: ['contributions', 'counts', 'recentes'] });
    } catch (e) {
        actionMsg.value = 'Erreur : ' + errMsg(e);
        actionOk.value = false;
    } finally {
        busy.value = false;
    }
}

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
    <AdminLayout :is-admin="isAdmin" :recentes="recentes">
        <Seo noindex title="Administration — contributions" description="Registre des contributions publiées de l'Observatoire des ABC." />
        <div class="d-flex flex-wrap align-items-baseline gap-2 mb-1">
            <h1 class="h3 mb-0">Contributions</h1>
            <span class="text-muted">surveillance des contributions publiées par les inscrits</span>
        </div>
        <p class="text-muted small mb-3">
            Les contributions des inscrits vérifiés sont publiées immédiatement, sans file de modération.
            Vous pouvez les corriger ou les retirer a posteriori ; toute action est journalisée dans les journaux d'audit.
        </p>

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

        <div v-if="cards.length === 0" class="text-center text-muted py-5">Aucune contribution dans cette catégorie.</div>
        <div v-for="c in cards" :key="c.id" class="card shadow-sm mb-2">
            <div class="card-header bg-white d-flex flex-wrap align-items-center gap-2 py-2">
                <span class="chip" :class="c.statut">{{ etatLabel(c.statut) }}</span>
                <span class="fw-semibold">{{ c.titre || (c.type === 'nouveau_projet' ? 'Nouvel ABC proposé' : c.projet_id) }}</span>
                <span class="text-muted small">· {{ typeLabel(c.type) }}</span>
            </div>
            <div class="card-body py-2">
                <div class="small text-muted">
                    <span v-if="c.structure_porteuse">{{ c.structure_porteuse }} · </span>
                    IP {{ c.ip }} · {{ c.created_at }}<template v-if="c.user_agent"> · {{ c.user_agent.slice(0, 60) }}</template>
                </div>
                <div v-if="c.commentaire" class="small text-muted mt-1"><i class="bi bi-chat-left-text me-1" aria-hidden="true"></i>{{ c.commentaire }}</div>
                <div class="payload">
                    <template v-for="(line, i) in c.payload" :key="i">
                        <b>{{ line.label }} :</b>
                        <a v-if="line.link" :href="line.value" target="_blank" rel="noopener">{{ line.value }}</a>
                        <span v-else>{{ line.value }}</span>
                        <br v-if="i < c.payload.length - 1" />
                    </template>
                </div>
                <div v-if="c.note_admin" class="small text-muted mt-1">Note admin : {{ c.note_admin }}</div>
                <div v-if="c.traite_par" class="small text-muted">{{ c.traite_par }} le {{ c.traite_le }}</div>
                <div v-if="c.verif_etat && c.verif_etat !== 'a_verifier'" class="small text-muted">
                    Verdict actuel : {{ verdictLabel(c.verif_etat) }}
                    <template v-if="c.verif_note"> — {{ c.verif_note }}</template>
                    <template v-if="c.verif_lien"> · <a :href="c.verif_lien" target="_blank" rel="noopener">Lien source</a></template>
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
.foot {
    margin-top: 20px;
    font-size: 12px;
    color: #64748b;
    line-height: 1.6;
}
</style>

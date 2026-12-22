/**
 * Construction du HTML des popups Leaflet (fiche projet, contribution,
 * marqueurs multiples). Pures : testables sans DOM.
 */
import {
    COLOR, STATUT_LABEL, VERDICT, SRC_FR,
    dStatut, srcChip, delBtn, esc,
} from './constants.js';

/**
 * URL sûre pour un href : retourne l'URL d'origine (trimée) si son
 * schéma est http/https, null sinon (javascript:, data:, vbscript:…).
 * Tout lien rendu depuis une donnée utilisateur passe par ici.
 */
export function safeHttpUrl(raw) {
    if (typeof raw !== 'string') return null;
    const url = raw.trim();
    if (url === '') return null;
    try {
        const u = new URL(url);
        return (u.protocol === 'http:' || u.protocol === 'https:') ? url : null;
    } catch {
        return null;
    }
}

/** Libellé court d'une URL : domaine + début du chemin, jamais l'URL entière. */
export function shortenUrl(raw, max = 48) {
    try {
        const u = new URL(raw);
        let label = u.hostname.replace(/^www\./, '');
        const path = (u.pathname && u.pathname !== '/') ? u.pathname : '';
        if (path) {
            const room = max - label.length;
            label += path.length > room ? path.slice(0, Math.max(room - 1, 2)) + '…' : path;
        }
        return label;
    } catch {
        return raw.length > max ? raw.slice(0, max - 1) + '…' : raw;
    }
}

/** Note de vérification : texte échappé, URL rendues cliquables et raccourcies, sauts de ligne conservés. */
export function noteHtml(note) {
    const re = /https?:\/\/[^\s<>"']+/g;
    let out = '';
    let last = 0;
    let m;
    while ((m = re.exec(note)) !== null) {
        out += esc(note.slice(last, m.index));
        let url = m[0];
        let trail = '';
        while (/[.,;:!?)]$/.test(url)) {
            trail = url.slice(-1) + trail;
            url = url.slice(0, -1);
        }
        out += `<a href="${esc(url)}" target="_blank" rel="noopener" title="${esc(url)}">${esc(shortenUrl(url))}</a>${esc(trail)}`;
        last = m.index + m[0].length;
    }
    return (out + esc(note.slice(last))).replace(/\n/g, '<br>');
}

/** Titre d'un projet : lien vers sa fiche (/abc/{slug}) quand le slug est
 * connu, texte simple sinon. Échappe le nom en toutes circonstances. */
export function titreHtml(p) {
    const nom = esc(p.nom);
    return p.slug
        ? `<a class="pop-title" href="/abc/${esc(p.slug)}">${nom}</a>`
        : nom;
}

/** Libellé de la plage d'années : « 2020–2023 », « 2020 », « inconnue (fin 2023) » ou « inconnue » quand l'année de début est inconnue. */
export function anneeLabel(p) {
    const d = p.annee_debut ? esc(p.annee_debut) : null;
    const f = p.annee_fin ? esc(p.annee_fin) : null;
    if (d) return f ? `${d}–${f}` : d;
    return f ? `inconnue (fin ${f})` : 'inconnue';
}

/** Popup d'un point (une commune d'un projet). */
export function buildPopup(p, isAdmin) {
    const src = p.source || '';
    const srcFr = esc(SRC_FR[src] || src);
    // ABC issu d'une proposition : le nom du contributeur remplace le
    // libellé brut de la source (anonymisé si le contributeur l'a demandé,
    // la propriété geojson porte déjà « un contributeur anonyme »).
    const srcTxt = src === 'contribution' && p.contributeur
        ? `proposé par ${esc(p.contributeur)}`
        : srcFr;
    const v = VERDICT[p.verif_etat];
    const confirme = v && ['confirme_termine', 'confirme_en_cours', 'toujours_a_venir', 'confirme_date', 'statut_inconnu'].includes(p.verif_etat);
    // Note et lien de vérification regroupés sous le verdict (bordure latérale)
    // : avec plusieurs contributions (dates + statut), chaque ligne reste lisible.
    // « Lien source » n'est affiché que s'il n'est pas déjà cité dans la note.
    const lienDejaDansNote = !!(p.verif_lien && p.verif_note && p.verif_note.includes(p.verif_lien));
    const lienSur = safeHttpUrl(p.verif_lien);
    const verifDetail = (p.verif_note ? `<small>${noteHtml(p.verif_note)}</small>` : '')
        + (p.verif_lien && !lienDejaDansNote
            ? (lienSur
                ? `<br><small><a href="${esc(lienSur)}" target="_blank" rel="noopener">Lien source</a></small>`
                : `<br><small>Lien source non cliquable : ${esc(p.verif_lien)}</small>`)
            : '');
    const verifNote = v
        ? `<br><b style="color:${v.color}">${v.label}</b>` +
        (verifDetail ? `<div class="pop-verifnote">${verifDetail}</div>` : '')
        : '';
    const info = [
        `<b>${titreHtml(p)}</b><br>${esc(p.commune)}${p.departement ? ' (' + esc(p.departement) + ')' : ''}<br>`,
        `Structure : ${esc(p.structure_porteuse || '—')}<br>Année : ${anneeLabel(p)}<br>`,
        `<b>${esc(p.categorie)}</b>`,
        !confirme && p.potentiellement_termine ? `<br><b style="color:#8d6e63"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Potentiellement terminé</b><br><small>Début ${esc(p.annee_debut)}, durée d'un ABC ≈ 3 ans</small>` : '',
        !confirme && p.potentiellement_en_cours ? `<br><b style="color:#b45309"><i class="bi bi-hourglass-split" aria-hidden="true"></i> Potentiellement en cours</b><br><small>Début annoncé ${esc(p.annee_debut)}, toujours « va débuter »</small>` : '',
        !confirme && p.donnees_2022 ? `<br><b style="color:#7f1d1d"><i class="bi bi-clock-history" aria-hidden="true"></i> Statut issu des archives 2022</b><br><small>À vérifier — site officiel hors ligne</small>` : '',
        !confirme && p.estime_termine ? `<br><b style="color:#2d6a4f"><i class="bi bi-check-lg" aria-hidden="true"></i> Terminé (estimation)</b><br><small>Statut officiel inconnu, projet débuté en ${esc(p.annee_debut)} (&gt; 5 ans)</small>` : '',
        p.anomalie ? `<br><b style="color:#b91c1c"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Commune incohérente</b><br><small>À ${Math.round(Number(p.distance_km) || 0)} km de son groupe — non reliée, à vérifier</small>` : '',
        verifNote,
        `<br><small>${p.verifie ? 'Source initiale' : 'Source'} : ${srcTxt}</small>`,
        delBtn(p, isAdmin),
    ].join('');
    return info + buildContribLink(p.projet_id);
}

/** Lien « Signaler une correction » du popup : renvoie vers la page de
 * vérification, ciblée sur le projet concerné. */
export function buildContribLink(pid) {
    return `<div class="pop-contrib" data-sugg data-pid="${esc(pid)}">` +
        `<a class="contrib-toggle" data-suggest href="/verify?projet=${encodeURIComponent(pid)}">` +
        `<i class="bi bi-lightbulb me-1" aria-hidden="true"></i>Signaler une correction</a>` +
        `</div>`;
}

/** Ligne « un projet » du popup multi-marqueur. */
export function buildMultiRow(p, isAdmin) {
    const s = dStatut(p);
    const color = COLOR[s] || COLOR.inconnu;
    const sLabel = esc(STATUT_LABEL[s] || s || '');
    const year = p.annee_debut ? ` · ${esc(p.annee_debut)}${p.annee_fin ? '–' + esc(p.annee_fin) : ''}` : '';
    const v = VERDICT[p.verif_etat];
    const verdict = v ? `<span class="multi-badge multi-verdict" style="border-color:${v.color};color:${v.color}">${v.label}</span>` : '';
    const figee = (p.donnees_2022 || p.source === 'wayback')
        ? `<div class="multi-srcnote">Statut figé à l'instantané 2022 → à vérifier (site hors ligne).</div>`
        : '';
    return `<div class="multi-row">` +
        `<span class="multi-chip" style="background:${color}"></span>` +
        `<div class="multi-main"><div class="multi-name">${titreHtml(p)}</div>` +
        `<div class="multi-tags"><span class="multi-badge" style="border-color:${color};color:${color}">${sLabel}${year}</span>` +
        srcChip(p) + verdict + `</div>${figee}</div>` +
        delBtn(p, isAdmin) +
        `</div>`;
}

/** En-tête du popup multi-marqueur. */
export function buildMultiHeader(count, nbCommunes, isAdmin) {
    const n = Number(count) || 0;
    const nc = Number(nbCommunes) || 0;
    return `<div class="multi-head"><span class="multi-count">${n}</span> ABC sur ce territoire` +
        (nc ? ` · ${nc} commune${nc > 1 ? 's' : ''}` : '') +
        (isAdmin ? '<div class="multi-adminnote">Admin : <i class="bi bi-trash" aria-hidden="true"></i> supprime un projet jugé erroné.</div>' : '') +
        `</div>`;
}

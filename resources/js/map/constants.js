/**
 * Constantes et helpers partagés de la carte et de l'admin
 * (couleurs, libellés, badges, filtrage des features GeoJSON).
 */

/**
 * Échappement HTML pour toute valeur injectée dans un gabarit construit
 * en chaîne (popups et tooltips Leaflet, qui passent par innerHTML) :
 * l'échappement Vue ne protège pas ce HTML-là.
 */
export const esc = (s) => String(s ?? '')
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

export const COLOR = { en_cours: '#2d6a4f', a_venir: '#689f38', termine: '#8d6e63', inconnu: '#a8a29e' };

/**
 * Palette de la carte : métaphore de pousse (bourgeon = va débuter,
 * vert profond = en cours, brun séché = terminé, gris pierre = inconnu).
 * Le bourgeon #689f38 est calibré pour ne pas se confondre avec le fond
 * boisé d'OSM (contraste 2.2 sur bois, 2.5 sur papier, 3.3 sur satellite)
 * tout en restant séparé du vert « en cours » (dE 43 en vision normale).
 * La palette « cvd » (Okabe-Ito) est conçue pour les daltonismes : axe
 * bleu/jaune + luminance, validée par simulation Machado (paires ≥ 29 en
 * deutéranoplie, ≥ 30 en protanoplie, ≥ 45 en tritanoplie) ; le gris clair
 * assume un rendu discret pour « inconnu » (données absentes). Elle est
 * activable par l'utilisateur via le commutateur de la légende, préférence
 * persistée en localStorage. « ancienne » (Material) reste disponible pour
 * comparaison locale via ?palettes=1. S'appliquent via applyPalette().
 */
export const DEFAULT_PALETTE_KEY = 'herbier';

export const PALETTES = {
    herbier: { label: 'Herbier (par défaut)', statuts: { en_cours: '#2d6a4f', a_venir: '#689f38', termine: '#8d6e63', inconnu: '#a8a29e' } },
    cvd: { label: 'Daltonien (Okabe-Ito)', statuts: { en_cours: '#009e73', a_venir: '#e69f00', termine: '#0072b2', inconnu: '#d0d0d0' } },
    ancienne: { label: 'Ancienne (avant refonte)', statuts: { en_cours: '#2e7d32', a_venir: '#ef6c00', termine: '#1565c0', inconnu: '#9e9e9e' } },
};

const PALETTE_CSS_VAR = { en_cours: '--ok', a_venir: '--debut', termine: '--fini', inconnu: '--inconnu' };

/**
 * Applique une palette : mute COLOR en place (tous les importeurs — carte,
 * popups, légende — voient le changement) et synchronise les variables CSS
 * de la légende. Clé inconnue = palette par défaut.
 */
export function applyPalette(key) {
    const p = PALETTES[key] || PALETTES[DEFAULT_PALETTE_KEY];
    Object.assign(COLOR, p.statuts);
    if (typeof document !== 'undefined') {
        for (const [statut, variable] of Object.entries(PALETTE_CSS_VAR)) {
            document.documentElement.style.setProperty(variable, p.statuts[statut]);
        }
    }
    return PALETTES[key] ? key : DEFAULT_PALETTE_KEY;
}

export const METRO = [[41.0, -5.6], [51.5, 10.0]];

export const STATUT_LABEL = { en_cours: 'En cours', a_venir: 'Va débuter', termine: 'Terminé', inconnu: 'Statut inconnu' };

export const VERDICT = {
    confirme_termine: { label: '✓ Vérifié : Terminé', color: '#2d6a4f' },
    confirme_en_cours: { label: '✓ Vérifié : En cours', color: '#2d6a4f' },
    toujours_a_venir: { label: '✓ Vérifié : Va débuter', color: '#b45309' },
    confirme_date: { label: '✓ Vérifié : Date confirmée', color: '#0d9488' },
    statut_inconnu: { label: '✓ Vérifié : statut inconnu', color: '#a8a29e' },
    introuvable: { label: '⚠ Vérifié : introuvable', color: '#7f1d1d' },
    douteux: { label: '⚠ Vérifié : incertain', color: '#7f1d1d' },
};

export const SRC_LABEL = {
    'data.gouv': 'Registre OFB',
    wayback: 'Archives 2022',
    'fondsvert-p113-2024': 'Fonds vert 2024',
    'fondsvert-p113-2025': 'Fonds vert 2025',
    contribution: 'Contribution',
};

export const SRC_FR = {
    'data.gouv': 'Registre OFB',
    wayback: 'Registre OFB (archives 2022)',
    'fondsvert-p113-2024': 'Fonds vert 2024',
    'fondsvert-p113-2025': 'Fonds vert 2025',
    contribution: 'Contribution',
};

export const srcLabel = (s) => SRC_LABEL[s] || s || '—';

/** Statut affiché : la vérification manuelle prime sur le statut source. */
export const dStatut = (p) => p.statut_affichage || p.statut;

/**
 * Priorité des statuts quand plusieurs ABC coexistent sur un même point :
 * à année égale, le statut le plus « vivant » décrit mieux la situation
 * actuelle du territoire qu'une édition passée terminée.
 */
const PRIORITE_STATUT = { en_cours: 3, a_venir: 2, inconnu: 1, termine: 0 };

/**
 * Compare deux propriétés de features d'un même point, du plus récent au
 * plus ancien : une commune qui refait un ABC (ex. Vitré 2010 puis 2026)
 * doit afficher la pastille de l'ABC en cours, pas celle de l'édition
 * passée. Les projets sans année de début sont considérés comme les plus
 * anciens ; à année égale, le statut le plus actif l'emporte.
 */
export function trierParRecence(a, b) {
    const ya = Number(a?.annee_debut);
    const yb = Number(b?.annee_debut);
    const ra = Number.isFinite(ya) ? ya : -Infinity;
    const rb = Number.isFinite(yb) ? yb : -Infinity;
    if (ra !== rb) return rb - ra;
    return (PRIORITE_STATUT[dStatut(b)] ?? 0) - (PRIORITE_STATUT[dStatut(a)] ?? 0);
}

/** Badge de source : « Archives 2022 » est un instantané figé (dépréciable). */
export function srcChip(p) {
    const l = esc(srcLabel(p.source));
    if (p.donnees_2022 || p.source === 'wayback') {
        return `<span class="multi-badge multi-src src-stale" title="Projet figé à l'instantané de 2022 — statut possiblement obsolète">${l}</span>`;
    }
    return `<span class="multi-badge multi-src">${l}</span>`;
}

/** Bouton de suppression admin pour un projet. */
export function delBtn(p, isAdmin) {
    if (!isAdmin) return '';
    return `<button type="button" class="btn-del" data-del-pid="${esc(p.projet_id)}" data-del-nom="${esc(p.nom || '')}" title="Supprimer ce projet (admin)"><i class="bi bi-trash" aria-hidden="true"></i></button>`;
}

export function fmtCount(n, s) {
    return n + ' ' + (n > 1 ? s : s.replace(/s$/, ''));
}

/** Une feature GeoJSON passe-t-elle les filtres actifs ? */
export function visible(f, s) {
    const p = f.properties;
    if (s.statut && dStatut(p) !== s.statut) return false;
    if (s.region && p.region !== s.region) return false;
    if (s.yearFrom || s.yearTo) {
        if (p.annee_debut == null) return false;
        const y = Number(p.annee_debut);
        if (s.yearFrom && y < Number(s.yearFrom)) return false;
        if (s.yearTo && y > Number(s.yearTo)) return false;
    }
    if (s.q) {
        const hay = `${p.nom || ''} ${p.commune || ''} ${p.structure_porteuse || ''} ${p.departement || ''}`.toLowerCase();
        if (!hay.includes(s.q)) return false;
    }
    return true;
}

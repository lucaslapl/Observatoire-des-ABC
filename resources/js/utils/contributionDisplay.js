/**
 * Affichage d'une contribution publique dans le panneau admin :
 * décodage du payload JSON et lignes « label / valeur ».
 */

export function parsePayload(p) {
    if (p && typeof p === 'object') return p;
    try {
        return JSON.parse(p || '{}');
    } catch {
        return {};
    }
}

export function payloadLines(payload) {
    const p = payload || {};
    const labels = { termine: 'Terminé', en_cours: 'En cours', va_debuter: 'Va débuter', inconnu: 'Statut inconnu' };
    const lines = [];
    if (p.structure_porteuse) lines.push({ label: 'Structure porteuse', value: p.structure_porteuse });
    if (p.statut_suggere) lines.push({ label: 'Statut suggéré', value: labels[p.statut_suggere] || p.statut_suggere });
    if (p.annee_debut_suggeree || p.annee_fin_suggeree) {
        const d = p.annee_fin_suggeree ? `${p.annee_debut_suggeree}–${p.annee_fin_suggeree}` : String(p.annee_debut_suggeree);
        lines.push({ label: 'Dates suggérées', value: d });
    }
    if (Array.isArray(p.communes) && p.communes.length > 0) {
        const communes = p.communes.map((c) => (c.nom ? `${c.nom} (${c.code})` : c.code)).join(', ');
        lines.push({ label: 'Communes', value: communes });
    }
    if (Array.isArray(p.codes) && p.codes.length > 0) {
        lines.push({ label: 'Communes à retirer', value: p.codes.join(', ') });
    }
    if (p.source) lines.push({ label: 'Source', value: p.source });
    if (p.note) lines.push({ label: 'Note', value: p.note });
    // Lien cliquable uniquement si l'URL est en http(s) : un schéma
    // javascript: stocké ne doit jamais devenir un href.
    if (p.lien) lines.push({ label: 'Lien', value: p.lien, link: /^https?:\/\//i.test(String(p.lien)) });
    if (p.texte) lines.push({ label: 'Texte', value: p.texte });
    return lines;
}

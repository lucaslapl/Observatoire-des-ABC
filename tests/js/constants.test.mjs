import { test } from 'node:test';
import assert from 'node:assert/strict';

import {
    visible, dStatut, fmtCount, srcChip, delBtn, srcLabel, trierParRecence, esc,
    COLOR, PALETTES, DEFAULT_PALETTE_KEY, applyPalette,
} from '../../resources/js/map/constants.js';

const feature = (props) => ({ properties: props, geometry: { coordinates: [2.35, 48.85] } });

test('visible : aucun filtre actif = tout passe', () => {
    assert.equal(visible(feature({ statut: 'en_cours' }), {}), true);
});

test('visible : filtre statut respecte statut_affichage', () => {
    const f = feature({ statut: 'inconnu', statut_affichage: 'en_cours' });
    assert.equal(visible(f, { statut: 'en_cours' }), true);
    assert.equal(visible(f, { statut: 'inconnu' }), false);
});

test('visible : période exclut les dates inconnues', () => {
    assert.equal(visible(feature({ annee_debut: null }), { yearFrom: '2020' }), false);
    assert.equal(visible(feature({ annee_debut: 2021 }), { yearFrom: '2020', yearTo: '2022' }), true);
    assert.equal(visible(feature({ annee_debut: 2023 }), { yearTo: '2022' }), false);
});

test('visible : recherche insensible à la casse sur plusieurs champs', () => {
    const f = feature({ nom: 'ABC Test', commune: 'Loxeville' });
    assert.equal(visible(f, { q: 'loxe' }), true);
    assert.equal(visible(f, { q: 'absent' }), false);
});

test('dStatut : statut_affichage prime', () => {
    assert.equal(dStatut({ statut: 'a', statut_affichage: 'b' }), 'b');
    assert.equal(dStatut({ statut: 'a' }), 'a');
});

test('fmtCount : pluriel seulement si n > 1', () => {
    assert.equal(fmtCount(1, 'points'), '1 point');
    assert.equal(fmtCount(3, 'points'), '3 points');
});

test('srcChip : badge figé pour wayback et donnees_2022', () => {
    assert.match(srcChip({ source: 'wayback' }), /src-stale/);
    assert.match(srcChip({ source: 'data.gouv', donnees_2022: true }), /src-stale/);
    assert.doesNotMatch(srcChip({ source: 'data.gouv' }), /src-stale/);
});

test('delBtn : seulement pour un admin', () => {
    assert.equal(delBtn({ projet_id: 'x', nom: 'Y' }, false), '');
    assert.match(delBtn({ projet_id: 'x', nom: 'Y' }, true), /data-del-pid="x"/);
    // guillemets neutralises dans l'attribut
    assert.match(delBtn({ projet_id: 'x', nom: 'A"B' }, true), /data-del-nom="A&quot;B"/);
});

test('srcLabel : libelles connus et inconnus', () => {
    assert.equal(srcLabel('data.gouv'), 'Registre OFB');
    assert.equal(srcLabel('nimporte'), 'nimporte');
    assert.equal(srcLabel(null), '—');
});

test('PALETTES : chaque palette couvre les 4 statuts en hex valide', () => {
    for (const [cle, p] of Object.entries(PALETTES)) {
        assert.deepEqual(Object.keys(p.statuts).sort(), ['a_venir', 'en_cours', 'inconnu', 'termine'], `palette ${cle}`);
        for (const hex of Object.values(p.statuts)) assert.match(hex, /^#[0-9a-f]{6}$/i);
    }
});

test('COLOR initial = palette par défaut (herbier)', () => {
    assert.deepEqual({ ...COLOR }, PALETTES[DEFAULT_PALETTE_KEY].statuts);
});

test('cvd : palette distincte de herbier sur les 4 statuts', () => {
    for (const s of ['en_cours', 'a_venir', 'termine', 'inconnu']) {
        assert.notEqual(PALETTES.cvd.statuts[s], PALETTES.herbier.statuts[s], s);
    }
});

test('applyPalette : mute COLOR en place, revient au défaut sur clé inconnue', () => {
    const referenceCOLOR = COLOR;
    assert.equal(applyPalette('ancienne'), 'ancienne');
    assert.equal(COLOR.termine, PALETTES.ancienne.statuts.termine);
    assert.equal(applyPalette('nimporte'), DEFAULT_PALETTE_KEY);
    assert.deepEqual({ ...COLOR }, PALETTES[DEFAULT_PALETTE_KEY].statuts);
    // COLOR mute en place : les importeurs gardent la même référence
    assert.equal(COLOR, referenceCOLOR);
    assert.equal(applyPalette(DEFAULT_PALETTE_KEY), DEFAULT_PALETTE_KEY);
});

test('trierParRecence : le plus récent d\'abord (cas Vitré 2010 vs 2026)', () => {
    const vitre2010 = { annee_debut: 2010, statut: 'termine' };
    const vitre2026 = { annee_debut: 2026, statut: 'a_venir' };
    assert.equal(trierParRecence(vitre2026, vitre2010) < 0, true);
    assert.equal(trierParRecence(vitre2010, vitre2026) > 0, true);
    assert.deepEqual([vitre2010, vitre2026].sort(trierParRecence), [vitre2026, vitre2010]);
});

test('trierParRecence : à année égale, le statut le plus actif l\'emporte', () => {
    const enCours = { annee_debut: 2026, statut: 'en_cours' };
    const termine = { annee_debut: 2026, statut: 'termine' };
    assert.equal(trierParRecence(enCours, termine) < 0, true);
    assert.equal(trierParRecence(termine, enCours) > 0, true);
});

test('trierParRecence : sans année de début = considéré le plus ancien', () => {
    const sansAnnee = { annee_debut: null, statut: 'en_cours' };
    const avecAnnee = { annee_debut: 2005, statut: 'termine' };
    assert.equal(trierParRecence(avecAnnee, sansAnnee) < 0, true);
});

// -----------------------------------------------------------------
// Sécurité : échappement HTML des gabarits injectés via innerHTML
// -----------------------------------------------------------------

test('esc : échappe & < > et guillemets doubles, null -> chaîne vide', () => {
    assert.equal(esc('<a href="x">&'), '&lt;a href=&quot;x&quot;&gt;&amp;');
    assert.equal(esc(null), '');
    assert.equal(esc(undefined), '');
    assert.equal(esc(42), '42');
});

test('srcChip : libellé de source échappé (XSS via source inconnue)', () => {
    const html = srcChip({ source: '<img src=x onerror=alert(1)>' });
    assert.doesNotMatch(html, /<img src=x/);
    assert.match(html, /&lt;img src=x onerror=alert\(1\)&gt;/);
});

test('delBtn : nom et pid échappés', () => {
    const html = delBtn({ projet_id: 'x"><img src=x>', nom: '<b>Y</b>' }, true);
    assert.doesNotMatch(html, /<img src=x>/);
    assert.doesNotMatch(html, /<b>Y<\/b>/);
    assert.match(html, /data-del-nom="&lt;b&gt;Y&lt;\/b&gt;"/);
});

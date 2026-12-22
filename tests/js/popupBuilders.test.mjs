import { test } from 'node:test';
import assert from 'node:assert/strict';

import {
    buildPopup, buildContribLink, buildMultiRow, buildMultiHeader, shortenUrl, noteHtml, titreHtml, anneeLabel, safeHttpUrl,
} from '../../resources/js/map/popupBuilders.js';

const base = {
    projet_id: 'abc-x',
    nom: 'ABC Test',
    commune: 'Loxeville',
    departement: '54',
    statut: 'en_cours',
    statut_affichage: null,
    categorie: 'En cours',
    structure_porteuse: 'Mairie',
    source: 'data.gouv',
    verifie: false,
    potentiellement_termine: false,
    potentiellement_en_cours: false,
    donnees_2022: false,
    estime_termine: false,
    anomalie: false,
};

test('buildPopup : ABC issu d\'une proposition — nom du contributeur dans la ligne source', () => {
    const html = buildPopup({ ...base, source: 'contribution', contributeur: 'Jean Dupont' }, false);
    assert.match(html, /Source : proposé par Jean Dupont/);
    assert.doesNotMatch(html, /Source : Contribution/);
});

test('buildPopup : contributeur anonyme et nom échappé', () => {
    assert.match(
        buildPopup({ ...base, source: 'contribution', contributeur: 'un contributeur anonyme' }, false),
        /Source : proposé par un contributeur anonyme/,
    );
    const html = buildPopup({ ...base, source: 'contribution', contributeur: '<b>Pirate</b>' }, false);
    assert.doesNotMatch(html, /<b>Pirate<\/b>/);
    assert.match(html, /proposé par &lt;b&gt;Pirate&lt;\/b&gt;/);
});

test('buildPopup : sans contributeur, libellé de source inchangé', () => {
    assert.match(buildPopup({ ...base, source: 'contribution' }, false), /Source : Contribution/);
});

test('buildPopup : contenu principal et lien de contribution', () => {
    const html = buildPopup(base, false);
    assert.match(html, /<b>ABC Test<\/b>/);
    assert.match(html, /Loxeville \(54\)/);
    assert.match(html, /Structure : Mairie/);
    assert.match(html, /data-sugg data-pid="abc-x"/);
    assert.doesNotMatch(html, /data-del-pid/);
});

test('titreHtml : titre lien vers la fiche quand le slug est connu, texte sinon', () => {
    assert.equal(titreHtml({ ...base, slug: 'abc-test' }), '<a class="pop-title" href="/abc/abc-test">ABC Test</a>');
    // Sans slug (ancien GeoJSON mis en cache) : texte simple, jamais de lien cassé.
    assert.equal(titreHtml(base), 'ABC Test');
    // Le nom est échappé, le slug aussi.
    assert.equal(
        titreHtml({ ...base, nom: 'ABC <Test> & "Ouest"', slug: 'abc-test' }),
        '<a class="pop-title" href="/abc/abc-test">ABC &lt;Test&gt; &amp; &quot;Ouest&quot;</a>'
    );
});

test('buildPopup : le titre est un lien vers la fiche projet quand le slug est présent', () => {
    const html = buildPopup({ ...base, slug: 'abc-test' }, false);
    assert.match(html, /<b><a class="pop-title" href="\/abc\/abc-test">ABC Test<\/a><\/b>/);
});

test('buildMultiRow : nom du projet en lien vers sa fiche quand le slug est présent', () => {
    const html = buildMultiRow({ ...base, slug: 'abc-test' }, false);
    assert.match(html, /multi-name"><a class="pop-title" href="\/abc\/abc-test">ABC Test<\/a>/);
});

test('buildPopup : bouton suppression uniquement pour un admin', () => {
    assert.match(buildPopup(base, true), /data-del-pid="abc-x"/);
    assert.doesNotMatch(buildPopup(base, false), /data-del-pid/);
});

test('buildPopup : verdict verifie avec note et lien', () => {
    const html = buildPopup({
        ...base,
        verif_etat: 'confirme_en_cours',
        verif_note: 'Vu sur le site',
        verif_lien: 'https://ex.fr',
    }, false);
    assert.match(html, /✓ Vérifié : En cours/);
    assert.match(html, /Vu sur le site/);
    assert.match(html, /href="https:\/\/ex.fr"/);
});

test('buildPopup : note et lien de vérification regroupés dans .pop-verifnote', () => {
    const html = buildPopup({
        ...base,
        verif_etat: 'confirme_termine',
        verif_note: 'Dates confirmées : 2026–2028 — Source : https://ex.fr/dates\n— Source (statut) : https://ex.fr/statut',
        verif_lien: 'https://ex.fr/lien',
    }, false);
    // Le bloc note + lien est regroupé sous le verdict pour rester lisible
    // quand plusieurs contributions (dates + statut) alimentent la note.
    assert.match(html, /<div class="pop-verifnote"><small>Dates confirmées[\s\S]*Lien source<\/a><\/small><\/div>/);
    // La note multi-ligne est rendue avec des sauts de ligne (les URL en liens cliquables).
    assert.match(html, /ex\.fr\/dates<\/a><br>— Source \(statut\)/);
});

test('buildPopup : « Lien source » masqué quand l’URL est déjà dans la note', () => {
    const avecNote = buildPopup({
        ...base,
        verif_etat: 'confirme_date',
        verif_note: 'Dates confirmées : 2026 — Source : https://ex.fr/dates',
        verif_lien: 'https://ex.fr/dates',
    }, false);
    assert.doesNotMatch(avecNote, /Lien source/);
    assert.match(avecNote, /ex\.fr\/dates<\/a>/);

    const sansNote = buildPopup({
        ...base,
        verif_etat: 'confirme_date',
        verif_lien: 'https://ex.fr/lien',
    }, false);
    assert.match(sansNote, /Lien source/);
    assert.match(sansNote, /href="https:\/\/ex.fr\/lien"/);
});

test('anneeLabel : plage, année seule, début inconnu, aucune année', () => {
    assert.equal(anneeLabel({ annee_debut: 2020, annee_fin: 2023 }), '2020–2023');
    assert.equal(anneeLabel({ annee_debut: 2020 }), '2020');
    // Redon : le registre OFB porte « 1 », passé à null → « inconnue ».
    assert.equal(anneeLabel({ annee_debut: null, annee_fin: 2023 }), 'inconnue (fin 2023)');
    assert.equal(anneeLabel({ annee_debut: null }), 'inconnue');
    assert.equal(anneeLabel({}), 'inconnue');
});

test('buildPopup : année de début inconnue affichée « inconnue » et non « — »', () => {
    const html = buildPopup({ ...base, annee_debut: null, annee_fin: 2023 }, false);
    assert.match(html, /Année : inconnue \(fin 2023\)/);
    assert.match(buildPopup({ ...base, annee_debut: null }, false), /Année : inconnue<br>/);
    assert.match(buildPopup({ ...base, annee_debut: 2020, annee_fin: 2023 }, false), /Année : 2020–2023<br>/);
});

test('buildPopup : alertes pour projets potentiellement termines / archives', () => {
    const html = buildPopup({ ...base, potentiellement_termine: true, annee_debut: 2020 }, false);
    assert.match(html, /Potentiellement terminé/);
    const html2022 = buildPopup({ ...base, donnees_2022: true }, false);
    assert.match(html2022, /archives 2022/);
});

test('buildContribLink : renvoie vers /verify ciblé sur le projet', () => {
    const html = buildContribLink('abc-42');
    assert.match(html, /data-suggest/);
    assert.match(html, /href="\/verify\?projet=abc-42"/);
    assert.match(html, /Signaler une correction/);
    // Plus de formulaire embarqué : la suggestion passe par /verify (compte requis).
    assert.doesNotMatch(html, /data-sform/);
    assert.doesNotMatch(html, /data-send/);
});

test('buildContribLink : pid échappé dans l\'URL', () => {
    assert.match(buildContribLink('a b&c'), /href="\/verify\?projet=a%20b%26c"/);
});

test('shortenUrl : domaine + debut de chemin, jamais l\'URL entiere', () => {
    const long = 'https://www.picardie-nature.org/etude-de-la-faune-sauvage/les-atlas-de-la-biodiversite/article/la-communaute-de-communes-du-val';
    const s = shortenUrl(long);
    assert.ok(s.startsWith('picardie-nature.org/'));
    assert.ok(s.length <= 48);
    assert.ok(s.endsWith('…'));
    assert.equal(shortenUrl('https://exemple.fr'), 'exemple.fr');
    const pasUrl = 'pas une url tres tres tres tres tres tres tres tres tres longue';
    const t = shortenUrl(pasUrl);
    assert.ok(t.length <= 48 && t.endsWith('…'));
});

test('noteHtml : texte echappe, URL en lien raccourci avec URL complete en title', () => {
    const url = 'https://exemple.org/article/la-communaute-de-communes-du-val';
    const note = `Dates confirmées : 2026 — Source : ${url}.`;
    const html = noteHtml(note);
    assert.match(html, new RegExp(`<a href="${url}"[^>]*title="${url}">exemple.org/[^<"…]*…</a>\\.`));
    const escaped = noteHtml('Note <b>html</b> & "quotes"');
    assert.match(escaped, /&lt;b&gt;html&lt;\/b&gt; &amp; &quot;quotes&quot;/);
    assert.equal(noteHtml('Première ligne\n— Seconde ligne'), 'Première ligne<br>— Seconde ligne');
});

test('buildPopup : note de verification avec URL longue rendue cliquable et raccourcie', () => {
    const url = 'https://www.picardie-nature.org/etude-de-la-faune-sauvage/les-atlas-de-la-biodiversite/article/la-communaute-de-communes-du-val';
    const html = buildPopup({
        ...base,
        verif_etat: 'confirme_date',
        verif_note: `Dates confirmées : 2026 — Source : ${url}`,
    }, false);
    assert.match(html, /✓ Vérifié : Date confirmée/);
    assert.match(html, new RegExp(`title="${url.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}"`));
    assert.ok(!html.includes(`>${url}<`), 'l\'URL entière ne doit pas être affichée en texte');
});

test('buildMultiRow : badge statut, verdict et source figee', () => {
    const html = buildMultiRow({ ...base, verif_etat: 'introuvable' }, false);
    assert.match(html, /multi-chip/);
    assert.match(html, /En cours/);
    assert.match(html, /Vérifié : introuvable/);
    assert.doesNotMatch(html, /multi-srcnote/);

    const stale = buildMultiRow({ ...base, source: 'wayback' }, false);
    assert.match(stale, /multi-srcnote/);
});

test('buildMultiHeader : compteur, communes et note admin', () => {
    assert.match(buildMultiHeader(3, 2, false), /3<\/span> ABC sur ce territoire/);
    assert.match(buildMultiHeader(3, 2, false), /2 communes/);
    assert.match(buildMultiHeader(3, 2, true), /multi-adminnote/);
    assert.doesNotMatch(buildMultiHeader(3, 0, false), /communes/);
});

// -----------------------------------------------------------------
// Sécurité : XSS stockée via les contributions (échappement HTML) et
// schémas d'URL dangereux (javascript:, data:…) dans les href.
// -----------------------------------------------------------------

test('buildPopup : structure_porteuse HTML échappée (XSS stockée)', () => {
    const html = buildPopup({ ...base, structure_porteuse: '<img src=x onerror=alert(1)>' }, false);
    assert.doesNotMatch(html, /<img src=x/);
    assert.match(html, /&lt;img src=x onerror=alert\(1\)&gt;/);
});

test('buildPopup : commune, departement et categorie échappés', () => {
    const html = buildPopup({
        ...base,
        commune: '<script>alert(1)</script>',
        departement: '54<img src=x>',
        categorie: '<b>gras</b>',
    }, false);
    assert.doesNotMatch(html, /<script>alert/);
    assert.doesNotMatch(html, /<img src=x>/);
    assert.doesNotMatch(html, /<b>gras<\/b>/);
    assert.match(html, /&lt;script&gt;alert\(1\)&lt;\/script&gt;/);
});

test('buildPopup : source inconnue échappée', () => {
    const html = buildPopup({ ...base, source: '<img src=x onerror=alert(1)>' }, false);
    assert.doesNotMatch(html, /<img src=x/);
});

test('buildPopup : verif_lien javascript: jamais dans un href', () => {
    const html = buildPopup({
        ...base,
        verif_etat: 'confirme_en_cours',
        verif_lien: 'javascript:alert(1)',
    }, false);
    assert.doesNotMatch(html, /href="javascript:/i);
    assert.match(html, /non cliquable/);
});

test('buildPopup : verif_lien data:, vbscript: et protocol-relatif refusés', () => {
    for (const lien of ['data:text/html;base64,PHNjcmlwdD4=', 'vbscript:msgbox(1)', '//evil.example/x']) {
        const html = buildPopup({ ...base, verif_etat: 'confirme_en_cours', verif_lien: lien }, false);
        assert.ok(!html.includes(`href="${lien}"`), `href interdit pour ${lien}`);
    }
});

test('buildPopup : années échappées dans les alertes', () => {
    const html = buildPopup({ ...base, potentiellement_termine: true, annee_debut: '<img src=x>' }, false);
    assert.doesNotMatch(html, /<img src=x>/);
});

test('buildContribLink : pid échappé dans data-pid', () => {
    const html = buildContribLink('"><img src=x onerror=alert(1)>');
    assert.doesNotMatch(html, /data-pid=""><img/);
    assert.match(html, /data-pid="&quot;&gt;&lt;img/);
});

test('buildMultiRow : statut et années échappés', () => {
    const html = buildMultiRow({ ...base, statut: '<img src=x>', statut_affichage: '<img src=x>', annee_debut: '2020<img>' }, false);
    assert.doesNotMatch(html, /<img src=x>/);
});

test('safeHttpUrl : http/https acceptés, autres schémas refusés', () => {
    assert.equal(safeHttpUrl('https://ex.fr/abc'), 'https://ex.fr/abc');
    assert.equal(safeHttpUrl('http://ex.fr'), 'http://ex.fr');
    assert.equal(safeHttpUrl('  https://ex.fr  '), 'https://ex.fr');
    assert.equal(safeHttpUrl('javascript:alert(1)'), null);
    assert.equal(safeHttpUrl('data:text/html,x'), null);
    assert.equal(safeHttpUrl('vbscript:msgbox'), null);
    assert.equal(safeHttpUrl('/chemin/relatif'), null);
    assert.equal(safeHttpUrl('//evil.example/x'), null);
    assert.equal(safeHttpUrl('pas une url'), null);
    assert.equal(safeHttpUrl(''), null);
    assert.equal(safeHttpUrl(null), null);
    assert.equal(safeHttpUrl(42), null);
});

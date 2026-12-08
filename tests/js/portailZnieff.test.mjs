import assert from 'node:assert/strict';
import { test } from 'node:test';

import {
    PORTAIL_ZNIEFF_URL,
    lienAirePortail,
    lienCommunePortail,
    lienNaturaPortail,
    lienZnieffPortail,
    slugCommune,
} from '../../resources/js/utils/portailZnieff.js';

test('lienZnieffPortail construit l’URL de la fiche à partir de l’id national', () => {
    assert.equal(lienZnieffPortail('030120047'), 'https://znieff.fr/znieff/030120047');
    assert.equal(lienZnieffPortail(240009732), 'https://znieff.fr/znieff/240009732');
});

test('lienZnieffPortail renvoie null sans id', () => {
    assert.equal(lienZnieffPortail(null), null);
    assert.equal(lienZnieffPortail(undefined), null);
    assert.equal(lienZnieffPortail(''), null);
});

test('lienNaturaPortail construit l’URL de la fiche à partir du sitecode', () => {
    assert.equal(lienNaturaPortail('FR5302015'), 'https://znieff.fr/natura/FR5302015');
    assert.equal(lienNaturaPortail(null), null);
    assert.equal(lienNaturaPortail(''), null);
});

test('lienAirePortail construit l’URL de la fiche à partir de l’id MNHN', () => {
    assert.equal(lienAirePortail('FR3600161'), 'https://znieff.fr/ap/FR3600161');
    assert.equal(lienAirePortail(undefined), null);
});

test('slugCommune équivaut à Str::slug côté portail', () => {
    assert.equal(slugCommune("L'Abergement-Clémenciat"), 'l-abergement-clemenciat');
    assert.equal(slugCommune('Abergement-le-Grand'), 'abergement-le-grand');
    assert.equal(slugCommune('Louviers'), 'louviers');
    assert.equal(slugCommune('Saint-Étienne-du-Bois'), 'saint-etienne-du-bois');
    assert.equal(slugCommune(''), 'commune');
});

test('lienCommunePortail construit l’URL de la fiche commune', () => {
    assert.equal(lienCommunePortail('Abergement-le-Grand'), 'https://znieff.fr/commune/abergement-le-grand');
    assert.equal(lienCommunePortail(null), null);
});

test('PORTAIL_ZNIEFF_URL est le domaine du portail', () => {
    assert.equal(PORTAIL_ZNIEFF_URL, 'https://znieff.fr');
});

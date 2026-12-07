import assert from 'node:assert/strict';
import { test } from 'node:test';

import { messageErreurApi } from '../../resources/js/utils/apiError.js';

const errAxios = (status, data = null, headers = {}) => ({
    response: { status, data, headers },
    message: `Request failed with status code ${status}`,
});

test('429 : message français avec le délai Retry-After', () => {
    const err = errAxios(429, { message: 'Too Many Requests.' }, { 'retry-after': '42' });
    assert.equal(messageErreurApi(err), 'Trop de requêtes envoyées d’un coup. Patientez 42 secondes avant de réessayer.');
});

test('429 : singulier pour 1 seconde, repli sans en-tête', () => {
    assert.equal(
        messageErreurApi(errAxios(429, null, { 'retry-after': '1' })),
        'Trop de requêtes envoyées d’un coup. Patientez 1 seconde avant de réessayer.',
    );
    assert.equal(
        messageErreurApi(errAxios(429, null)),
        'Trop de requêtes envoyées d’un coup. Patientez quelques instants avant de réessayer.',
    );
});

test('401/403/404/419/422 : messages français dédiés', () => {
    assert.equal(messageErreurApi(errAxios(401)), 'Erreur : connexion requise.');
    assert.equal(messageErreurApi(errAxios(403)), 'Erreur : action non autorisée.');
    assert.equal(messageErreurApi(errAxios(404)), 'Erreur : ressource introuvable.');
    assert.equal(messageErreurApi(errAxios(419)), 'Erreur : votre session a expiré, rechargez la page.');
    assert.equal(messageErreurApi(errAxios(422)), 'Erreur : le formulaire est invalide.');
});

test('5xx : message français générique', () => {
    assert.equal(
        messageErreurApi(errAxios(500)),
        'Erreur : une erreur est survenue de notre côté, réessayez dans un instant.',
    );
});

test('le message du serveur reste prioritaire quand il est présent', () => {
    assert.equal(messageErreurApi(errAxios(403, { error: 'Compte banni.' })), 'Erreur : Compte banni.');
    assert.equal(messageErreurApi(errAxios(422, { message: 'Le champ note est requis.' })), 'Erreur : Le champ note est requis.');
});

test('erreur réseau (pas de réponse) et statut inconnu', () => {
    assert.equal(
        messageErreurApi({ message: 'Network Error' }),
        'Erreur : impossible de joindre le serveur, vérifiez votre connexion.',
    );
    assert.equal(messageErreurApi(errAxios(418, { message: 'Je suis une théière.' })), 'Erreur : Je suis une théière.');
    assert.equal(messageErreurApi(errAxios(418)), 'Erreur : une erreur est survenue (code 418).');
    assert.equal(messageErreurApi(null), 'Erreur : impossible de joindre le serveur, vérifiez votre connexion.');
});

test('préfixe personnalisable', () => {
    assert.equal(messageErreurApi(errAxios(401), 'Envoi impossible'), 'Envoi impossible : connexion requise.');
});

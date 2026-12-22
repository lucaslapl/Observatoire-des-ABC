import { test } from 'node:test';
import assert from 'node:assert/strict';

// Le fuseau est fixé AVANT l'import du module testé : le bug M18 (jour
// décalé d'un jour) ne se révèle qu'hors fuseaux positifs — `new Date(
// 'YYYY-MM-DD')` lit minuit UTC, soit la veille au local en Guadeloupe.
process.env.TZ = 'America/Guadeloupe';

const { parseDateProp, formatDateProp } = await import('../../resources/js/utils/dates.js');

test('M18 — jour seul : le jour calendaire est préservé aux fuseaux négatifs', () => {
    const dt = parseDateProp('2026-07-09');
    assert.equal(dt.getFullYear(), 2026);
    assert.equal(dt.getMonth(), 6);
    // Minuit UTC donnerait le 8 en Guadeloupe (UTC-4) : l'ancrage à midi
    // local garantit le 9 quel que soit le fuseau.
    assert.equal(dt.getDate(), 9);
    assert.equal(formatDateProp('2026-07-09'), '9 juillet 2026');
});

test('M18 — jour seul : préservé aussi aux fuseaux très positifs (UTC+14)', () => {
    process.env.TZ = 'Pacific/Kiritimati';
    try {
        const dt = parseDateProp('2026-07-09');
        assert.equal(dt.getDate(), 9);
        assert.equal(formatDateProp('2026-07-09'), '9 juillet 2026');
    } finally {
        process.env.TZ = 'America/Guadeloupe';
    }
});

test('M18 — date-heure « YYYY-MM-DD HH:MM:SS » (LocalTime) lue en heure locale', () => {
    const dt = parseDateProp('2026-07-09 14:30:00');
    assert.equal(dt.getFullYear(), 2026);
    assert.equal(dt.getDate(), 9);
    assert.equal(dt.getHours(), 14);
    assert.equal(dt.getMinutes(), 30);
});

test('M18 — date ISO avec « T » lue nativement', () => {
    const dt = parseDateProp('2026-07-09T14:30:00');
    assert.equal(dt.getDate(), 9);
    assert.equal(dt.getHours(), 14);
});

test('M18 — entrées vides ou invalides : null / chaîne vide', () => {
    assert.equal(parseDateProp(null), null);
    assert.equal(parseDateProp(undefined), null);
    assert.equal(parseDateProp(''), null);
    assert.equal(parseDateProp('   '), null);
    assert.equal(parseDateProp('pas une date'), null);
    assert.equal(formatDateProp(null), '');
    assert.equal(formatDateProp(''), '');
    assert.equal(formatDateProp('pas une date'), '');
});

test('M18 — options de formatage personnalisées', () => {
    assert.equal(
        formatDateProp('2026-07-09', { day: '2-digit', month: '2-digit', year: 'numeric' }),
        '09/07/2026',
    );
    assert.equal(
        formatDateProp('2026-07-09', { day: 'numeric', month: 'short', year: 'numeric' }),
        '9 juil. 2026',
    );
});

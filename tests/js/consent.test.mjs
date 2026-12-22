import { test } from 'node:test';
import assert from 'node:assert/strict';

import { isSensitivePath } from '../../resources/js/utils/consent.js';

test('isSensitivePath : chemins portant un secret détectés', () => {
    assert.equal(isSensitivePath('/contributions/suivi/abc123token'), true);
    assert.equal(isSensitivePath('https://observatoire-abc.fr/contributions/suivi/xyz?foo=1'), true);
    assert.equal(isSensitivePath('/admin/mail/contributions/12/valider/3?expires=1&signature=abc'), true);
    assert.equal(isSensitivePath('/reset-password/jeton-secret'), true);
    assert.equal(isSensitivePath('/verify-email/1/hash'), true);
});

test('isSensitivePath : chemins ordinaires non sensibles', () => {
    assert.equal(isSensitivePath('/'), false);
    assert.equal(isSensitivePath('/contributions'), false);
    assert.equal(isSensitivePath('/abc/mon-projet'), false);
    assert.equal(isSensitivePath('/admin/contributions'), false);
    assert.equal(isSensitivePath(''), false);
    assert.equal(isSensitivePath(null), false);
});

import assert from 'node:assert/strict';
import test from 'node:test';
import { t } from '../../resources/js/lib/i18n.ts';
import { passkeyErrorMessage } from '../../resources/js/lib/passkeyError.ts';

await test('t reads the Portuguese copy', () => {
    assert.equal(t('nav.jobs'), 'Ofertas');
});

await test('t fills placeholders once and leaves unknown ones', () => {
    assert.equal(
        t('passkey.default_name', { browser: ':os', os: 'Windows' }),
        ':os em Windows',
    );
    assert.equal(t('passkey.added'), 'Adicionada :time');
});

await test('passkey errors are never shown in English', () => {
    assert.equal(passkeyErrorMessage(null), undefined);
    assert.equal(
        passkeyErrorMessage({
            name: 'UserCancelledError',
            message: 'The passkey operation was cancelled.',
        }),
        t('passkey.error_cancelled'),
    );
    assert.equal(
        passkeyErrorMessage({
            name: 'PasskeyError',
            message: 'Request failed with status 500',
        }),
        t('passkey.error'),
    );
});

await test('translated passkey errors from Laravel are kept', () => {
    const message = t('Unable to sign in with this account.');

    assert.equal(
        passkeyErrorMessage({ name: 'PasskeyError', message }),
        message,
    );
});

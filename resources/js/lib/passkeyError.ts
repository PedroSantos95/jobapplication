import { t } from './i18n.ts';

/**
 * The passkeys package reports its own and the browser's errors in English.
 * Laravel's messages arrive translated, as a plain `PasskeyError`, but so do
 * unexpected failures, so only known Laravel text is shown as it is.
 */
const serverMessages: string[] = [
    t('Unable to register passkey. Please try again.'),
    t('Unable to register this passkey.'),
    t('Unable to verify passkey. Please try again.'),
    t('Passkey not recognized. It may have been removed from your account.'),
    t(
        'This passkey can no longer be used. Please remove it from your account and register a new one.',
    ),
    t('Unable to sign in with this account.'),
    t('Invalid credential format.'),
    t('Passkey registration session expired. Please try again.'),
    t('Passkey verification session expired. Please try again.'),
];

export function passkeyErrorMessage(
    error: { name: string; message: string } | null,
): string | undefined {
    if (error === null) {
        return undefined;
    }

    switch (error.name) {
        case 'UserCancelledError':
            return t('passkey.error_cancelled');
        case 'PasskeyExistsError':
            return t('passkey.error_exists');
        case 'InvalidDomainError':
            return t('passkey.error_domain');
        case 'NotSupportedError':
            return t('passkey.error_unsupported');
        default:
            return serverMessages.includes(error.message)
                ? error.message
                : t('passkey.error');
    }
}

import manifest from '../package.json' with { type: 'json' };

/** Sent with every request, and shown beside the computer in the web app. */
export const helperVersion: string = manifest.version;

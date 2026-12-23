import manifest from '../package.json' with { type: 'json' };

/** The helper has no behaviour yet. Later issues build it from here. */
export const helperVersion: string = manifest.version;

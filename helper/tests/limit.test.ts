import assert from 'node:assert/strict';
import test from 'node:test';
import { timeToReset } from '../src/ai/limit.ts';

const minute = 60_000;
const hour = 60 * minute;
const day = 24 * hour;
const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;
/** In the time of this computer, as the AIs say it. */
const now = new Date(2027, 0, 15, 12, 30);

await test('a limit says when it resets', () => {
    for (const [text, wait] of [
        ["You've hit your session limit · resets 3pm", 2.5 * hour],
        [`You've hit your limit · resets 3:15pm (${zone})`, 2.75 * hour],
        // Already past today.
        [
            "You've hit your session limit · resets 12:10am",
            11 * hour + 40 * minute,
        ],
        ["You've hit your limit · resets 11am", 22.5 * hour],
        ["You've hit your weekly limit · resets Jan 17, 12:30pm", 2 * day],
        [
            'You’ve hit your usage limit. Upgrade to Pro or try again at 3:00 PM.',
            2.5 * hour,
        ],
        ['Try again at Jan 16th, 2027 12:30 PM.', day],
        [
            'Try again in 2 days 3 hours 5 minutes.',
            2 * day + 3 * hour + 5 * minute,
        ],
        ['Try again in 45 minutes.', 45 * minute],
        [`Claude AI usage limit reached|${now.getTime() / 1000 + 3600}`, hour],
    ] as const) {
        // One minute more, because the texts have no seconds.
        assert.equal(timeToReset(text, now), wait + minute, text);
    }

    assert.equal(
        timeToReset('resets Jan 2, 9am', new Date(2026, 11, 30, 9, 0)),
        3 * day + minute,
    );
});

await test('a limit without a certain time says nothing', () => {
    for (const text of [
        '',
        "You've hit your usage limit.",
        'Your workspace is out of credits.',
        'resets soon',
        'resets 15pm',
        'resets 3pm (Mars/Olympus)',
        'resets Foo 5, 3pm',
        // It has just reset, or the clocks differ.
        'resets 12:25pm',
        'Try again at Jan 16th, 2029 12:30 PM.',
        'usage limit reached|1600000000',
    ]) {
        assert.equal(timeToReset(text, now), null, text);
    }
});

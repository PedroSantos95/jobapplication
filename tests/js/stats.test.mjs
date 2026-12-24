import assert from 'node:assert/strict';
import test from 'node:test';
import {
    chartTicks,
    groupLabel,
    hasWeekLabel,
    medianText,
    outOf,
    percent,
    selectionText,
} from '../../resources/js/lib/stats.ts';

const week = (sent, replied = 0) => ({ start: '2027-01-04', sent, replied });

await test('a rate goes with the number behind it', () => {
    assert.equal(percent(3, 20), '15%');
    assert.equal(outOf(3, 20), '3 de 20');
    assert.equal(percent(1, 3), '33%');
    assert.equal(percent(0, 0), '0%');
});

await test('the median reads as words', () => {
    assert.equal(medianText(0), 'No mesmo dia');
    assert.equal(medianText(1), '1 dia');
    assert.equal(medianText(4.5), '4,5 dias');
});

await test('a list says which applications it has', () => {
    assert.equal(
        selectionText({ period: '30', measure: 'sent' }),
        'Últimos 30 dias',
    );
    assert.equal(
        selectionText({
            period: 'all',
            measure: 'replied',
            by: 'language',
            group: 'en',
            week: '2027-01-04',
        }),
        'Desde sempre · Idioma: Inglês · Semana de 04/01/2027',
    );
    assert.equal(groupLabel('fit', 'unknown'), 'Sem pontuação no envio');
    assert.equal(groupLabel('source', 'itjobs'), 'ITJobs');
    assert.equal(groupLabel('sent_via', 'email'), 'Email');
});

await test('the chart has whole numbers and room for the highest bar', () => {
    assert.deepEqual(chartTicks([week(0)]), [1, 0]);
    assert.deepEqual(chartTicks([week(2), week(1, 3)]), [3, 2, 1, 0]);
    assert.deepEqual(chartTicks([week(7)]), [8, 6, 4, 2, 0]);
    assert.deepEqual(chartTicks([week(23)]), [25, 20, 15, 10, 5, 0]);
    assert.equal(chartTicks([week(120)])[0], 150);
});

await test('few weeks all have a day, and of many the last has', () => {
    assert.equal(hasWeekLabel(0, 5), true);
    assert.equal(hasWeekLabel(13, 14), true);
    assert.equal(hasWeekLabel(12, 14), false);
});

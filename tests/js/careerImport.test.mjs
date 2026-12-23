import assert from 'node:assert/strict';
import test from 'node:test';
import {
    experienceName,
    groupProposals,
    inSection,
    problemLabels,
} from '../../resources/js/lib/careerImport.ts';

const proposal = (id, kind, more = {}) => ({
    id,
    kind,
    parent_id: null,
    parent_fact_id: null,
    data: {},
    problems: [],
    ...more,
});
const job = {
    id: 'fact',
    kind: 'experience',
    parent_id: null,
    confirmed: true,
    data: { role: 'Programadora', employer: 'Empresa Um' },
};

await test('achievements are listed with the experience they belong to', () => {
    const all = [
        proposal('a', 'experience'),
        proposal('b', 'achievement', { parent_id: 'a' }),
        proposal('c', 'achievement', { parent_fact_id: 'fact' }),
        proposal('d', 'skill'),
    ];
    const own = inSection(all, 'experience');

    assert.deepEqual(
        own.map(({ id }) => id),
        ['a', 'b', 'c'],
    );
    assert.deepEqual(
        groupProposals(own, [job]).map(({ parent, proposals }) => [
            parent?.id ?? null,
            proposals.map(({ id }) => id),
        ]),
        [
            ['fact', ['c']],
            [null, ['a']],
        ],
    );
    assert.deepEqual(groupProposals([], [job]), []);
});

await test('experiences and incomplete fields have readable names', () => {
    assert.equal(experienceName(job), 'Programadora · Empresa Um');
    assert.equal(
        problemLabels(
            proposal('a', 'experience', { problems: ['end', 'start'] }),
        ),
        'Início, Fim',
    );
});

import type { TaskAi } from './ai.ts';
import { factFields, factTitle } from './careerFacts.ts';
import type { CareerFact, CareerFactKind } from './careerFacts.ts';
import type { HelperTask } from './helperTasks.ts';

export type CareerImport = {
    id: number;
    /** Empty for pasted text and once the file is deleted. */
    file_name: string | null;
    /** Whether the proposals arrived. */
    read: boolean;
    created_at: string;
    task:
        | (Pick<HelperTask, 'id' | 'state' | 'error_code' | 'can_retry'> &
              TaskAi)
        | null;
};

export type Proposal = {
    id: string;
    kind: CareerFactKind;
    /** The proposed experience it belongs to, while that one is undecided. */
    parent_id: string | null;
    /** The experience of the profile it belongs to. */
    parent_fact_id: string | null;
    data: CareerFact['data'];
    quote: string | null;
    edited: boolean;
    /** The fact of the profile about the same thing. */
    current: CareerFact | null;
    /** Whether the profile already says exactly this. */
    same: boolean;
    /** Fields to complete or correct first. */
    problems: string[];
};

export type ProposalGroup = {
    /** The experience of the profile these achievements belong to. */
    parent: CareerFact | null;
    proposals: Proposal[];
};

/** The proposals of a section. Achievements come with the experiences. */
export function inSection(
    proposals: Proposal[],
    kind: CareerFactKind,
): Proposal[] {
    return proposals.filter(
        (proposal) =>
            proposal.kind === kind ||
            (kind === 'experience' && proposal.kind === 'achievement'),
    );
}

/**
 * What to list in a section: first the achievements of experiences that are
 * already in the profile, then the rest. Achievements still under a proposed
 * experience are left out, because they are shown inside it.
 */
export function groupProposals(
    proposals: Proposal[],
    facts: CareerFact[],
): ProposalGroup[] {
    const parents = facts.filter((fact) =>
        proposals.some((proposal) => proposal.parent_fact_id === fact.id),
    );

    return [
        ...parents.map((parent) => ({
            parent,
            proposals: proposals.filter(
                (proposal) => proposal.parent_fact_id === parent.id,
            ),
        })),
        {
            parent: null,
            proposals: proposals.filter(
                (proposal) =>
                    proposal.parent_id === null &&
                    proposal.parent_fact_id === null,
            ),
        },
    ].filter((group) => group.proposals.length > 0);
}

/** What to call an experience, for example `Programadora · Empresa`. */
export function experienceName(fact: Pick<CareerFact, 'data'>): string {
    return [factTitle(fact), String(fact.data.employer ?? '')]
        .filter((part) => part !== '')
        .join(' · ');
}

/** The names of the fields to complete, for example `Início, Fim`. */
export function problemLabels(
    proposal: Pick<Proposal, 'kind' | 'problems'>,
): string {
    return factFields[proposal.kind]
        .filter((field) => proposal.problems.includes(field.name))
        .map((field) => field.label)
        .join(', ');
}

/**
 * Pages that imitate the public job pages of LinkedIn. They were written by
 * hand, with invented jobs and people. When the real layout changes, change
 * these with `src/linkedin/jobs.ts`, without copying personal data.
 */

/** What the page of a job shows. The default has structured data. */
export type JobPage =
    | 'structured'
    | 'plain'
    | 'changed'
    | 'gone'
    | 'elsewhere'
    | 'captcha'
    | 'late';

export const recruiter = 'Rita Recrutadora';

const html = (title: string, body: string) =>
    `<!doctype html><html lang="pt"><meta charset="utf-8"><title>${title}</title><body style="font:16px system-ui;max-width:40rem;margin:2rem auto"><p>Página de teste que imita o LinkedIn.</p><main>${body}</main></body></html>`;

/** The title has words that would be a warning in a page of LinkedIn itself. */
export const titleOf = (id: string) => `Automation Tools Engineer ${id}`;

export function resultsPage(ids: string[], keywords: string): string {
    const cards = ids.map(
        (id) =>
            `<li><div class="base-card" data-entity-urn="urn:li:jobPosting:${id}"><a class="base-card__full-link" href="/jobs/view/automation-tools-engineer-at-exemplo-${id}?position=1&trackingId=x">${titleOf(id)}</a><h4>Exemplo Lda</h4><span class="job-search-card__location">Lisboa, Portugal</span> <time datetime="2027-01-10">há 5 dias</time></div></li>`,
    );

    return html(
        'Ofertas',
        `<h1><span class="results-context-header__job-count">${ids.length}</span> ofertas de ${keywords.replace(/[<&]/g, '')}</h1><ul class="jobs-search__results-list">${cards.join('')}</ul>`,
    );
}

/** It suggests other jobs, which nobody searched for. */
export const emptyPage = html(
    'Ofertas',
    '<h1>Não foi possível encontrar resultados para a sua pesquisa</h1><h2>Sugestões</h2><ul><li><div data-entity-urn="urn:li:jobPosting:999"><a href="/jobs/view/999">Outra</a></div></li></ul>',
);

export const changedPage = html(
    'Ofertas',
    '<h1>Novidades</h1><div class="x1a2">Automation Tools Engineer</div>',
);

export function jobPage(id: string, kind: 'structured' | 'plain'): string {
    const description = `<p>Procuramos alguém para a equipa ${id}.</p><ul><li>PHP</li><li>Vue</li></ul>`;
    const posting = {
        '@context': 'http://schema.org',
        '@type': 'JobPosting',
        title: titleOf(id),
        description: description.replace(/</g, '&lt;').replace(/>/g, '&gt;'),
        datePosted: '2027-01-12T09:30:00.000Z',
        validThrough: '2027-02-12T09:30:00.000Z',
        employmentType: 'FULL_TIME',
        hiringOrganization: {
            '@type': 'Organization',
            name: 'Exemplo Lda',
            sameAs: 'https://www.linkedin.com/company/exemplo',
            employee: { '@type': 'Person', name: recruiter },
        },
        jobLocation: {
            '@type': 'Place',
            address: {
                '@type': 'PostalAddress',
                addressCountry: 'PT',
                addressLocality: 'Lisboa',
                addressRegion: null,
                streetAddress: 'Rua de Exemplo, 1',
            },
            latitude: 38.7,
        },
        applicationContact: { '@type': 'Person', name: recruiter },
    };

    return html(
        titleOf(id),
        `${kind === 'structured' ? `<script type="application/ld+json">${JSON.stringify(posting)}</script>` : ''}
        <h1 class="top-card-layout__title topcard__title">${titleOf(id)}</h1>
        <a class="topcard__org-name-link" href="/company/exemplo">Exemplo Lda</a>
        <span class="topcard__flavor topcard__flavor--bullet">Lisboa, Portugal</span>
        <button data-tracking-control-name="public_jobs_apply-link-${kind === 'structured' ? 'onsite' : 'offsite_sign-up-modal'}">Candidatar-me</button>
        <div class="message-the-recruiter"><h3>${recruiter}</h3><a href="/in/rita-recrutadora">Perfil</a></div>
        <div class="show-more-less-html__markup">${description}</div>`,
    );
}

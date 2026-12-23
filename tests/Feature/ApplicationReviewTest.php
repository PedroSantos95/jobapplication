<?php

namespace Tests\Feature;

use App\Actions\ApplicationApprovals;
use App\Actions\TrackApplication;
use App\Enums\ApplicationState;
use App\Models\Application;
use App\Models\ApplicationApproval;
use App\Models\ApplicationDraft;
use App\Models\HelperTask;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\ApplicationTestCase;

class ApplicationReviewTest extends ApplicationTestCase
{
    public function test_an_edit_is_a_new_version_and_keeps_the_facts_behind_the_text(): void
    {
        $application = $this->written();
        $changes = $this->form();
        $changes['cv']['experiences'][0]['lines'] = "Reduzi o tempo de resposta em 60%\nGanhei um prémio";
        $changes['cv']['experiences'][0]['role'] = 'Developer';
        $changes['cv']['languages'][0]['name'] = '';
        array_pop($changes['cv']['experiences']);
        $changes['letter']['body'] .= "\n\nAté breve.";

        $this->save($application, $changes)->assertSessionHasNoErrors()->assertRedirect(route('applications.show', $application));

        [$new, $old] = $application->drafts()->get()->all();
        $this->assertSame([2, 1, 'claude'], [$new->version, $new->edited_from, $new->provider]);
        $this->assertSame([1, null], [$old->version, $old->edited_from]);
        $this->assertSame('Programadora', $old->content['cv']['experiences'][0]['role']);

        $cv = $new->content['cv'];
        $this->assertCount(1, $cv['experiences']);
        $this->assertSame([], $cv['languages']);
        // Not in the form, so they stay.
        $this->assertSame('2021-03', $cv['experiences'][0]['start']);
        $this->assertSame('https://example.com/ana', $cv['links'][0]['url']);
        $this->assertSame([
            ['text' => 'Reduzi o tempo de resposta em 60%', 'fact_ids' => [$this->ids['faster']]],
            ['text' => 'Ganhei um prémio', 'fact_ids' => []],
        ], $cv['experiences'][0]['lines']);
        $this->assertSame($old->content['letter']['paragraphs'][0], $new->content['letter']['paragraphs'][0]);
        $this->assertCount(3, $new->content['letter']['paragraphs']);

        // Reloading shows it, with what to check.
        $this->get(route('applications.show', $application))->assertInertia(fn (Assert $page) => $page
            ->where('draft.version', 2)
            ->where('versions.0.edited_from', 1)
            ->where('draft.checks.numbers.0.number', '60%')
            ->where('draft.checks.renamed', [['name' => 'Developer', 'original' => 'Programadora']])
            ->where('draft.checks.unsourced.0', ['part' => 'cv', 'text' => 'Ganhei um prémio'])
            ->has('draft.facts.'.$this->ids['faster']));
    }

    public function test_saving_without_changes_makes_no_version_and_keeps_the_approval(): void
    {
        $application = $this->written();
        $this->approve($application);

        $this->save($application, $this->form())->assertSessionHasNoErrors();

        $this->assertDatabaseCount('application_drafts', 1);
        $this->assertNotNull($this->approved($application));
    }

    public function test_an_edit_needs_the_texts_a_company_reads(): void
    {
        $application = $this->written();
        $changes = $this->form();
        $changes['cv']['contact']['email'] = 'isto não é um email';
        $changes['cv']['experiences'][0]['employer'] = ' ';
        $changes['letter']['body'] = '';
        $changes['email']['subject'] = str_repeat('a', 256);

        $this->save($application, $changes)->assertSessionHasErrors([
            'cv.contact.email', 'cv.experiences.0.employer', 'letter.body', 'email.subject',
        ]);
        $this->post(route('applications.edit', $application), [])->assertSessionHasErrors(['version', 'latest', 'cv', 'letter', 'email']);
        $this->assertDatabaseCount('application_drafts', 1);
    }

    public function test_an_entry_that_is_not_in_the_version_is_not_added(): void
    {
        $application = $this->written();
        $changes = $this->form();
        $changes['cv']['skills'][] = ['fact_id' => 'inventado', 'name' => 'Kubernetes'];

        $this->save($application, $changes)->assertSessionHasNoErrors();

        $this->assertDatabaseCount('application_drafts', 1);
    }

    public function test_the_second_of_two_tabs_cannot_save_over_the_first(): void
    {
        $application = $this->written();
        $first = $second = $this->form();
        $first['letter']['greeting'] = 'Bom dia,';
        $second['letter']['greeting'] = 'Boa tarde,';

        $this->save($application, $first)->assertSessionHasNoErrors();
        $this->save($application, $second)->assertSessionHasErrors([
            'version' => 'Há uma versão mais recente desta candidatura. Nada foi alterado.',
        ]);
        $this->approve($application, 1);

        $this->assertDatabaseCount('application_drafts', 2);
        $this->assertSame('Bom dia,', $application->drafts()->first()?->content['letter']['greeting']);
        $this->assertDatabaseCount('application_approvals', 0);
    }

    public function test_approving_records_the_version_the_person_and_the_time(): void
    {
        $application = $this->written();
        $this->assertNull($this->approved($application));

        $this->approve($application)->assertRedirect(route('applications.show', $application));
        $this->travel(5)->minutes();
        $this->approve($application);

        $approval = ApplicationApproval::query()->sole();
        $draft = ApplicationDraft::query()->sole();
        $this->assertSame([$this->user->id, $draft->id, $draft->contentHash()], [$approval->user_id, $approval->application_draft_id, $approval->content_hash]);
        $this->assertSame('2027-01-15 12:00:00', $approval->approved_at->toDateTimeString());
        $this->assertSame($draft->id, $this->approved($application)?->id);
        $this->get(route('applications.show', $application))->assertInertia(fn (Assert $page) => $page
            ->where('application.state', 'approved')
            ->where('approval.version', 1)
            ->where('approval.approved_by', $this->user->name)
            ->where('approval.approved_at', '2027-01-15T12:00:00.000000Z'));
    }

    public function test_any_later_change_removes_the_approval(): void
    {
        $application = $this->written();

        // An edit.
        $this->approve($application);
        $changes = $this->form();
        $changes['email']['subject'] = 'Outro assunto';
        $this->save($application, $changes);
        $this->assertNotApproved($application);

        // An older version again.
        $this->approve($application, 2);
        $this->assertNotNull($this->approved($application));
        $this->post(route('applications.restore', $application), ['version' => 1, 'latest' => 2]);
        $this->assertNotApproved($application);
        $this->assertSame([3, 1], [$application->drafts()->first()?->version, $application->drafts()->first()?->edited_from]);
        $this->assertSame('Candidatura: Programadora', $application->drafts()->first()?->content['email']['subject']);

        // A request to the AI, already before its answer.
        $this->approve($application, 3);
        $this->again($application);
        $this->assertNotApproved($application);

        // The person.
        $this->finish($this->answer('Outra.'))->assertOk();
        $this->approve($application, 4);
        $this->delete(route('applications.reopen', $application));
        $this->assertNotApproved($application);
    }

    public function test_an_answer_that_arrives_after_the_approval_removes_it(): void
    {
        $application = $this->ask();
        $old = $this->next();
        $this->callApi("tasks/{$old}/stop", ['attempt' => 1, 'state' => 'failed', 'error_code' => 'ai_timeout'])->assertOk();
        $this->again($application);
        $this->finish($this->answer())->assertOk();
        $this->approve($application);
        $this->assertNotNull($this->approved($application));

        // Repeated from the task page, so the application does not know.
        $this->post(route('helper-tasks.retry', $old));
        $this->finish($this->answer('Outra.'), attempt: 2)->assertOk();

        $this->assertNotApproved($application);
    }

    public function test_content_that_changed_without_a_new_version_is_not_approved(): void
    {
        $application = $this->written();
        $this->approve($application);

        $draft = ApplicationDraft::query()->sole();
        $content = $draft->content;
        $content['letter']['greeting'] = 'Alterado por fora,';
        $draft->update(['content' => $content]);

        $this->assertNull($this->approved($application));
        $this->get(route('applications.show', $application))->assertInertia(fn (Assert $page) => $page
            ->where('approval', null)
            ->where('application.state', 'in_review'));

        // Reading it again and approving it makes it good.
        $this->approve($application);
        $this->assertNotNull($this->approved($application));
        $this->assertDatabaseCount('application_approvals', 1);
    }

    public function test_it_cannot_be_approved_without_a_version_or_while_the_ai_writes(): void
    {
        $application = $this->ask();
        $this->approve($application);
        $this->finish($this->answer())->assertOk();
        $this->again($application);
        $this->approve($application);

        $this->assertDatabaseCount('application_approvals', 0);
    }

    public function test_after_it_was_sent_the_content_is_read_only(): void
    {
        $application = $this->written();
        $this->again($application);
        $running = $this->next();
        $this->callApi("tasks/{$running}/stop", ['attempt' => 1, 'state' => 'failed', 'error_code' => 'ai_timeout'])->assertOk();
        $this->approve($application);
        $application->refresh();
        app(TrackApplication::class)->change($application, ApplicationState::Sent, $application->lastChangeId());
        $changes = $this->form();
        $changes['email']['subject'] = 'Outro assunto';

        $this->save($application, $changes)->assertSessionHasErrors(['version' => 'A candidatura já foi enviada e não pode mudar.']);
        $this->post(route('applications.restore', $application), ['version' => 1, 'latest' => 1]);
        $this->delete(route('applications.reopen', $application));
        $this->again($application);
        // Not even an old request that is repeated.
        $this->post(route('helper-tasks.retry', $running));
        $this->finish($this->answer('Outra.'), attempt: 2)->assertUnprocessable();

        $this->assertDatabaseCount('application_drafts', 1);
        $this->assertDatabaseCount('helper_tasks', 2);
        $this->assertSame(ApplicationState::Sent, $application->refresh()->state);
        $this->assertNotNull($this->approved($application));
        $this->get(route('applications.show', $application))->assertInertia(fn (Assert $page) => $page->where('application.editable', false));
    }

    public function test_a_request_for_changes_starts_from_the_newest_version(): void
    {
        $application = $this->written();
        $first = $this->input();
        $this->assertArrayNotHasKey('request', $first);
        $this->assertStringNotContainsString('Another attempt', $first['instructions']);
        $this->assertStringNotContainsString('<!--', $first['instructions']);

        $changes = $this->form();
        $changes['letter']['body'] = 'Uma carta escrita à mão.';
        $this->save($application, $changes);
        $this->askFor($application, "  mais curto\n :language ");

        $input = $this->input();
        $this->assertSame('mais curto :language', $input['request']);
        $this->assertStringContainsString('«mais curto :language»', $input['instructions']);
        $this->assertSame('Uma carta escrita à mão.', $input['previous']['letter']);
        $this->assertStringContainsString("experiences: Programadora, Empresa Um\n- Reduzi o tempo de resposta em 40%", $input['previous']['cv']);
        foreach (['ana@example.com', '+351', 'Ana Exemplo'] as $private) {
            $this->assertStringNotContainsString($private, implode($input['previous']));
        }

        $this->finish($this->answer('Curto.'))->assertOk();
        $this->get(route('applications.show', $application))->assertInertia(fn (Assert $page) => $page
            ->where('versions.0.request', 'mais curto :language')
            ->where('versions.0.edited_from', null)
            ->where('versions.1.request', null));
    }

    public function test_a_request_is_short_and_an_empty_one_starts_over(): void
    {
        $application = $this->written();

        $this->askFor($application, str_repeat('a', 301))->assertSessionHasErrors('request');
        $this->assertDatabaseCount('helper_tasks', 1);

        $this->askFor($application, '   ')->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('previous', $this->input());
    }

    public function test_another_person_cannot_change_or_approve_it(): void
    {
        $application = $this->written();
        $changes = $this->form();
        $changes['email']['subject'] = 'Alheio';
        $this->approve($application);

        $this->actingAs($this->other);
        $this->save($application, $changes)->assertNotFound();
        $this->approve($application)->assertNotFound();
        $this->delete(route('applications.reopen', $application))->assertNotFound();
        $this->post(route('applications.restore', $application), ['version' => 1, 'latest' => 1])->assertNotFound();
        $this->askFor($application, 'mais curto')->assertNotFound();
        $this->assertNull($this->approved($application));
        $this->assertSame(0, ApplicationApproval::query()->count());

        $this->actingAs($this->user);
        $this->assertNotNull($this->approved($application));
        $this->assertDatabaseCount('application_drafts', 1);
    }

    private function written(): Application
    {
        $application = $this->ask();
        $this->finish($this->answer())->assertOk();

        return $application->refresh();
    }

    /**
     * The form as the page fills it in from `answer()`.
     *
     * @return array<string, array<string, mixed>>
     */
    private function form(): array
    {
        $message = ['greeting' => 'Exmos. Senhores,', 'closing' => 'Com os melhores cumprimentos,', 'signature' => 'Ana Exemplo'];

        return [
            'cv' => [
                'contact' => ['name' => 'Ana Exemplo', 'email' => 'ana@example.com', 'phone' => '+351 210 000 000', 'location' => 'Lisboa'],
                'summary' => 'Programadora de Laravel.',
                'experiences' => [
                    ['fact_id' => $this->ids['one'], 'role' => 'Programadora', 'employer' => 'Empresa Um', 'location' => '', 'lines' => 'Reduzi o tempo de resposta em 40%'],
                    ['fact_id' => $this->ids['two'], 'role' => 'Estagiária', 'employer' => 'Empresa Dois', 'location' => 'Porto', 'lines' => ''],
                ],
                'projects' => [],
                'education' => [['fact_id' => $this->ids['degree'], 'qualification' => 'Licenciatura em Informática', 'institution' => 'Universidade Exemplo', 'lines' => '']],
                'skills' => [['fact_id' => $this->ids['php'], 'name' => 'PHP']],
                'languages' => [['fact_id' => $this->ids['english'], 'name' => 'Inglês']],
                'certifications' => [],
            ],
            'letter' => ['body' => "Desde 2021 reduzi o tempo de resposta em 40%.\n\nGostava de conversar.", ...$message],
            'email' => ['subject' => 'Candidatura: Programadora', 'body' => 'Segue a candidatura.', ...$message],
        ];
    }

    /**
     * Save as someone who opened version 1 when it was the newest.
     *
     * @param  array<string, array<string, mixed>>  $changes
     */
    private function save(Application $application, array $changes): TestResponse
    {
        return $this->post(route('applications.edit', $application), ['version' => 1, 'latest' => 1, ...$changes]);
    }

    private function approve(Application $application, int $version = 1): TestResponse
    {
        return $this->post(route('applications.approve', $application), ['version' => $version]);
    }

    private function askFor(Application $application, string $request): TestResponse
    {
        return $this->post(route('applications.again', $application), ['language' => 'pt', 'request' => $request]);
    }

    private function approved(Application $application): ?ApplicationDraft
    {
        return app(ApplicationApprovals::class)->approvedDraft($application);
    }

    private function assertNotApproved(Application $application): void
    {
        $this->assertNull($this->approved($application));
        $this->assertDatabaseCount('application_approvals', 0);
        $this->assertSame(ApplicationState::InReview, $application->refresh()->state);
    }

    /**
     * What the last request gives to the helper.
     *
     * @return array<string, mixed>
     */
    private function input(): array
    {
        $task = HelperTask::query()->findOrFail(Application::query()->sole()->helper_task_id);

        return json_decode((string) json_encode($task->input), true);
    }
}

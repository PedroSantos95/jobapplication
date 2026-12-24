<?php

namespace Tests\Feature;

use App\Enums\ApplicationState;
use App\Enums\FormQuestionKind;
use App\Models\Application;
use App\Models\ApplicationEvent;
use App\Models\SavedAnswer;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\ApplicationTestCase;

class ApplicationKitTest extends ApplicationTestCase
{
    public function test_the_kit_has_everything_of_the_approved_version(): void
    {
        $application = $this->approved();
        SavedAnswer::remember('Tem carta de condução?', FormQuestionKind::Text, ['Sim, B.']);

        $this->get(route('applications.show', $application))->assertInertia(fn (Assert $page) => $page
            ->where('application.form_url', 'https://empresa.example/vaga'));
        $this->get(route('applications.kit', $application))->assertInertia(fn (Assert $page) => $page
            ->component('applications/Kit')
            ->where('application.form_url', 'https://empresa.example/vaga')
            ->where('opened', false)
            ->where('sent_via', 'website')
            ->where('version', 1)
            ->where('letter', fn (string $letter) => str_contains($letter, "Desde 2021 reduzi o tempo de resposta em 40%.\n\nGostava de conversar.")
                && str_ends_with($letter, "\nAna Exemplo"))
            ->where('facts.contact', ['name' => 'Ana Exemplo', 'email' => 'ana@example.com', 'phone' => '+351 210 000 000', 'location' => 'Lisboa'])
            ->where('facts.links', [['label' => 'Portefólio', 'url' => 'https://example.com/ana']])
            ->where('facts.preferences.salary_amount', 42000)
            ->where('facts.preferences.notice_period_days', null)
            ->has('answers', 1)
            ->where('answers.0.values', ['Sim, B.']));

        foreach (['cv', 'letter'] as $document) {
            $this->get(route('applications.file', [$application, 1, $document, 'download' => 1]))->assertOk()->assertDownload();
        }
    }

    public function test_opening_the_kit_or_the_form_never_changes_the_status(): void
    {
        $application = $this->approved();

        $this->get(route('applications.kit', [$application, 'opened' => 1]))->assertInertia(fn (Assert $page) => $page->where('opened', true));
        $this->assertSame(ApplicationState::Approved, $application->refresh()->state);

        // What the page sends for a yes.
        $this->post(route('applications.status', $application), [
            'state' => 'sent', 'seen' => $application->lastChangeId(), 'day' => '2027-01-15', 'sent_via' => 'website',
        ])->assertSessionHasNoErrors();

        $this->assertSame(ApplicationState::Sent, $application->refresh()->state);
        $this->assertSame('website', ApplicationEvent::query()->latest('id')->first()?->sent_via?->value);
        $this->get(route('applications.kit', [$application, 'opened' => 1]))->assertRedirect(route('applications.show', $application));
    }

    public function test_there_is_no_kit_without_an_approved_version(): void
    {
        $application = $this->approved();
        $this->delete(route('applications.reopen', $application));

        $this->get(route('applications.kit', $application))->assertRedirect(route('applications.show', $application));
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function unsafeLinks(): array
    {
        return ['none' => [null], 'a script' => ['javascript:alert(1)'], 'data' => ['data:text/html,oi'], 'a file' => ['file:///etc/passwd']];
    }

    #[DataProvider('unsafeLinks')]
    public function test_without_a_safe_link_the_person_adds_one(?string $link): void
    {
        $application = $this->approved();
        DB::table('applications')->update(['job_url' => $link]);

        $this->get(route('applications.show', $application))->assertInertia(fn (Assert $page) => $page->where('application.form_url', null));
        $this->get(route('applications.kit', [$application, 'opened' => 1]))->assertInertia(fn (Assert $page) => $page
            ->where('application.form_url', null)->where('opened', false));

        foreach (['', 'javascript:alert(1)', 'empresa.example', 'ftp://empresa.example/vaga'] as $bad) {
            $this->put(route('applications.kit-link', $application), ['url' => $bad])->assertSessionHasErrors('url');
        }
        $this->assertNull($application->refresh()->form_url);

        $this->put(route('applications.kit-link', $application), ['url' => 'https://empresa.example/candidatura'])
            ->assertRedirect(route('applications.kit', $application));
        $this->get(route('applications.kit', [$application, 'opened' => 1]))->assertInertia(fn (Assert $page) => $page
            ->where('application.form_url', 'https://empresa.example/candidatura')->where('opened', true));

        // The advert and the job stay as they were, and so does the approval.
        $this->assertSame($link, $application->refresh()->job_url);
        $this->assertSame('https://empresa.example/vaga', $this->job->refresh()->url);
        $this->assertSame(ApplicationState::Approved, $application->state);
    }

    public function test_the_link_of_a_sent_application_stays(): void
    {
        $application = $this->approved();
        $this->post(route('applications.status', $application), [
            'state' => 'sent', 'seen' => $application->lastChangeId(), 'day' => '2027-01-15', 'sent_via' => 'website',
        ]);

        $this->put(route('applications.kit-link', $application), ['url' => 'https://empresa.example/outra'])->assertSessionHasErrors('url');
        $this->assertNull($application->refresh()->form_url);
    }

    public function test_an_application_on_linkedin_is_recorded_as_such(): void
    {
        $application = $this->approved();
        $application->update(['form_url' => 'https://www.linkedin.com/jobs/view/1']);

        $this->get(route('applications.kit', $application))->assertInertia(fn (Assert $page) => $page->where('sent_via', 'linkedin'));
    }

    public function test_an_answer_is_written_changed_and_deleted_by_hand(): void
    {
        $this->from(route('settings.index'))->post(route('saved-answers.store'), ['question' => 'Porque nos escolheu?', 'values' => ['Pelo produto.']])
            ->assertSessionHasNoErrors()->assertRedirect(route('settings.index'));
        $answer = SavedAnswer::query()->sole();
        $this->assertSame([FormQuestionKind::Text, ['Pelo produto.']], [$answer->kind, $answer->values]);
        $this->assertStringNotContainsString('produto', (string) json_encode(DB::table('saved_answers')->get()));

        $this->put(route('saved-answers.update', $answer), ['question' => 'Porque nos escolheu', 'values' => ['Pela equipa.']])->assertSessionHasNoErrors();
        $this->assertSame(['Porque nos escolheu', ['Pela equipa.']], [$answer->refresh()->question, $answer->values]);

        // Another one to the same question would take its place in silence.
        $this->post(route('saved-answers.store'), ['question' => 'porque nos escolheu ?', 'values' => ['Outra.']])
            ->assertSessionHasErrors(['question' => 'Já tem uma resposta a esta pergunta. Edite a que existe.']);
        $this->post(route('saved-answers.store'), ['question' => 'Tem carta?', 'values' => ['Sim']])->assertSessionHasNoErrors();
        $this->put(route('saved-answers.update', $answer), ['question' => 'Tem carta', 'values' => ['Não']])->assertSessionHasErrors('question');
        $this->assertSame(['Pela equipa.'], $answer->refresh()->values);

        $this->delete(route('saved-answers.destroy', $answer));
        $this->assertSame(['Tem carta?'], SavedAnswer::query()->get()->pluck('question')->all());
    }

    public function test_an_answer_has_to_be_one_a_form_could_take(): void
    {
        foreach ([
            ['question' => '', 'values' => ['a']], ['question' => '?!', 'values' => ['a']], ['question' => str_repeat('a', 1001), 'values' => ['a']],
            ['question' => 'Tem?', 'values' => []], ['question' => 'Tem?', 'values' => ['']], ['question' => 'Tem?', 'values' => ['a', 'b']],
            ['question' => 'Tem?', 'values' => [str_repeat('a', 4001)]], ['question' => 'Tem?', 'values' => 'a'],
        ] as $bad) {
            $this->post(route('saved-answers.store'), $bad)->assertSessionHasErrors();
        }
        $this->assertDatabaseCount('saved_answers', 0);

        // One from a form keeps its kind.
        SavedAnswer::remember('Anos de PHP', FormQuestionKind::Number, ['5']);
        $answer = SavedAnswer::query()->sole();
        $this->put(route('saved-answers.update', $answer), ['question' => 'Anos de PHP', 'values' => ['cinco']])->assertSessionHasErrors('values.0');
        $this->put(route('saved-answers.update', $answer), ['question' => 'Anos de PHP', 'values' => ['6']])->assertSessionHasNoErrors();
        $this->assertSame([FormQuestionKind::Number, ['6']], [$answer->refresh()->kind, $answer->values]);

        SavedAnswer::remember('Linguagens', FormQuestionKind::Multiple, ['PHP']);
        $this->put(route('saved-answers.update', SavedAnswer::query()->latest('id')->first()), ['question' => 'Linguagens', 'values' => ['PHP', 'Vue']])
            ->assertSessionHasNoErrors();
    }

    public function test_nobody_reaches_the_kit_or_the_answers_of_another_person(): void
    {
        $application = $this->approved();
        SavedAnswer::remember('Tem carta?', FormQuestionKind::Text, ['Sim']);
        $answer = SavedAnswer::query()->sole();
        $this->actingAs($this->other);

        $this->get(route('applications.kit', $application->id))->assertNotFound();
        $this->put(route('applications.kit-link', $application->id), ['url' => 'https://empresa.example/x'])->assertNotFound();
        $this->put(route('saved-answers.update', $answer->id), ['question' => 'Tem carta?', 'values' => ['Não']])->assertNotFound();
        $this->delete(route('saved-answers.destroy', $answer->id))->assertNotFound();

        // The same question of two people are two answers.
        $this->post(route('saved-answers.store'), ['question' => 'Tem carta?', 'values' => ['Não']])->assertSessionHasNoErrors();

        $this->actingAs($this->user);
        $this->assertSame(['Sim'], $answer->refresh()->values);
        $this->assertNull($application->refresh()->form_url);
        $this->assertSame(1, SavedAnswer::query()->count());
    }

    private function approved(): Application
    {
        $application = $this->ask();
        $this->finish($this->answer())->assertOk();
        $this->post(route('applications.approve', $application), ['version' => 1]);
        $this->assertSame(ApplicationState::Approved, $application->refresh()->state);

        return $application;
    }
}

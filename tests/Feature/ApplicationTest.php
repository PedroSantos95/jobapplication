<?php

namespace Tests\Feature;

use App\Enums\ApplicationState;
use App\Enums\HelperTaskState;
use App\HelperTasks\HelperTaskQueue;
use App\Models\Application;
use App\Models\ApplicationDraft;
use App\Models\CareerFact;
use App\Models\CareerProfile;
use App\Models\Helper;
use App\Models\HelperTask;
use App\Support\CurrentUser;
use Closure;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\ApplicationTestCase;

class ApplicationTest extends ApplicationTestCase
{
    public function test_the_job_page_suggests_the_language_and_says_what_is_missing(): void
    {
        $this->get(route('jobs.show', $this->job))->assertInertia(fn (Assert $page) => $page
            ->where('applicationId', null)
            ->where('advertLanguage', 'pt')
            ->where('readiness', ['missing' => ['contact', 'summary', 'background', 'skills'], 'helper' => 'none']));

        $this->getReady();
        $this->get(route('jobs.show', $this->job))->assertInertia(fn (Assert $page) => $page
            ->where('readiness', ['missing' => [], 'helper' => 'ready']));

        $this->travel(3)->minutes();
        $this->get(route('jobs.show', $this->job))->assertInertia(fn (Assert $page) => $page->where('readiness.helper', 'away'));
    }

    public function test_nothing_is_created_without_a_profile_or_a_helper(): void
    {
        $this->link();
        $this->prepare()->assertRedirect(route('jobs.show', $this->job));

        $this->addProfile();
        Helper::query()->sole()->delete();
        $this->prepare()->assertRedirect(route('jobs.show', $this->job));

        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('helper_tasks', 0);
    }

    public function test_preparing_creates_one_application_with_its_own_copy_of_the_job(): void
    {
        $this->getReady();

        $this->prepare('en')->assertRedirect(route('applications.show', $application = Application::query()->sole()));
        $this->prepare('pt')->assertRedirect(route('applications.show', $application));

        $this->assertDatabaseCount('applications', 1);
        $this->assertDatabaseCount('helper_tasks', 1);
        $this->job->update(['title' => 'Outro', 'company' => 'Outra', 'url' => null, 'description' => 'Outra']);

        $application->refresh();
        $this->assertSame(
            ['Programadora', 'Empresa Nova', 'https://empresa.example/vaga', self::ADVERT, 'draft', 'en'],
            [$application->job_title, $application->job_company, $application->job_url, $application->job_description, $application->state->value, $application->language->value],
        );
        $this->get(route('jobs.show', $this->job))->assertInertia(fn (Assert $page) => $page
            ->where('applicationId', $application->id)
            ->where('readiness', ['missing' => [], 'helper' => 'ready']));
        $this->get(route('applications.index'))->assertInertia(fn (Assert $page) => $page
            ->has('applications', 1)
            ->where('applications.0.job_title', 'Programadora')
            ->where('applications.0.state', 'draft'));
    }

    public function test_only_portuguese_and_english_can_be_chosen(): void
    {
        $this->getReady();

        foreach (['fr', '', null] as $language) {
            $this->post(route('applications.store', $this->job), ['language' => $language])->assertSessionHasErrors('language');
        }

        $this->assertDatabaseCount('applications', 0);
    }

    public function test_the_ai_gets_confirmed_facts_and_the_advert_apart_from_the_instructions(): void
    {
        $this->getReady();
        CareerProfile::current()->facts()->create(['kind' => 'skill', 'data' => ['name' => 'Por confirmar'], 'position' => 9]);
        $this->prepare('en');

        $input = json_decode((string) json_encode(HelperTask::query()->sole()->input), true);

        $this->assertStringContainsString('in British English', $input['instructions']);
        $this->assertStringNotContainsString(':language', $input['instructions']);
        $this->assertStringNotContainsString('doutoramento', $input['instructions']);
        $this->assertSame(self::ADVERT, $input['job']['description']);
        $this->assertSame(['id' => $this->ids['contact'], 'location' => 'Lisboa'], $input['profile']['contact']);

        $profile = (string) json_encode($input['profile'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString($this->ids['faster'], $profile);
        foreach (['ana@example.com', '+351', 'Por confirmar', '42000', 'preferences'] as $private) {
            $this->assertStringNotContainsString($private, $profile);
        }
    }

    public function test_a_good_result_becomes_the_first_version(): void
    {
        $application = $this->ask();
        $this->finish($this->answer())->assertOk();

        $draft = ApplicationDraft::query()->sole();
        $cv = $draft->content['cv'];

        $this->assertSame([1, 'pt', 2, 'claude', 'claude-falso'], [$draft->version, $draft->language->value, $draft->prompt_version, $draft->provider, $draft->model]);
        $this->assertSame(ApplicationState::InReview, $application->refresh()->state);

        // Copied from the profile, in its order, whatever the AI sent.
        $this->assertSame('ana@example.com', $cv['contact']['email']);
        $this->assertSame(['Empresa Um', 'Empresa Dois'], array_column($cv['experiences'], 'employer'));
        $this->assertSame(['Programadora', '2021-03', null], [$cv['experiences'][0]['role'], $cv['experiences'][0]['start'], $cv['experiences'][0]['end']]);
        $this->assertSame('Licenciatura em Informática', $cv['education'][0]['qualification']);
        $this->assertSame('C1', $cv['languages'][0]['level']);
        $this->assertSame('https://example.com/ana', $cv['links'][0]['url']);

        $this->assertSame([['text' => 'Reduzi o tempo de resposta em 40%', 'fact_ids' => [$this->ids['faster']]]], $cv['experiences'][0]['lines']);
        $this->assertSame(['Exmos. Senhores,', 'Com os melhores cumprimentos,', 'Ana Exemplo'], [
            $draft->content['letter']['greeting'], $draft->content['letter']['closing'], $draft->content['letter']['signature'],
        ]);
        $this->assertSame(['Kubernetes'], $draft->content['missing_requirements']);

        // Every fact it could use is kept, also after it leaves the profile.
        CareerFact::query()->findOrFail($this->ids['faster'])->delete();
        $draft->refresh();
        $this->assertSame('achievement', $draft->facts[$this->ids['faster']]['kind']);
        $this->assertSame($this->ids['one'], $draft->facts[$this->ids['faster']]['parent_id']);
        $this->assertStringNotContainsString('doutoramento', (string) json_encode($draft->content));

        $this->get(route('applications.show', $application))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('applications/Show')
            ->where('task.state', 'succeeded')
            ->where('task.error_code', null)
            ->where('task.ai_provider', 'claude')
            ->has('versions', 1)
            ->where('draft.content.cv.contact.name', 'Ana Exemplo')
            ->where('draft.checks', ['numbers' => [], 'renamed' => [], 'unsourced' => [
                ['part' => 'letter', 'text' => 'Gostava de conversar.'],
                ['part' => 'email', 'text' => 'Segue a candidatura.'],
            ]]));
    }

    /**
     * @return array<string, array{Closure(array<string, mixed>, array<string, string>): array<string, mixed>}>
     */
    public static function refusedResults(): array
    {
        return [
            'unknown fact in the CV' => [function (array $result) {
                $result['cv']['summary'][0]['fact_ids'] = ['01hzzzzzzzzzzzzzzzzzzzzzzz'];

                return $result;
            }],
            'unknown fact in the letter' => [function (array $result) {
                $result['letter']['paragraphs'][0]['sentences'][0]['fact_ids'][] = 'inventado';

                return $result;
            }],
            'unknown fact in the email' => [function (array $result) {
                $result['email']['paragraphs'][0]['sentences'][0]['fact_ids'] = ['inventado'];

                return $result;
            }],
            'unknown skill' => [function (array $result) {
                $result['cv']['skills'][] = ['fact_id' => 'inventado', 'name' => 'Kubernetes'];

                return $result;
            }],
            'changed employer' => [function (array $result) {
                $result['cv']['experiences'][0]['employer'] = 'Google';

                return $result;
            }],
            'added qualification' => [function (array $result) {
                $result['cv']['education'][] = ['qualification' => 'Doutoramento', 'lines' => []];

                return $result;
            }],
            'result of another employer' => [function (array $result, array $ids) {
                $result['cv']['experiences'][0]['lines'] = [['text' => 'Reduzi o tempo', 'fact_ids' => [$ids['faster']]]];

                return $result;
            }],
            'line about no employer' => [function (array $result, array $ids) {
                $result['cv']['experiences'][0]['lines'] = [['text' => 'PHP', 'fact_ids' => [$ids['php']]]];

                return $result;
            }],
            'a skill shown as a job' => [function (array $result, array $ids) {
                $result['cv']['experiences'][] = ['fact_id' => $ids['php'], 'lines' => []];

                return $result;
            }],
            'the same job twice' => [function (array $result) {
                $result['cv']['experiences'][] = $result['cv']['experiences'][0];

                return $result;
            }],
            'CV line without facts' => [function (array $result) {
                $result['cv']['summary'][0]['fact_ids'] = [];

                return $result;
            }],
            'blank text' => [function (array $result) {
                $result['letter']['paragraphs'][0]['sentences'][0]['text'] = '  ';

                return $result;
            }],
        ];
    }

    /**
     * @param  Closure(array<string, mixed>, array<string, string>): array<string, mixed>  $change
     */
    #[DataProvider('refusedResults')]
    public function test_a_result_that_leaves_the_profile_is_refused(Closure $change): void
    {
        $application = $this->ask();

        $this->finish($change($this->answer(), $this->ids))->assertUnprocessable()->assertJsonPath('error_code', 'invalid_result');

        $this->assertDatabaseCount('application_drafts', 0);
        $this->assertSame(ApplicationState::Draft, $application->refresh()->state);
        $this->get(route('applications.show', $application))->assertInertia(fn (Assert $page) => $page
            ->where('task.state', 'failed')
            ->where('task.error_code', 'invalid_result')
            ->where('draft', null));
    }

    public function test_numbers_and_names_that_are_not_in_the_facts_are_flagged(): void
    {
        $application = $this->ask();
        $result = $this->answer();
        $result['cv']['experiences'][1]['lines'][0]['text'] = 'Reduzi o tempo de resposta em 60%';
        $result['cv']['skills'][0]['name'] = 'PHP 8';
        $result['letter']['paragraphs'][0]['sentences'][0]['text'] = 'Tenho dez anos de experiência, desde 2021.';
        $this->finish($result)->assertOk();

        $this->get(route('applications.show', $application))->assertInertia(fn (Assert $page) => $page
            ->where('draft.checks.numbers', [
                ['part' => 'cv', 'text' => 'Reduzi o tempo de resposta em 60%', 'number' => '60%', 'in_advert' => false],
                ['part' => 'letter', 'text' => 'Tenho dez anos de experiência, desde 2021.', 'number' => 'dez', 'in_advert' => true],
                ['part' => 'cv', 'text' => 'PHP 8', 'number' => '8', 'in_advert' => false],
            ])
            ->where('draft.checks.renamed', [['name' => 'PHP 8', 'original' => 'PHP']]));
    }

    public function test_generating_again_keeps_the_earlier_versions(): void
    {
        $application = $this->ask();
        $this->again($application, 'en');
        $this->assertDatabaseCount('helper_tasks', 1);

        $this->finish($this->answer())->assertOk();
        $this->again($application, 'en')->assertRedirect(route('applications.show', $application));
        $this->finish($this->answer('Backend developer.'))->assertOk();

        $this->assertSame([[1, 'pt'], [2, 'en']], ApplicationDraft::query()->orderBy('version')->get()
            ->map(fn (ApplicationDraft $draft) => [$draft->version, $draft->language->value])->all());

        $text = 'draft.content.cv.summary.0.text';
        $this->get(route('applications.show', $application))->assertInertia(fn (Assert $page) => $page
            ->where('versions.0.version', 2)->where($text, 'Backend developer.')->where('draft.content.letter.greeting', 'Dear Hiring Team,'));
        $this->get(route('applications.show', [$application, 'version' => 1]))->assertInertia(fn (Assert $page) => $page
            ->where('draft.version', 1)->where($text, 'Programadora de Laravel.'));
        $this->get(route('applications.show', [$application, 'version' => 3]))->assertNotFound();
    }

    public function test_asking_again_replaces_a_request_that_stopped(): void
    {
        $application = $this->ask();
        $waiting = $this->next();
        $this->callApi("tasks/{$waiting}/stop", ['attempt' => 1, 'state' => 'waiting_for_user', 'error_code' => 'ai_signed_out'])->assertOk();

        $this->again($application);

        $this->assertSame(HelperTaskState::Cancelled, HelperTask::query()->findOrFail($waiting)->state);
        $this->assertNotSame($waiting, $application->refresh()->helper_task_id);
        $this->finish($this->answer())->assertOk();
        $this->assertDatabaseCount('application_drafts', 1);
    }

    public function test_an_old_request_repeated_from_the_task_page_still_counts(): void
    {
        $application = $this->ask();
        $old = $this->next();
        $this->callApi("tasks/{$old}/stop", ['attempt' => 1, 'state' => 'failed', 'error_code' => 'ai_timeout'])->assertOk();
        $this->again($application);
        $this->finish($this->answer())->assertOk();

        app(HelperTaskQueue::class)->retry(HelperTask::query()->findOrFail($old));
        $this->finish($this->answer(), attempt: 2)->assertOk();

        $this->assertSame([2, 1], $application->drafts()->pluck('version')->all());
    }

    public function test_the_same_result_twice_makes_one_version(): void
    {
        $this->ask();
        $task = $this->next();

        foreach ([1, 2] as $_) {
            $this->callApi("tasks/{$task}/result", ['attempt' => 1, 'result' => $this->answer()])->assertOk();
        }

        $this->assertDatabaseCount('application_drafts', 1);
    }

    public function test_asking_again_needs_a_ready_profile(): void
    {
        $application = $this->ask();
        $this->finish($this->answer())->assertOk();
        CareerFact::query()->findOrFail($this->ids['summary'])->delete();

        $this->again($application)->assertRedirect(route('applications.show', $application));

        $this->assertDatabaseCount('helper_tasks', 1);
    }

    public function test_the_applications_of_another_person_do_not_exist(): void
    {
        $application = $this->ask();
        $this->finish($this->answer())->assertOk();

        $this->actingAs($this->other);
        $this->get(route('applications.show', $application))->assertNotFound();
        $this->again($application)->assertNotFound();
        $this->prepare()->assertNotFound();
        $this->get(route('applications.index'))->assertInertia(fn (Assert $page) => $page->where('applications', []));
        $this->assertSame(0, ApplicationDraft::query()->count());

        $this->assertDatabaseCount('applications', 1);
        $this->assertDatabaseCount('helper_tasks', 1);
    }

    public function test_a_result_cannot_use_the_facts_of_another_person(): void
    {
        $foreign = app(CurrentUser::class)->run($this->other, fn () => CareerProfile::current()->facts()
            ->create(['kind' => 'skill', 'data' => ['name' => 'Alheia'], 'position' => 1, 'confirmed_at' => now()])->id);
        $this->ask();
        $result = $this->answer();
        $result['cv']['skills'][] = ['fact_id' => $foreign, 'name' => 'Alheia'];

        $this->finish($result)->assertUnprocessable();
    }
}

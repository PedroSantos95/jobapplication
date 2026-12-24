<?php

namespace Tests\Feature;

use App\Enums\CareerFactKind;
use App\Models\CareerFact;
use App\Models\CareerProfile;
use App\Models\User;
use App\Support\CurrentUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CareerProfileTest extends TestCase
{
    use RefreshDatabase;

    private const array JOB = ['role' => 'Programadora', 'role_en' => 'Software Developer', 'employer' => 'Empresa Exemplo', 'location' => 'Porto', 'start' => '2021-03', 'end' => '2023-08'];

    private User $user;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-15 12:00:00');
        [$this->user, $this->other] = $this->createTwoUsers();
        $this->actingAs($this->user);
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function facts(): array
    {
        return [
            'contact' => ['contact', ['name' => 'Ana Exemplo', 'email' => 'ana@example.com', 'phone' => '+351 210 000 000', 'location' => 'Lisboa']],
            'summary' => ['summary', ['text' => 'Programadora com experiência em Laravel.']],
            'experience' => ['experience', self::JOB],
            'education' => ['education', ['qualification' => 'Licenciatura', 'qualification_en' => null, 'institution' => 'Universidade Exemplo', 'start' => '2017-09', 'end' => '2020-07', 'description' => null]],
            'skill' => ['skill', ['name' => 'PHP']],
            'language' => ['language', ['name' => 'Inglês', 'level' => 'C1']],
            'certification' => ['certification', ['name' => 'Certificado Exemplo', 'name_en' => 'Example Certificate', 'issuer' => 'Entidade', 'issued' => '2025-01', 'expires' => '2028-01', 'url' => 'https://example.com/c']],
            'project' => ['project', ['name' => 'Projeto', 'description' => 'Uma descrição', 'start' => '2024-01', 'end' => null, 'url' => 'https://example.com/p']],
            'link' => ['link', ['label' => 'Portefólio', 'url' => 'https://example.com']],
            'preferences' => ['preferences', ['roles' => ['Programadora'], 'locations' => ['Porto', 'Lisboa'], 'excluded_locations' => ['Faro'], 'work_arrangement' => 'remote', 'salary_amount' => 42000, 'salary_period' => 'year', 'notice_period_days' => 30, 'right_to_work_eu' => true]],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('facts')]
    public function test_each_kind_can_be_added_edited_and_removed(string $kind, array $data): void
    {
        $fact = $this->add($kind, $data);

        $this->assertSame($data, $fact->data);
        $this->assertNotNull($fact->confirmed_at);
        $this->get(route('career-profile.show'))->assertInertia(fn (Assert $page) => $page
            ->component('career-profile/Show')
            ->has('facts', 1)
            ->where('facts.0.id', $fact->id)
            ->where('facts.0.confirmed', true)
            ->where('facts.0.data', $data));

        $field = array_key_first($data);
        $changed = [...$data, $field => is_array($data[$field]) ? ['Outra'] : 'Outro texto'];
        $this->put(route('career-facts.update', $fact), $changed)->assertSessionHasNoErrors();

        $this->assertSame($changed, CareerFact::query()->sole()->data);
        $this->assertSame($fact->id, CareerFact::query()->sole()->id);

        $this->delete(route('career-facts.destroy', $fact))->assertRedirect(route('career-profile.show'));
        $this->assertModelMissing($fact);
    }

    public function test_preferences_are_all_optional(): void
    {
        $data = $this->add('preferences', [])->data;

        $this->assertCount(8, $data);
        $this->assertSame([], array_filter($data, fn ($value) => $value !== null));
    }

    public function test_adding_a_second_contact_changes_the_first(): void
    {
        $first = $this->add('contact', ['name' => 'Ana', 'email' => 'ana@example.com']);
        $this->post(route('career-facts.store'), ['kind' => 'contact', 'name' => 'Ana Exemplo', 'email' => 'ana@example.com']);

        $this->assertSame($first->id, CareerFact::query()->sole()->id);
        $this->assertSame('Ana Exemplo', CareerFact::query()->sole()->data['name']);
    }

    /**
     * @return array<string, array{string, array<string, mixed>, string, string}>
     */
    public static function refused(): array
    {
        $order = 'O fim não pode ser anterior ao início.';
        $future = 'Esta data não pode ser no futuro.';
        $month = 'Indique o mês e um ano válido.';

        return [
            'end before start' => ['experience', [...self::JOB, 'end' => '2021-02'], 'end', $order],
            'education end before start' => ['education', ['qualification' => 'A', 'institution' => 'B', 'start' => '2020-01', 'end' => '2019-12'], 'end', $order],
            'project end before start' => ['project', ['name' => 'A', 'start' => '2020-01', 'end' => '2019-12'], 'end', $order],
            'expires before issued' => ['certification', ['name' => 'A', 'issued' => '2025-02', 'expires' => '2025-01'], 'expires', 'A validade não pode terminar antes da emissão.'],
            'start in the future' => ['experience', [...self::JOB, 'start' => '2027-02', 'end' => null], 'start', $future],
            'month that does not exist' => ['experience', [...self::JOB, 'start' => '2021-13'], 'start', $month],
            'year without month' => ['experience', [...self::JOB, 'end' => '2023-'], 'end', $month],
            'date as a list' => ['experience', [...self::JOB, 'start' => ['2021-01']], 'start', $month],
            'missing start' => ['experience', [...self::JOB, 'start' => null], 'start', 'O campo início é obrigatório.'],
            'missing employer' => ['experience', [...self::JOB, 'employer' => ' '], 'employer', 'O campo entidade empregadora é obrigatório.'],
            'long English name' => ['experience', [...self::JOB, 'role_en' => str_repeat('a', 256)], 'role_en', 'O campo função em inglês não pode ter mais de 255 caracteres.'],
            'script link' => ['link', ['label' => 'A', 'url' => 'javascript:alert(1)'], 'url', 'O campo endereço tem de ser um URL válido.'],
            'salary without period' => ['preferences', ['salary_amount' => 1000], 'salary_period', 'Indique se o salário é por ano ou por mês.'],
            'unknown kind' => ['photo', [], 'kind', 'O valor escolhido para tipo não é válido.'],
            'achievement without experience' => ['achievement', ['text' => 'A'], 'parent_id', 'O campo experiência é obrigatório.'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('refused')]
    public function test_invalid_facts_are_refused_with_a_clear_message(string $kind, array $data, string $field, string $message): void
    {
        $this->post(route('career-facts.store'), ['kind' => $kind, ...$data])
            ->assertSessionHasErrors([$field => $message]);

        $this->assertDatabaseEmpty('career_facts');
    }

    public function test_an_edit_with_impossible_dates_changes_nothing(): void
    {
        $job = $this->add('experience', self::JOB);

        $this->put(route('career-facts.update', $job), [...self::JOB, 'end' => '2020-01'])->assertSessionHasErrors('end');

        $this->assertSame(self::JOB, $job->refresh()->data);
    }

    public function test_a_job_may_start_and_end_in_the_current_lisbon_month(): void
    {
        // Lisbon is one hour ahead of UTC in summer.
        $this->travelTo('2027-07-31 23:30:00');

        $this->add('experience', [...self::JOB, 'start' => '2027-08', 'end' => '2027-08']);
    }

    public function test_achievements_are_ordered_inside_their_own_experience(): void
    {
        $first = $this->add('experience', self::JOB);
        $second = $this->add('experience', [...self::JOB, 'end' => null]);
        $a = $this->add('achievement', ['text' => 'A'], $first);
        $other = $this->add('achievement', ['text' => 'X'], $second);
        $b = $this->add('achievement', ['text' => 'B'], $first);
        $c = $this->add('achievement', ['text' => 'C'], $first);

        $this->move($c, 'up');
        $this->move($a, 'up');
        $this->assertSame([$a->id, $c->id, $b->id], $a->siblings()->pluck('id')->all());

        $this->move($a, 'down');
        $this->move($b, 'down');
        $this->assertSame([$c->id, $a->id, $b->id], $a->siblings()->pluck('id')->all());
        $this->assertSame([$other->id], $other->siblings()->pluck('id')->all());

        $this->move($second, 'up');
        $this->assertSame([$second->id, $first->id], $first->siblings()->pluck('id')->all());

        $this->patch(route('career-facts.move', $a), ['direction' => 'sideways'])->assertSessionHasErrors('direction');
    }

    public function test_removing_an_experience_removes_its_achievements(): void
    {
        $job = $this->add('experience', self::JOB);
        $this->add('achievement', ['text' => 'A'], $job);

        $this->delete(route('career-facts.destroy', $job));

        $this->assertDatabaseEmpty('career_facts');
    }

    public function test_ai_data_holds_the_confirmed_facts_with_their_ids(): void
    {
        $job = $this->add('experience', self::JOB);
        $kept = $this->add('achievement', ['text' => 'Confirmado'], $job);
        $draft = $this->add('achievement', ['text' => 'Por confirmar'], $job);
        $hidden = $this->add('experience', [...self::JOB, 'employer' => 'Por confirmar']);
        $this->add('achievement', ['text' => 'De um emprego por confirmar'], $hidden);
        $skill = $this->add('skill', ['name' => 'PHP']);
        $draft->update(['confirmed_at' => null]);
        $hidden->update(['confirmed_at' => null]);

        $data = CareerProfile::current()->confirmedData();

        $this->assertSame([[
            'id' => $job->id,
            ...self::JOB,
            'achievements' => [['id' => $kept->id, 'text' => 'Confirmado']],
        ]], $data['experiences']);
        $this->assertSame([['id' => $skill->id, 'name' => 'PHP']], $data['skills']);
        $this->assertNull($data['contact']);
        $this->assertStringNotContainsStringIgnoringCase('por confirmar', (string) json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    public function test_a_job_without_a_person_reads_only_the_named_user_profile(): void
    {
        $this->add('skill', ['name' => 'PHP']);
        auth()->logout();

        $skills = fn (User $user) => app(CurrentUser::class)->run($user, fn () => CareerProfile::current()->confirmedData()['skills']);

        $this->assertCount(1, $skills($this->user));
        $this->assertSame([], $skills($this->other));
    }

    public function test_confirming_and_editing_both_confirm_a_fact(): void
    {
        $skill = $this->add('skill', ['name' => 'PHP']);

        $skill->update(['confirmed_at' => null]);
        $this->get(route('career-profile.show'))->assertInertia(fn (Assert $page) => $page->where('facts.0.confirmed', false));
        $this->patch(route('career-facts.confirm', $skill))->assertRedirect();
        $this->assertNotNull($skill->refresh()->confirmed_at);

        $skill->update(['confirmed_at' => null]);
        $this->put(route('career-facts.update', $skill), ['name' => 'PHP 8']);
        $this->assertNotNull($skill->refresh()->confirmed_at);
    }

    public function test_the_page_shows_what_is_missing(): void
    {
        $this->assertMissing(['contact', 'summary', 'background', 'skills']);

        $this->add('contact', ['name' => 'Ana', 'email' => 'ana@example.com']);
        $this->add('summary', ['text' => 'Resumo']);
        $skill = $this->add('skill', ['name' => 'PHP']);
        $this->assertMissing(['background']);

        $job = $this->add('experience', self::JOB);
        $this->assertMissing(['achievements']);

        $this->add('achievement', ['text' => 'A'], $job);
        $this->assertMissing([]);

        $skill->update(['confirmed_at' => null]);
        $this->assertMissing(['skills']);
    }

    public function test_another_user_cannot_read_or_change_the_profile(): void
    {
        $job = $this->add('experience', self::JOB);
        $before = $job->refresh()->getAttributes();

        $this->actingAs($this->other);

        $this->get(route('career-profile.show'))->assertInertia(fn (Assert $page) => $page->has('facts', 0));
        $this->put(route('career-facts.update', $job), [...self::JOB, 'role' => 'Outra'])->assertNotFound();
        $this->patch(route('career-facts.confirm', $job))->assertNotFound();
        $this->patch(route('career-facts.move', $job), ['direction' => 'up'])->assertNotFound();
        $this->delete(route('career-facts.destroy', $job))->assertNotFound();
        $this->post(route('career-facts.store'), ['kind' => 'achievement', 'parent_id' => $job->id, 'text' => 'Intruso'])
            ->assertSessionHasErrors('parent_id');

        $this->actingAs($this->user);
        $this->assertSame($before, CareerFact::query()->sole()->getAttributes());
    }

    public function test_guests_cannot_change_a_profile(): void
    {
        $skill = $this->add('skill', ['name' => 'PHP']);
        auth()->logout();

        $this->post(route('career-facts.store'), ['kind' => 'skill', 'name' => 'A'])->assertRedirect(route('login'));
        $this->delete(route('career-facts.destroy', $skill))->assertRedirect(route('login'));

        $this->assertDatabaseCount('career_facts', 1);
    }

    public function test_deleting_the_account_deletes_the_profile(): void
    {
        $this->add('skill', ['name' => 'PHP']);

        $this->deleteAccount($this->user);

        $this->assertDatabaseEmpty('career_profiles');
        $this->assertDatabaseEmpty('career_facts');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function add(string $kind, array $data, ?CareerFact $parent = null): CareerFact
    {
        $this->post(route('career-facts.store'), [
            'kind' => $kind,
            ...$data,
            ...($parent ? ['parent_id' => $parent->id] : []),
        ])->assertSessionHasNoErrors()->assertRedirect(route('career-profile.show'));

        return CareerFact::query()->where('kind', CareerFactKind::from($kind))->latest('position')->latest('id')->firstOrFail();
    }

    private function move(CareerFact $fact, string $direction): void
    {
        $this->patch(route('career-facts.move', $fact), ['direction' => $direction])->assertSessionHasNoErrors();
    }

    /**
     * @param  list<string>  $expected
     */
    private function assertMissing(array $expected): void
    {
        $this->get(route('career-profile.show'))->assertInertia(fn (Assert $page) => $page->where('missing', $expected));
    }
}

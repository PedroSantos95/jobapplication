<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NavigationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string, string}>
     */
    public static function pages(): array
    {
        return [
            'Início' => ['dashboard', 'Dashboard'],
            'Ofertas' => ['jobs.index', 'jobs/Index'],
            'Candidaturas' => ['applications.index', 'applications/Index'],
            'Perfil' => ['career-profile.show', 'career-profile/Show'],
            'Definições' => ['settings.index', 'settings/Index'],
            'Ajudante' => ['helpers.index', 'helper/Index'],
            'Tarefas do ajudante' => ['helper-tasks.index', 'helper/Tasks'],
        ];
    }

    #[DataProvider('pages')]
    public function test_each_entry_opens_its_page_for_verified_users_only(string $route, string $component): void
    {
        $this->get(route($route))->assertRedirect(route('login'));

        $this->actingAs(User::factory()->unverified()->create())
            ->get(route($route))
            ->assertRedirect(route('verification.notice'));

        $this->actingAs(User::factory()->create())
            ->get(route($route))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component($component));
    }
}

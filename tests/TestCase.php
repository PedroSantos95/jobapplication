<?php

namespace Tests;

use App\Models\User;
use App\Support\AllowedEmails;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    /**
     * Everybody may enter, unless a test calls `allowOnly()`.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->instance(AllowedEmails::class, new class extends AllowedEmails
        {
            public function allows(string $email): bool
            {
                return true;
            }
        });
    }

    /**
     * Put the real allow list back, with these emails.
     */
    protected function allowOnly(string ...$emails): void
    {
        config(['access.allowed_emails' => $emails]);
        $this->instance(AllowedEmails::class, new AllowedEmails);
    }

    /**
     * Two people with nothing in common. Sign in as one with
     * `$this->actingAs($user)` and try the records of the other.
     *
     * @return array{User, User}
     */
    protected function createTwoUsers(): array
    {
        return [User::factory()->create(), User::factory()->create()];
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}

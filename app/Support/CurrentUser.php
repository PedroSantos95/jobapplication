<?php

namespace App\Support;

use App\Enums\AiProvider;
use App\Models\User;
use Closure;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\Auth;

/**
 * The person whose records the current work may see. It is the signed-in
 * person unless code without one, such as a job or a command, names them with
 * `run()`.
 */
#[Scoped]
class CurrentUser
{
    private ?User $user = null;

    public function get(): ?User
    {
        return $this->user ?? Auth::user();
    }

    public function id(): ?int
    {
        return $this->get()?->id;
    }

    /**
     * The AI for new requests, until the person says otherwise for one.
     */
    public function ai(): AiProvider
    {
        return $this->get()->ai_provider ?? AiProvider::Claude;
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function run(User $user, Closure $callback): mixed
    {
        $previous = $this->user;
        $this->user = $user;

        try {
            return $callback();
        } finally {
            $this->user = $previous;
        }
    }
}

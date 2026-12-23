<?php

namespace App\Http\Controllers\Auth;

use App\Actions\ResolveGoogleUser;
use App\Http\Controllers\Controller;
use App\Models\User;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Socialite\AbstractUser as GoogleUser;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\InvalidStateException;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirectResponse;

class GoogleController extends Controller
{
    public static function isConfigured(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }

    public function redirect(): SymfonyRedirectResponse
    {
        abort_unless(self::isConfigured(), 404);

        /** @var GoogleProvider $google */
        $google = Socialite::driver('google');

        return $google
            ->setScopes(['openid', 'profile', 'email'])
            ->with(['prompt' => 'select_account'])
            ->redirect();
    }

    public function callback(Request $request, ResolveGoogleUser $resolveGoogleUser): RedirectResponse
    {
        abort_unless(self::isConfigured(), 404);

        $googleUser = $this->googleUser($request);
        $signedIn = $request->user();

        if ($signedIn !== null) {
            return $this->confirm($request, $signedIn, $googleUser);
        }

        if ($googleUser === null) {
            return to_route('login')->withErrors(['access' => __('google.failed')]);
        }

        try {
            $user = $resolveGoogleUser->handle($googleUser);
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('login'));
        }

        if ($user->hasEnabledTwoFactorAuthentication()) {
            $request->session()->put(['login.id' => $user->id, 'login.remember' => false]);
            TwoFactorAuthenticationChallenged::dispatch($user);

            return to_route('two-factor.login');
        }

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->passwordConfirmed();

        return redirect()->intended(route('dashboard'));
    }

    /**
     * Someone already signed in came back from Google to confirm who they are.
     */
    private function confirm(Request $request, User $user, ?GoogleUser $googleUser): RedirectResponse
    {
        if ($googleUser === null || $user->google_id === null || $user->google_id !== $googleUser->getId()) {
            return to_route('password.confirm')->withErrors([
                'access' => __($googleUser === null ? 'google.failed' : 'google.confirm_mismatch'),
            ]);
        }

        $request->session()->passwordConfirmed();

        return redirect()->intended(route('dashboard'));
    }

    /**
     * The person Google sent back, or null when they cancelled or it failed.
     */
    private function googleUser(Request $request): ?GoogleUser
    {
        if ($request->has('error')) {
            return null;
        }

        try {
            $googleUser = Socialite::driver('google')->user();
        } catch (InvalidStateException) {
            return null;
        } catch (GuzzleException $exception) {
            report($exception);

            return null;
        }

        return $googleUser instanceof GoogleUser && filled($googleUser->getId()) ? $googleUser : null;
    }
}

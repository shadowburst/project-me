<?php

namespace App\Http\Controllers;

use App\Actions\Access\ConsumeSignInLink;
use App\Actions\Access\InviteToProject;
use App\Actions\Access\RemoveFromProject;
use App\Actions\Access\RequestSignInLink;
use App\Actions\GetProjectMap;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AccessController extends Controller
{
    private const INVALID_LINK = 'This sign-in link is not valid or has expired. Request a new link.';

    public function requestLink(Request $request, RequestSignInLink $action): Response
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);
        $email = Str::lower(trim($data['email']));

        $this->throttle([
            'access:link:ip:'.$request->ip() => [10, 60],
            'access:link:email:'.sha1($email) => [3, 600],
        ]);

        $action->handle($email);

        return response()->noContent();
    }

    /**
     * Show a confirmation form. A GET never uses the token, so mail scanners that
     * open links cannot spend it.
     */
    public function showConfirm(Request $request): Response|RedirectResponse
    {
        if (! $request->hasValidSignature()) {
            return redirect('/')->with('login_error', self::INVALID_LINK);
        }

        return response()
            ->view('confirm-login', ['action' => $request->getRequestUri()])
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function confirm(Request $request, string $token, ConsumeSignInLink $action): RedirectResponse
    {
        $this->throttle(['access:confirm:ip:'.$request->ip() => [20, 60]]);

        $result = $request->hasValidSignature() ? $action->handle($token) : null;

        if ($result === null) {
            return redirect('/')->with('login_error', self::INVALID_LINK);
        }

        Auth::guard('web')->login($result['user'], remember: true);
        $request->session()->regenerate();

        return redirect($result['redirect']);
    }

    public function logout(Request $request): Response
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    public function invite(Request $request, Project $project, InviteToProject $action, GetProjectMap $map): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);
        $actor = $this->actor($request);

        $this->throttle(['access:invite:user:'.$actor->id => [20, 600]]);

        $action->handle($actor, $project, $data['email']);

        return response()->json($map->handle($actor, $project->refresh()));
    }

    public function remove(Request $request, Project $project, RemoveFromProject $action, GetProjectMap $map): JsonResponse
    {
        $data = $request->validate(['user_id' => ['required', 'integer']]);

        $actor = $this->actor($request);
        $action->handle($actor, $project, (int) $data['user_id']);

        return response()->json($map->handle($actor, $project->refresh()));
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    /**
     * @param  array<string, array{int, int}>  $limits  key => [max attempts, decay seconds]
     */
    private function throttle(array $limits): void
    {
        foreach ($limits as $key => [$max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw new ThrottleRequestsException(
                    'Too many attempts. Try again later.',
                    headers: ['Retry-After' => RateLimiter::availableIn($key)],
                );
            }
        }

        foreach ($limits as $key => [, $decay]) {
            RateLimiter::hit($key, $decay);
        }
    }
}

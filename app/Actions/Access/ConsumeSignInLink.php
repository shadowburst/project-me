<?php

namespace App\Actions\Access;

use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Use a sign-in token one time. Return the user and the redirect path, or null when the
 * token is unknown, used, expired or revoked.
 */
class ConsumeSignInLink
{
    /**
     * @return array{user: User, redirect: string}|null
     */
    public function handle(string $token): ?array
    {
        return DB::transaction(function () use ($token): ?array {
            /** @var object{id: int, email: string, project_id: int|null, expires_at: string, used_at: string|null}|null $row */
            $row = DB::table('sign_in_tokens')
                ->where('token_hash', IssueSignInLink::hash($token))
                ->lockForUpdate()
                ->first();

            if ($row === null || $row->used_at !== null || now()->greaterThanOrEqualTo($row->expires_at)) {
                return null;
            }

            $claimed = DB::table('sign_in_tokens')
                ->where('id', $row->id)
                ->whereNull('used_at')
                ->update(['used_at' => now()]);

            if ($claimed !== 1) {
                return null;
            }

            $user = User::query()->firstOrCreate(
                ['email' => $row->email],
                ['name' => Str::before($row->email, '@'), 'password' => Str::random(64)],
            );

            if ($user->email_verified_at === null) {
                $user->forceFill(['email_verified_at' => now()])->save();
            }

            $redirect = '/';

            if ($row->project_id !== null && Project::forUser($user)->whereKey($row->project_id)->exists()) {
                $redirect = '/projects/'.$row->project_id;
            }

            return ['user' => $user, 'redirect' => $redirect];
        });
    }
}

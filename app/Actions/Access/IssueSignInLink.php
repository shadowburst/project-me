<?php

namespace App\Actions\Access;

use Carbon\CarbonInterval;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Create a single-use sign-in token bound to an email address and return its signed link.
 * Only a SHA-256 hash of the token is stored.
 */
class IssueSignInLink
{
    public function handle(string $email, ?int $projectId, CarbonInterval $lifetime): string
    {
        $token = Str::random(64);
        $expiresAt = now()->add($lifetime);

        DB::table('sign_in_tokens')
            ->where('expires_at', '<', now()->subDay())
            ->delete();

        DB::table('sign_in_tokens')->insert([
            'email' => self::normalize($email),
            'token_hash' => self::hash($token),
            'project_id' => $projectId,
            'expires_at' => $expiresAt,
            'created_at' => now(),
        ]);

        return URL::temporarySignedRoute('login.confirm', $expiresAt, ['token' => $token]);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function normalize(string $email): string
    {
        return Str::lower(trim($email));
    }
}

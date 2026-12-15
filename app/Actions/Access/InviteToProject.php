<?php

namespace App\Actions\Access;

use App\Models\Project;
use App\Models\User;
use Carbon\CarbonInterval;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The owner gives an email address editor access at once and sends it a sign-in link
 * that opens the project. Inviting a current editor sends a new link.
 */
class InviteToProject
{
    public function __construct(private IssueSignInLink $issue) {}

    public function handle(User $actor, Project $project, string $email): void
    {
        if ((int) $project->owner_id !== $actor->id) {
            throw new AuthorizationException('Only the project owner can invite editors.');
        }

        $email = IssueSignInLink::normalize($email);

        if ($email === IssueSignInLink::normalize($actor->email)) {
            throw ValidationException::withMessages(['email' => 'You already own this project.']);
        }

        $url = DB::transaction(function () use ($project, $email): string {
            $user = User::query()->firstOrCreate(
                ['email' => $email],
                ['name' => Str::before($email, '@'), 'password' => Str::random(64)],
            );

            DB::table('project_user')->insertOrIgnore(
                ['project_id' => $project->id, 'user_id' => $user->id],
            );
            $project->increment('version');
            $project->notifyEditors();

            return $this->issue->handle($email, (int) $project->id, CarbonInterval::days(7));
        });

        Mail::to($email)->send(new SignInLinkMail($url, (string) $project->name, $actor->name));
    }
}

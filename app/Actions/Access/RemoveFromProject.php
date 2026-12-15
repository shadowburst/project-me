<?php

namespace App\Actions\Access;

use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The owner removes an editor and revokes the editor's unused invitation links.
 * Removing a user who is not an editor changes nothing.
 */
class RemoveFromProject
{
    public function handle(User $actor, Project $project, int $userId): void
    {
        if ((int) $project->owner_id !== $actor->id) {
            throw new AuthorizationException('Only the project owner can remove editors.');
        }

        if ($userId === (int) $project->owner_id) {
            throw ValidationException::withMessages(['user_id' => 'The owner cannot be removed.']);
        }

        $user = User::query()->find($userId);

        if ($user === null) {
            throw ValidationException::withMessages(['user_id' => 'This user does not exist.']);
        }

        DB::transaction(function () use ($project, $user): void {
            DB::table('project_user')
                ->where('project_id', $project->id)
                ->where('user_id', $user->id)
                ->delete();

            DB::table('sign_in_tokens')
                ->where('project_id', $project->id)
                ->where('email', IssueSignInLink::normalize($user->email))
                ->whereNull('used_at')
                ->delete();
            $project->increment('version');
            $project->notifyEditors();
        });
    }
}

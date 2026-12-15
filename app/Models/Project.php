<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;

class Project extends Model
{
    protected $guarded = [];

    protected $attributes = ['version' => 0, 'next_number' => 1];

    /** @return Builder<Project> */
    public static function forUser(User $actor): Builder
    {
        return self::query()->where(fn (Builder $query) => $query
            ->where('owner_id', $actor->id)
            ->orWhereIn('id', DB::table('project_user')->select('project_id')->where('user_id', $actor->id)));
    }

    public function authorizeMember(User $actor): void
    {
        abort_unless($this->owner_id === $actor->id || self::forUser($actor)->whereKey($this->id)->exists(), 403);
    }

    public function notifyEditors(): void
    {
        DB::afterCommit(function (): void {
            // A transport outage must not turn a committed change into a failed request.
            rescue(fn () => Broadcast::private('projects.'.$this->id)->as('project.changed')
                ->with(['version' => $this->version])->toOthers()->sendNow());
        });
    }
}

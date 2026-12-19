<?php

namespace App\Actions;

use App\Models\Change;
use App\Models\Decision;
use App\Models\Item;
use App\Models\Project;
use App\Models\Question;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class GetProjectMap
{
    /** @return array<string,mixed> */
    public function handle(User $actor, Project $project): array
    {
        $project->authorizeMember($actor);
        $id = $project->id;

        return [
            ...$project->only('id', 'name', 'key', 'version', 'owner_id'),
            'items' => Item::where('project_id', $id)->whereNull('archived_at')->orderBy('number')
                ->get(['id', 'number', 'parent_id', 'title', 'description', 'status', 'links', 'related_ids'])->toArray(),
            'decisions' => Decision::where('project_id', $id)->whereNull('retired_at')->orderBy('id')
                ->get(['id', 'item_id', 'text'])->toArray(),
            'questions' => Question::where('project_id', $id)->whereNull('closed_at')->orderByDesc('id')
                ->get(['id', 'item_id', 'text', 'proposal', 'decision_id', 'exchange_id'])->toArray(),
            // Undone changes stay in the table for audit but leave the active history.
            'history' => Change::where('changes.project_id', $id)->whereNull('changes.undone_at')->join('users', 'users.id', '=', 'changes.user_id')
                ->orderByDesc('changes.id')
                ->get(['changes.id', 'users.name as actor', 'message', 'reply', 'item_ids', 'exchange_id', 'undoable', 'changes.created_at', 'changes.changes'])->toArray(),
            'members' => User::where('id', $project->owner_id)
                ->orWhereIn('id', DB::table('project_user')->select('user_id')->where('project_id', $id))
                ->get(['id', 'name', 'email'])->toArray(),
        ];
    }

    /** @return Collection<int, Change> */
    public function versions(User $actor, Project $project, int $item): Collection
    {
        $project->authorizeMember($actor);
        Item::where('project_id', $project->id)->whereNull('archived_at')->findOrFail($item);

        // A batch can include many nodes and private undo details. Read only this node's saved state.
        return Change::where('changes.project_id', $project->id)->whereNull('changes.undone_at')
            ->whereJsonContains('item_ids', $item)
            ->crossJoin(DB::raw("jsonb_array_elements(undo_data->'records') as record"))
            ->whereRaw("record->>'type' = 'item' AND record->>'id' = ?", [(string) $item])
            ->join('users', 'users.id', '=', 'changes.user_id')
            ->select(['changes.id', 'users.name as actor', 'changes.created_at'])
            ->selectRaw("(record->'after') - 'archived_at' as state")
            ->withCasts(['state' => 'array'])
            ->orderBy('changes.id')->get();
    }
}

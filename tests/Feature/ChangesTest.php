<?php

use App\Actions\Changes\ApplyChanges;
use App\Actions\GetProjectMap;
use App\Models\Change;
use App\Models\Decision;
use App\Models\Item;
use App\Models\Project;
use App\Models\Question;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->project = Project::create(['owner_id' => $this->owner->id, 'name' => 'Project Me', 'key' => 'PM'])->refresh();
});

/**
 * @param  list<array<string, mixed>>  $operations
 * @return array{message: string, item_ids: list<int>, change_id: int|null, exchange_id: int|null}
 */
function applyProjectChanges(Project $project, User $actor, array $operations, ?int $exchangeId = null, ?int $questionId = null, string $message = 'request'): array
{
    return app(ApplyChanges::class)->handle($actor, $project, $project->version, $operations, $message, 'reply', $exchangeId, $questionId);
}

/** @return array{0: Item, 1: Item} */
function seedBranch(Project $project, User $actor): array
{
    $receipt = applyProjectChanges($project, $actor, [
        ['action' => 'add', 'title' => 'Map', 'description' => 'The atlas', 'parent_id' => null, 'temp_id' => -1],
        ['action' => 'add', 'title' => 'Zoom', 'description' => '', 'parent_id' => -1],
    ]);

    return [Item::findOrFail($receipt['item_ids'][0]), Item::findOrFail($receipt['item_ids'][1])];
}

it('applies a batch with temporary references as one undoable change', function () {
    $receipt = applyProjectChanges($this->project, $this->owner, [
        ['action' => 'add', 'title' => 'Map', 'description' => 'The atlas', 'parent_id' => null, 'temp_id' => -1],
        ['action' => 'add', 'title' => 'Zoom', 'description' => '', 'parent_id' => -1],
    ]);

    [$parent, $zoom] = Item::where('project_id', $this->project->id)->orderBy('number')->get();
    $change = Change::findOrFail($receipt['change_id']);

    expect($zoom->parent_id)->toBe($parent->id)
        ->and([$parent->number, $zoom->number])->toBe([1, 2])
        ->and($zoom->status)->toBe('planned')
        ->and($receipt)->toBe(['message' => 'reply', 'item_ids' => [$parent->id, $zoom->id], 'change_id' => $change->id, 'exchange_id' => $change->id])
        ->and($change->exchange_id)->toBe($change->id)
        ->and($change->user_id)->toBe($this->owner->id)
        ->and($change->undoable)->toBeTrue()
        ->and($change->changes)->toHaveCount(2)
        ->and($this->project->version)->toBe(1)
        ->and($this->project->fresh()->next_number)->toBe(3);
});

it('saves and undoes links between existing and newly added nodes in one batch', function () {
    [$parent] = seedBranch($this->project, $this->owner);
    $receipt = applyProjectChanges($this->project, $this->owner, [
        ['action' => 'add', 'title' => 'Station', 'temp_id' => -1],
        ['action' => 'relate', 'item_id' => $parent->id, 'related_id' => -1],
        ['action' => 'add', 'title' => 'Interchange', 'temp_id' => -2],
        ['action' => 'relate', 'item_id' => -1, 'related_id' => -2],
    ]);

    $station = Item::where('title', 'Station')->firstOrFail();
    $interchange = Item::where('title', 'Interchange')->firstOrFail();
    expect($station->related_ids)->toBe([$parent->id, $interchange->id])
        ->and($parent->fresh()->related_ids)->toBe([$station->id])
        ->and($interchange->related_ids)->toBe([$station->id]);

    applyProjectChanges($this->project, $this->owner, [['action' => 'undo', 'change_id' => $receipt['change_id']]]);
    expect($parent->fresh()->related_ids)->toBe([])
        ->and(Item::whereNull('archived_at')->count())->toBe(2);
});

it('rejects a stale version without writing', function () {
    expect(fn () => app(ApplyChanges::class)->handle($this->owner, $this->project, 5, [
        ['action' => 'add', 'title' => 'Map', 'parent_id' => null],
    ], 'request', 'reply'))->toThrow(fn (HttpException $e) => expect($e->getStatusCode())->toBe(409));

    expect(Item::count())->toBe(0)->and(Change::count())->toBe(0);
});

it('rejects a nonmember', function () {
    $stranger = User::factory()->create();

    expect(fn () => applyProjectChanges($this->project, $stranger, [
        ['action' => 'add', 'title' => 'Map', 'parent_id' => null],
    ]))->toThrow(Exception::class);

    expect(Item::count())->toBe(0)->and($this->project->fresh()->version)->toBe(0);
});

it('rolls back the whole batch when a reference belongs to another project', function () {
    $other = Project::create(['owner_id' => $this->owner->id, 'name' => 'Other', 'key' => 'OT'])->refresh();
    [$foreign] = seedBranch($other, $this->owner);

    expect(fn () => applyProjectChanges($this->project, $this->owner, [
        ['action' => 'add', 'title' => 'Map', 'parent_id' => null],
        ['action' => 'add', 'title' => 'Leak', 'parent_id' => $foreign->id],
    ]))->toThrow(ValidationException::class);

    expect(Item::where('project_id', $this->project->id)->count())->toBe(0)
        ->and($this->project->fresh()->version)->toBe(0)
        ->and(Change::where('project_id', $this->project->id)->count())->toBe(0);
});

it('lets any item hold children and sit at the top', function () {
    [$parent, $zoom] = seedBranch($this->project, $this->owner);

    $receipt = applyProjectChanges($this->project, $this->owner, [
        ['action' => 'add', 'title' => 'Pinch gesture', 'parent_id' => $zoom->id],
        ['action' => 'move', 'item_id' => $zoom->id, 'parent_id' => null],
    ]);
    $child = Item::where('title', 'Pinch gesture')->firstOrFail();

    expect($child->parent_id)->toBe($zoom->id)
        ->and($zoom->fresh()->parent_id)->toBeNull()
        ->and(Change::findOrFail($receipt['change_id'])->changes)->toBe([
            'Added #3 “Pinch gesture” under #2 “Zoom”',
            'Moved #2 “Zoom” from #1 “Map” to the top level',
        ]);
});

it('names a direct change after what it did and keeps history readable', function () {
    [$parent, $zoom] = seedBranch($this->project, $this->owner);

    $receipt = applyProjectChanges($this->project, $this->owner, [
        ['action' => 'status', 'item_id' => $zoom->id, 'status' => 'in_progress'],
        ['action' => 'edit', 'item_id' => $zoom->id, 'description' => 'Smooth zoom'],
    ], message: '');
    $change = Change::findOrFail($receipt['change_id']);

    expect($change->changes)->toBe([
        'Changed the status of #2 “Zoom” from planned to in progress',
        'Added a description to #2 “Zoom”: “Smooth zoom”',
    ])->and($change->message)->toBe('Changed the status of #2 “Zoom” from planned to in progress and 1 more change')
        ->and(Change::where('project_id', $this->project->id)->orderBy('id')->first()->changes[0])->toBe('Added #1 “Map” at the top level');
});

it('keeps the tree valid', function (Closure $operations) {
    [$parent, $zoom] = seedBranch($this->project, $this->owner);

    expect(fn () => applyProjectChanges($this->project, $this->owner, $operations($parent, $zoom)))
        ->toThrow(ValidationException::class);
})->with([
    'item inside its own child' => [fn ($parent, $zoom) => [['action' => 'move', 'item_id' => $parent->id, 'parent_id' => $zoom->id]]],
    'node inside itself' => [fn ($parent) => [
        ['action' => 'add', 'title' => 'Child', 'parent_id' => $parent->id, 'temp_id' => -1],
        ['action' => 'move', 'item_id' => $parent->id, 'parent_id' => -1],
    ]],
    'unknown temporary reference' => [fn () => [['action' => 'add', 'title' => 'X', 'parent_id' => -7]]],
    'link without https' => [fn ($parent) => [['action' => 'link', 'item_id' => $parent->id, 'label' => 'Spec', 'url' => 'http://example.com']]],
    'unknown action' => [fn () => [['action' => 'delete']]],
]);

it('updates status, links and relations', function () {
    [$parent, $zoom] = seedBranch($this->project, $this->owner);

    applyProjectChanges($this->project, $this->owner, [
        ['action' => 'status', 'item_id' => $zoom->id, 'status' => 'done'],
        ['action' => 'link', 'item_id' => $zoom->id, 'label' => 'Spec', 'url' => 'https://example.com/spec?a=1'],
        ['action' => 'add', 'title' => 'Chat', 'parent_id' => null, 'temp_id' => -1],
        ['action' => 'relate', 'item_id' => $parent->id, 'related_id' => -1],
    ]);

    $zoom->refresh();
    $parent->refresh();
    $chat = Item::where('title', 'Chat')->firstOrFail();

    expect($zoom->status)->toBe('done')
        ->and($parent->status)->toBe('planned')
        ->and($zoom->links)->toEqual([['label' => 'Spec', 'url' => 'https://example.com/spec?a=1']])
        ->and($parent->related_ids)->toBe([$chat->id])
        ->and($chat->related_ids)->toBe([$parent->id])
        ->and($this->project->version)->toBe(2);
});

it('records the description before and after', function () {
    [$parent] = seedBranch($this->project, $this->owner);

    $receipt = applyProjectChanges($this->project, $this->owner, [['action' => 'edit', 'item_id' => $parent->id, 'description' => 'The living atlas']]);

    expect(Change::findOrFail($receipt['change_id'])->changes)
        ->toBe(['Changed the description of #1 “Map” from “The atlas” to “The living atlas”']);
});

it('resolves many temporary parents with a constant number of reads', function () {
    $operations = [];
    foreach (range(1, 6) as $parent) {
        $operations[] = ['action' => 'add', 'title' => "Node {$parent}", 'parent_id' => null, 'temp_id' => -$parent];
        foreach (range(1, 3) as $child) {
            $operations[] = ['action' => 'add', 'title' => "Node {$parent}.{$child}", 'parent_id' => -$parent];
        }
    }

    DB::enableQueryLog();
    applyProjectChanges($this->project, $this->owner, $operations);
    $selects = collect(DB::getQueryLog())->filter(fn (array $query) => str_starts_with(strtolower($query['query']), 'select'));
    $inserts = collect(DB::getQueryLog())->filter(fn (array $query) => str_starts_with($query['query'], 'insert into "items"'));

    expect(Item::count())->toBe(24)
        ->and($inserts)->toHaveCount(1)
        ->and($selects->count())->toBeLessThan(10);
});

it('archives a branch with its descendants and undo restores it', function () {
    [$parent, $zoom] = seedBranch($this->project, $this->owner);
    applyProjectChanges($this->project, $this->owner, [
        ['action' => 'rule', 'item_id' => $zoom->id, 'text' => 'Zoom stays smooth.'],
        ['action' => 'ask', 'item_id' => $parent->id, 'text' => 'Split the map?', 'proposal' => null, 'decision_id' => null],
    ]);
    $rule = Decision::firstOrFail();
    $question = Question::firstOrFail();

    $archive = applyProjectChanges($this->project, $this->owner, [['action' => 'archive', 'item_id' => $parent->id]]);

    expect($parent->fresh()->archived_at)->not->toBeNull()
        ->and($zoom->fresh()->archived_at)->not->toBeNull()
        ->and($rule->fresh()->retired_at)->not->toBeNull()
        ->and($question->fresh()->closed_at)->not->toBeNull();

    applyProjectChanges($this->project, $this->owner, [['action' => 'undo', 'change_id' => $archive['change_id']]]);

    expect($parent->fresh()->archived_at)->toBeNull()
        ->and($zoom->fresh()->archived_at)->toBeNull()
        ->and($rule->fresh()->retired_at)->toBeNull()
        ->and($question->fresh()->closed_at)->toBeNull()
        ->and(Change::findOrFail($archive['change_id'])->undoable)->toBeFalse();
});

it('refuses to undo an addition that a later rule applies to', function () {
    $added = applyProjectChanges($this->project, $this->owner, [['action' => 'add', 'title' => 'Map', 'parent_id' => null]]);
    applyProjectChanges($this->project, $this->owner, [['action' => 'rule', 'item_id' => $added['item_ids'][0], 'text' => 'Keep labels upright.']]);

    expect(fn () => applyProjectChanges($this->project, $this->owner, [['action' => 'undo', 'change_id' => $added['change_id']]]))
        ->toThrow(ValidationException::class);

    expect(Item::firstOrFail()->archived_at)->toBeNull();
});

it('undoes an isolated change without adding a history entry', function () {
    [$parent] = seedBranch($this->project, $this->owner);
    $edit = applyProjectChanges($this->project, $this->owner, [['action' => 'edit', 'item_id' => $parent->id, 'title' => 'Atlas']]);

    $undo = applyProjectChanges($this->project, $this->owner, [['action' => 'undo', 'change_id' => $edit['change_id']]], message: '');
    $change = Change::findOrFail($edit['change_id']);
    $history = app(GetProjectMap::class)->handle($this->owner, $this->project)['history'];

    expect($parent->fresh()->title)->toBe('Map')
        ->and($undo)->toBe(['message' => 'reply', 'item_ids' => [$parent->id], 'change_id' => null, 'exchange_id' => null])
        ->and(Change::where('project_id', $this->project->id)->count())->toBe(2)
        ->and(array_column($history, 'id'))->not->toContain($edit['change_id'])
        ->and($history)->toHaveCount(1)
        // The audit record keeps what the change did and who undid it.
        ->and($change->undoable)->toBeFalse()
        ->and($change->undone_at)->not->toBeNull()
        ->and($change->undone_by)->toBe($this->owner->id)
        ->and($change->changes)->toBe(['Renamed #1 from “Map” to “Atlas”'])
        ->and($change->undo_data['records'])->toHaveCount(1)
        // The version token only goes up, so stale clients still get a conflict.
        ->and($this->project->fresh()->version)->toBe(3);

    expect(fn () => applyProjectChanges($this->project, $this->owner, [['action' => 'undo', 'change_id' => $edit['change_id']]]))
        ->toThrow(ValidationException::class);
});

it('steps back through successive versions', function () {
    [$parent, $zoom] = seedBranch($this->project, $this->owner);
    $first = applyProjectChanges($this->project, $this->owner, [['action' => 'edit', 'item_id' => $parent->id, 'title' => 'Atlas']]);
    $second = applyProjectChanges($this->project, $this->owner, [
        ['action' => 'edit', 'item_id' => $parent->id, 'title' => 'Living atlas'],
        ['action' => 'status', 'item_id' => $zoom->id, 'status' => 'done'],
    ]);

    applyProjectChanges($this->project, $this->owner, [['action' => 'undo', 'change_id' => $second['change_id']]]);
    expect($parent->fresh()->title)->toBe('Atlas')->and($zoom->fresh()->status)->toBe('planned');

    applyProjectChanges($this->project, $this->owner, [['action' => 'undo', 'change_id' => $first['change_id']]]);
    $history = app(GetProjectMap::class)->handle($this->owner, $this->project)['history'];

    expect($parent->fresh()->title)->toBe('Map')
        ->and(array_column($history, 'id'))->toBe([Change::where('project_id', $this->project->id)->min('id')])
        ->and($this->project->fresh()->version)->toBe(5);
});

it('keeps later work by another editor when it undoes an earlier change', function () {
    $editor = User::factory()->create();
    DB::table('project_user')->insert(['project_id' => $this->project->id, 'user_id' => $editor->id]);
    [$parent, $zoom] = seedBranch($this->project, $this->owner);
    $edit = applyProjectChanges($this->project, $this->owner, [['action' => 'edit', 'item_id' => $parent->id, 'title' => 'Atlas']]);
    $later = applyProjectChanges($this->project, $editor, [
        ['action' => 'status', 'item_id' => $zoom->id, 'status' => 'in_progress'],
        ['action' => 'add', 'title' => 'Pinch', 'parent_id' => $parent->id],
    ]);

    applyProjectChanges($this->project, $this->owner, [['action' => 'undo', 'change_id' => $edit['change_id']]]);
    $history = app(GetProjectMap::class)->handle($this->owner, $this->project)['history'];

    expect($parent->fresh()->title)->toBe('Map')
        ->and($zoom->fresh()->status)->toBe('in_progress')
        ->and(Item::where('title', 'Pinch')->whereNull('archived_at')->exists())->toBeTrue()
        ->and($history[0]['id'])->toBe($later['change_id'])
        ->and($history[0]['undoable'])->toBeTrue();
});

it('rejects a stale undo without writing', function () {
    [$parent] = seedBranch($this->project, $this->owner);
    $edit = applyProjectChanges($this->project, $this->owner, [['action' => 'edit', 'item_id' => $parent->id, 'title' => 'Atlas']]);

    expect(fn () => app(ApplyChanges::class)->handle($this->owner, $this->project, 1, [['action' => 'undo', 'change_id' => $edit['change_id']]], '', 'reply'))
        ->toThrow(fn (HttpException $e) => expect($e->getStatusCode())->toBe(409));

    expect($parent->fresh()->title)->toBe('Atlas')
        ->and(Change::findOrFail($edit['change_id'])->undone_at)->toBeNull()
        ->and($this->project->fresh()->version)->toBe(2);
});

it('only undoes a change on its own', function (Closure $call) {
    [$parent] = seedBranch($this->project, $this->owner);
    $edit = applyProjectChanges($this->project, $this->owner, [['action' => 'edit', 'item_id' => $parent->id, 'title' => 'Atlas']]);

    expect(fn () => $call($this, $edit['change_id']))->toThrow(ValidationException::class);

    expect($parent->fresh()->title)->toBe('Atlas')->and(Change::findOrFail($edit['change_id'])->undone_at)->toBeNull();
})->with([
    'with other operations' => [fn ($test, $id) => applyProjectChanges($test->project, $test->owner, [
        ['action' => 'undo', 'change_id' => $id],
        ['action' => 'add', 'title' => 'Extra', 'parent_id' => null],
    ])],
    'inside an exchange' => [fn ($test, $id) => applyProjectChanges($test->project, $test->owner, [['action' => 'undo', 'change_id' => $id]], $id)],
    'from another project' => [function ($test, $id) {
        $other = Project::create(['owner_id' => $test->owner->id, 'name' => 'Other', 'key' => 'OT'])->refresh();

        return applyProjectChanges($other, $test->owner, [['action' => 'undo', 'change_id' => $id]]);
    }],
]);

it('closes the questions a change opened, unless someone has answered them', function () {
    [$parent] = seedBranch($this->project, $this->owner);
    $ask = fn () => applyProjectChanges($this->project, $this->owner, [
        ['action' => 'ask', 'item_id' => $parent->id, 'text' => 'Split the map?', 'proposal' => null, 'decision_id' => null],
    ]);

    $asked = $ask();
    applyProjectChanges($this->project, $this->owner, [['action' => 'undo', 'change_id' => $asked['change_id']]]);
    expect(Question::findOrFail(Question::max('id'))->closed_at)->not->toBeNull();

    $asked = $ask();
    $question = Question::findOrFail(Question::max('id'));
    $resolved = applyProjectChanges($this->project, $this->owner, [], $asked['exchange_id'], $question->id);

    expect(fn () => applyProjectChanges($this->project, $this->owner, [['action' => 'undo', 'change_id' => $asked['change_id']]]))
        ->toThrow(ValidationException::class);

    // Undoing the answer first reopens the question. Then the question itself can go.
    applyProjectChanges($this->project, $this->owner, [['action' => 'undo', 'change_id' => $resolved['change_id']]]);
    expect($question->fresh()->closed_at)->toBeNull();
    applyProjectChanges($this->project, $this->owner, [['action' => 'undo', 'change_id' => $asked['change_id']]]);
    expect($question->fresh()->closed_at)->not->toBeNull();
});

it('refuses an undo that would overwrite later work', function () {
    [$parent] = seedBranch($this->project, $this->owner);
    $first = applyProjectChanges($this->project, $this->owner, [['action' => 'edit', 'item_id' => $parent->id, 'title' => 'Atlas']]);
    applyProjectChanges($this->project, $this->owner, [['action' => 'edit', 'item_id' => $parent->id, 'title' => 'Living atlas']]);

    expect(fn () => applyProjectChanges($this->project, $this->owner, [['action' => 'undo', 'change_id' => $first['change_id']]]))
        ->toThrow(ValidationException::class);

    expect($parent->fresh()->title)->toBe('Living atlas');
});

it('refuses to undo an addition that later work builds on', function () {
    $added = applyProjectChanges($this->project, $this->owner, [['action' => 'add', 'title' => 'Map', 'parent_id' => null]]);
    applyProjectChanges($this->project, $this->owner, [['action' => 'add', 'title' => 'Zoom', 'parent_id' => $added['item_ids'][0]]]);

    expect(fn () => applyProjectChanges($this->project, $this->owner, [['action' => 'undo', 'change_id' => $added['change_id']]]))
        ->toThrow(ValidationException::class);

    expect(Item::whereNull('archived_at')->count())->toBe(2);
});

it('records scoped rules and supersedes them', function () {
    [$parent] = seedBranch($this->project, $this->owner);

    applyProjectChanges($this->project, $this->owner, [['action' => 'rule', 'item_id' => null, 'text' => 'Keep pasted URLs out of AI requests.']]);
    $old = Decision::firstOrFail();

    $replace = applyProjectChanges($this->project, $this->owner, [['action' => 'rule', 'item_id' => $parent->id, 'text' => 'Only on the map.', 'decision_id' => $old->id]]);
    $new = Decision::whereNull('retired_at')->firstOrFail();

    expect($old->fresh()->retired_at)->not->toBeNull()
        ->and($new->item_id)->toBe($parent->id);

    applyProjectChanges($this->project, $this->owner, [['action' => 'undo', 'change_id' => $replace['change_id']]]);

    expect($old->fresh()->retired_at)->toBeNull()
        ->and($new->fresh()->retired_at)->not->toBeNull();
});

it('stores shared questions and resolves them once', function () {
    [$parent] = seedBranch($this->project, $this->owner);
    $proposal = ['action' => 'add', 'title' => 'Paste URLs', 'parent_id' => $parent->id];

    $asked = applyProjectChanges($this->project, $this->owner, [
        ['action' => 'ask', 'item_id' => $parent->id, 'text' => 'This conflicts with a rule. Add it?', 'proposal' => $proposal, 'decision_id' => null],
        ['action' => 'add', 'title' => 'Independent', 'parent_id' => $parent->id],
    ]);
    $question = Question::firstOrFail();

    expect($question->exchange_id)->toBe($asked['exchange_id'])
        ->and($question->proposal)->toEqual($proposal)
        ->and($question->closed_at)->toBeNull()
        ->and($asked['item_ids'])->toContain($parent->id);

    $resolved = applyProjectChanges($this->project, $this->owner, [$proposal], $asked['exchange_id'], $question->id);

    expect($question->fresh()->closed_at)->not->toBeNull()
        ->and($resolved['exchange_id'])->toBe($asked['exchange_id'])
        ->and(Item::where('title', 'Paste URLs')->exists())->toBeTrue();

    expect(fn () => applyProjectChanges($this->project, $this->owner, [$proposal], $asked['exchange_id'], $question->id))
        ->toThrow(fn (HttpException $e) => expect($e->getStatusCode())->toBe(409));
});

it('resolves temporary IDs inside question proposals', function () {
    applyProjectChanges($this->project, $this->owner, [
        ['action' => 'add', 'title' => 'Chat', 'parent_id' => null, 'temp_id' => -1],
        ['action' => 'ask', 'item_id' => -1, 'text' => 'Add history?', 'proposal' => ['action' => 'add', 'title' => 'History', 'parent_id' => -1], 'decision_id' => null],
    ]);

    $chat = Item::firstOrFail();
    $question = Question::firstOrFail();

    expect($question->item_id)->toBe($chat->id)
        ->and($question->proposal['parent_id'])->toBe($chat->id);
});

it('saves pure conversation as history that cannot be undone', function () {
    $receipt = applyProjectChanges($this->project, $this->owner, []);
    $change = Change::findOrFail($receipt['change_id']);

    expect($receipt['exchange_id'])->toBe($change->id)
        ->and($change->exchange_id)->toBe($change->id)
        ->and($change->undoable)->toBeFalse()
        ->and($change->changes)->toBe([])
        ->and($this->project->fresh()->version)->toBe(1);
});

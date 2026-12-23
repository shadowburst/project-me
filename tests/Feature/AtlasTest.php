<?php

use App\Actions\Intelligence\Planner;
use App\Models\Project;
use App\Models\User;
use Illuminate\Broadcasting\AnonymousEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;
use Laravel\Ai\Exceptions\ProviderOverloadedException;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->editor = User::factory()->create();
    $this->actingAs($this->owner);
});

it('opens an example at a permanent item number and protects edits between users', function () {
    $project = $this->postJson('/projects', ['example' => true])
        ->assertCreated()->assertJsonCount(24, 'project.items')
        ->assertJsonPath('project.items.0.title', 'Living atlas')
        ->assertJsonPath('receipt.message', 'Created the Project Me example. Select a node to explore it.')->json('project');
    expect(array_filter(array_column($project['items'], 'description'), fn ($text) => $text === ''))->toBe([]);
    $id = $project['id'];
    $item = $project['items'][3];
    $this->get("/projects/$id?item=4")->assertInertia(fn (AssertableInertia $page) => $page
        ->component('atlas')->where('focus', $item['id']));
    $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page->where('project.id', $id));

    $this->actingAs($this->editor);
    $action = ['version' => 1, 'action' => 'status', 'item_id' => $item['id'], 'status' => 'done'];
    $this->getJson("/projects/$id/map")->assertForbidden();
    $this->postJson("/projects/$id/actions", $action)->assertForbidden();
    DB::table('project_user')->insert(['project_id' => $id, 'user_id' => $this->editor->id]);
    $this->postJson("/projects/$id/actions", $action)->assertOk()
        ->assertJsonPath('project.items.3.status', 'done')->assertJsonPath('project.items.0.status', 'planned')
        ->assertJsonPath('project.history.0.actor', $this->editor->name)
        ->assertJsonPath('project.history.0.message', 'Changed the status of #4 “Test keyboard navigation” from planned to done');
    $this->actingAs($this->owner)->postJson("/projects/$id/actions", $action)->assertConflict();
});

it('opens a large project on the selected path and streams only its active items before history', function () {
    $project = $this->postJson('/projects', ['example' => true])->json('project');
    $id = $project['id'];
    $base = "/projects/$id";
    $rows = [];
    foreach (range(25, 500) as $number) {
        $rows[] = ['project_id' => $id, 'number' => $number, 'title' => "Task $number", 'archived_at' => $number === 498 ? now() : null];
    }
    DB::table('items')->insert($rows);
    $parent = DB::table('items')->where('number', 499)->value('id');
    $focus = DB::table('items')->where('number', 500)->value('id');
    DB::table('items')->where('id', $focus)->update(['parent_id' => $parent]);
    $this->get("$base?item=500")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('focus', $focus)->has('project.items', 66)->has('project.history', 0)
        ->where('project.items.64.id', $parent)->where('project.items.65.id', $focus));

    $headers = ['Accept' => 'application/x-ndjson'];
    $body = $this->get("$base/map?version=1", $headers)->assertOk()->streamedContent();
    $batches = array_map(fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), explode("\n", trim($body)));
    $last = array_pop($batches);
    expect(count($batches))->toBeGreaterThan(1)
        ->and(array_column(array_merge(...array_column($batches, 'items')), 'number'))->toBe([...range(1, 497), 499, 500])
        ->and($last['version'])->toBe(1)
        ->and($last['history'])->toHaveCount(1);
    $this->get("$base/map?version=0", $headers)->assertConflict();
    $this->getJson("$base/map?since=1")->assertNoContent();
    $this->getJson("$base/map?since=0")->assertJsonCount(499, 'items');
    $this->actingAs($this->editor)->get($base)->assertForbidden();
    $this->getJson("$base/map?since=1")->assertForbidden();
    $this->get("$base/map?version=1", $headers)->assertForbidden();
});

it('returns only saved versions of the requested node to project members', function () {
    fakeChangeChecks();
    $project = $this->postJson('/projects', ['example' => true])->json('project');
    $base = '/projects/'.$project['id'];
    $node = $project['items'][0];
    $path = "$base/items/{$node['id']}/versions";
    $description = str_repeat('Full description. ', 30).'End.';
    $this->postJson("$base/actions", ['version' => 1, 'action' => 'edit', 'item_id' => $node['id'], 'title' => 'Atlas', 'description' => $description])->assertOk();
    $this->postJson("$base/actions", ['version' => 2, 'action' => 'rule', 'item_id' => $node['id'], 'text' => 'Keep it clear.'])->assertOk();
    $change = $this->postJson("$base/actions", ['version' => 3, 'action' => 'status', 'item_id' => $node['id'], 'status' => 'done'])->json('receipt.change_id');
    $this->getJson($path)->assertOk()->assertJsonCount(3)
        ->assertJsonPath('0.state.title', $node['title'])->assertJsonPath('1.state.description', $description)
        ->assertJsonPath('2.state.status', 'done')->assertJsonPath('2.actor', $this->owner->name)
        ->assertJsonMissingPath('0.undo_data');
    $this->postJson("$base/actions", ['version' => 4, 'action' => 'undo', 'change_id' => $change])->assertOk();
    $this->getJson($path)->assertJsonCount(2)->assertJsonPath('1.state.status', 'planned');
    $this->getJson("$base/items/9999999/versions")->assertNotFound();
    $this->actingAs($this->editor)->getJson($path)->assertForbidden();
});

it('requires a second step for every rule and archives its scope only after review', function () {
    $project = $this->postJson('/projects', ['example' => true])->assertCreated()->json('project');
    $item = $project['items'][0]['id'];
    $path = '/projects/'.$project['id'].'/actions';
    $question = $this->postJson($path, ['action' => 'rule', 'version' => 1, 'item_id' => $item, 'text' => 'All actions work with a keyboard.'])
        ->assertOk()->assertJsonCount(0, 'project.decisions')->json('project.questions.0.id');
    DB::table('project_user')->insert(['project_id' => $project['id'], 'user_id' => $this->editor->id]);
    $this->actingAs($this->editor);
    $this->postJson($path, ['action' => 'resolve', 'version' => 2, 'question_id' => $question, 'accept' => true])
        ->assertOk()->assertJsonCount(1, 'project.decisions')->assertJsonCount(0, 'project.questions');
    $review = $this->postJson($path, ['action' => 'archive', 'version' => 3, 'item_id' => $item])
        ->assertOk()->assertJsonCount(24, 'project.items')->json('project.questions.0.id');
    $this->postJson($path, ['action' => 'resolve', 'version' => 4, 'question_id' => $review, 'accept' => true])
        ->assertOk()->assertJsonCount(20, 'project.items')->assertJsonCount(0, 'project.decisions');
});

it('applies independent requests together and keeps a disputed proposal in the exchange', function () {
    $plan = ['name' => 'Reporting', 'reply' => 'I have a suggestion.', 'operations' => [
        ['action' => 'add', 'title' => 'Dashboard', 'parent_id' => null],
        ['action' => 'add', 'title' => 'Email reports', 'parent_id' => null],
    ]];
    Planner::fake([$plan]);
    fakeChangeChecks(['c1_clear' => 0.1]);
    $this->postJson('/projects', ['message' => 'Add a dashboard and emailed reports.'])
        ->assertCreated()->assertJsonCount(1, 'project.items')->assertJsonCount(1, 'project.questions')
        ->assertJsonPath('project.items.0.title', 'Dashboard')->assertJsonCount(1, 'project.history');
});

it('keeps the database empty if initial planning fails', function () {
    Planner::fake(fn () => throw ProviderOverloadedException::forProvider('openai'));
    $this->postJson('/projects', ['message' => 'Build an atlas.'])->assertStatus(503);
    expect(Project::count())->toBe(0);
});

it('confirms a duplicate once and releases its child node in the same exchange', function () {
    $project = $this->postJson('/projects', ['example' => true])->assertCreated()->json('project');
    Planner::fake([['reply' => 'Two maps.', 'operations' => [
        ['action' => 'add', 'title' => 'Living atlas', 'temp_id' => -2],
        ['action' => 'add', 'title' => 'Test zoom', 'temp_id' => -3, 'parent_id' => -2],
    ]]]);
    fakeChangeChecks();
    $project = $this->postJson('/projects/'.$project['id'].'/chat', ['version' => 1, 'message' => 'Add another Living atlas. Test zoom on the second map.'])
        ->assertOk()->assertJsonCount(2, 'project.questions')->json('project');
    $path = '/projects/'.$project['id'].'/actions';
    $resolve = fn ($question, $version) => $this->postJson($path, ['action' => 'resolve', 'version' => $version, 'question_id' => $question['id'], 'accept' => true]);
    [$zoom, $map] = $project['questions'];
    $resolve($zoom, 2)->assertUnprocessable();
    $state = $resolve($map, 2)->assertOk()->assertJsonCount(25, 'project.items')->json('project');
    $resolve($zoom, $state['version'])->assertOk()
        ->assertJsonPath('project.items.25.parent_id', $state['items'][24]['id'])
        ->assertJsonPath('project.history.0.exchange_id', $map['exchange_id'])
        ->assertJsonCount(0, 'project.questions');
});

it('does not send a brief or an edit when provider keys are missing', function () {
    config(['ai.providers.openai.key' => '', 'ai.providers.typesafe.key' => '']);
    $this->postJson('/projects', ['message' => 'Draw an atlas'])->assertStatus(503);
    $project = $this->postJson('/projects', ['example' => true])->assertCreated()->json('project');
    $this->postJson('/projects/'.$project['id'].'/actions', ['version' => 1, 'action' => 'add', 'title' => 'Roadmap'])
        ->assertStatus(503);
    expect(Project::firstOrFail()->version)->toBe(1);
});

it('does not let a pending edit overwrite a newer description', function () {
    fakeChangeChecks();
    $project = $this->postJson('/projects', ['example' => true])->json('project');
    $path = '/projects/'.$project['id'].'/actions';
    $edit = ['action' => 'edit', 'item_id' => $project['items'][0]['id']];
    $question = $this->postJson($path, $edit + ['version' => 1, 'title' => 'Decisions'])
        ->assertOk()->json('project.questions.0.id');
    $this->postJson($path, $edit + ['version' => 2, 'title' => 'Living atlas', 'description' => 'New text'])
        ->assertOk();
    $this->postJson($path, ['action' => 'resolve', 'version' => 3, 'question_id' => $question, 'accept' => true])
        ->assertUnprocessable();
    $this->assertDatabaseHas('items', ['id' => $edit['item_id'], 'description' => 'New text']);
});

it('undoes back to the earlier version and tells other editors', function () {
    $project = $this->postJson('/projects', ['example' => true])->json('project');
    $path = '/projects/'.$project['id'].'/actions';
    $item = $project['items'][3];
    $change = $this->postJson($path, ['version' => 1, 'action' => 'status', 'item_id' => $item['id'], 'status' => 'done'])
        ->assertOk()->json('receipt.change_id');
    Event::fake([AnonymousEvent::class]);

    $this->postJson($path, ['version' => 2, 'action' => 'undo', 'change_id' => $change])->assertOk()
        ->assertJsonPath('receipt', ['message' => 'Change reversed.', 'item_ids' => [$item['id']], 'change_id' => null, 'exchange_id' => null])
        ->assertJsonPath('project.version', 3)
        ->assertJsonPath('project.items.3.status', 'planned')
        ->assertJsonCount(1, 'project.history')
        ->assertJsonPath('project.history.0.id', $project['history'][0]['id']);
    Event::assertDispatched(AnonymousEvent::class, fn (AnonymousEvent $event) => $event->broadcastWith() === ['version' => 3]);

    $this->postJson($path, ['version' => 2, 'action' => 'undo', 'change_id' => $change])->assertConflict();
});

it('adds a node at any depth without a type', function () {
    fakeChangeChecks();
    $project = $this->postJson('/projects', ['example' => true])->json('project');
    $zoom = collect($project['items'])->firstWhere('title', 'Test keyboard navigation');
    $this->postJson('/projects/'.$project['id'].'/actions', ['version' => 1, 'action' => 'add', 'title' => 'Focus ring', 'parent_id' => $zoom['id']])
        ->assertOk()->assertJsonPath('project.items.24.parent_id', $zoom['id'])
        ->assertJsonMissingPath('project.items.24.kind')
        ->assertJsonPath('project.history.0.message', 'Added #25 “Focus ring” under #4 “Test keyboard navigation”');
});

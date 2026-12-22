<?php

use App\Actions\Intelligence\CheckChanges;
use App\Actions\Intelligence\PlanMessage;
use App\Actions\Intelligence\Planner;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Classification;
use Laravel\Ai\Classification\Boolean;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Prompts\ClassificationPrompt;
use Symfony\Component\HttpKernel\Exception\HttpException;

function intelligenceProject(): array
{
    return [
        'id' => 1,
        'name' => 'Project Me',
        'key' => 'PM',
        'version' => 3,
        'owner_id' => 1,
        'items' => [
            ['id' => 10, 'number' => 1, 'parent_id' => null, 'title' => 'Map', 'description' => 'The living atlas', 'status' => 'planned', 'related_ids' => [], 'links' => []],
            ['id' => 11, 'number' => 2, 'parent_id' => null, 'title' => 'Chat', 'description' => 'Spec at https://secret.example.com/spec today', 'status' => 'planned', 'related_ids' => [], 'links' => [['label' => 'Spec', 'url' => 'https://secret.example.com/spec']]],
            ['id' => 12, 'number' => 3, 'parent_id' => 10, 'title' => 'Pan and zoom', 'description' => '', 'status' => 'in_progress', 'related_ids' => [], 'links' => []],
        ],
        'decisions' => [
            ['id' => 5, 'item_id' => null, 'text' => 'Keep pasted URLs out of AI requests.'],
            ['id' => 6, 'item_id' => 11, 'text' => 'Chat never stores raw transcripts.'],
        ],
        'questions' => [
            ['id' => 7, 'item_id' => 11, 'text' => 'Should chat support threads?', 'proposal' => ['action' => 'add', 'title' => 'Threads', 'description' => '', 'parent_id' => 11], 'decision_id' => null, 'exchange_id' => 3],
        ],
        'history' => [
            ['id' => 20, 'actor' => 'Ada', 'message' => 'Add chat, see https://history.example.org/a', 'reply' => 'Added chat.', 'item_ids' => [11], 'exchange_id' => 3, 'undoable' => true, 'created_at' => '2026-12-01T10:00:00Z', 'changes' => ['Added Chat']],
            ['id' => 21, 'actor' => 'Ada', 'message' => 'Unrelated exchange', 'reply' => 'Other reply.', 'item_ids' => [], 'exchange_id' => 4, 'undoable' => true, 'created_at' => '2026-12-01T11:00:00Z', 'changes' => []],
        ],
        'members' => [['id' => 1, 'name' => 'Ada', 'email' => 'ada@example.com']],
    ];
}

function expectStatus(int $status, Closure $callback): void
{
    try {
        $callback();
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe($status);

        return;
    }

    test()->fail("Expected an HTTP {$status} exception.");
}

it('plans a new project from a brief without sending urls', function () {
    Planner::fake([[
        'name' => 'Project Me',
        'reply' => 'I drew the map and chat.',
        'operations' => [
            ['action' => 'add', 'temp_id' => -1, 'title' => 'Map', 'description' => '', 'parent_id' => null],
            ['action' => 'add', 'temp_id' => -2, 'title' => 'Pan and zoom', 'description' => '', 'parent_id' => -1],
            ['action' => 'link', 'item_id' => -1, 'label' => 'Brief', 'url' => '[url-1]'],
            ['action' => 'add', 'temp_id' => -6, 'title' => 'Pinch', 'description' => '', 'parent_id' => -2],
            ['action' => 'add', 'temp_id' => -3, 'title' => 'Orphan', 'description' => '', 'parent_id' => 99],
            ['action' => 'add', 'temp_id' => -4, 'title' => 'Forward', 'description' => '', 'parent_id' => -5],
            ['action' => 'undo', 'change_id' => 1],
            ['action' => 'resolve', 'question_id' => 7, 'accept' => true],
        ],
    ]]);

    $result = app(PlanMessage::class)->handle([], 'Plan Project Me: a map and chat. Brief at https://docs.example.com/brief?x=1.');

    expect($result['name'])->toBe('Project Me')
        ->and($result['reply'])->toBe('I drew the map and chat.')
        ->and($result['operations'])->toBe([
            ['action' => 'add', 'temp_id' => -1, 'title' => 'Map', 'description' => '', 'parent_id' => null],
            ['action' => 'add', 'temp_id' => -2, 'title' => 'Pan and zoom', 'description' => '', 'parent_id' => -1],
            ['action' => 'link', 'item_id' => -1, 'label' => 'Brief', 'url' => 'https://docs.example.com/brief?x=1'],
            ['action' => 'add', 'temp_id' => -6, 'title' => 'Pinch', 'description' => '', 'parent_id' => -2],
        ]);

    Planner::assertPrompted(fn (AgentPrompt $prompt): bool => ! str_contains($prompt->prompt, 'example.com')
        && str_contains($prompt->prompt, '[url-1]')
        && str_contains($prompt->prompt, '"mode":"new_project"'));
});

it('sends compact redacted context with the conversation and the open question', function () {
    Planner::fake(function (string $prompt): array {
        $context = json_decode($prompt, true);
        $chat = collect($context['project']['items'])->firstWhere('id', 11);
        preg_match('~\[url-\d+\]~', $chat['description'], $match);

        return [
            'name' => 'Ignored',
            'reply' => 'See [url-9] and https://made.up/x for threads.',
            'operations' => [
                ['action' => 'add', 'temp_id' => -1, 'title' => 'Threads', 'description' => '', 'parent_id' => 11],
                ['action' => 'edit', 'item_id' => 11, 'title' => null, 'description' => "Spec at {$match[0]} today, with threads"],
                ['action' => 'link', 'item_id' => 11, 'label' => 'Spec again', 'url' => $match[0]],
                ['action' => 'rule', 'item_id' => null, 'text' => 'Threads stay flat.', 'decision_id' => 5],
                ['action' => 'ask', 'item_id' => 11, 'text' => 'Which threads?'],
            ],
        ];
    });

    $result = app(PlanMessage::class)->handle(intelligenceProject(), 'Yes, add threads', itemId: 11, exchangeId: 3, questionId: 7);

    expect($result['name'])->toBe('Project Me')
        ->and($result['reply'])->toBe('See the link and the link for threads.')
        ->and($result['operations'])->toBe([
            ['action' => 'add', 'temp_id' => -1, 'title' => 'Threads', 'description' => '', 'parent_id' => 11],
            ['action' => 'edit', 'item_id' => 11, 'title' => 'Chat', 'description' => 'Spec at https://secret.example.com/spec today, with threads'],
            ['action' => 'rule', 'item_id' => null, 'text' => 'Threads stay flat.', 'decision_id' => 5],
            ['action' => 'ask', 'item_id' => 11, 'text' => 'Which threads?', 'proposal' => null, 'decision_id' => null],
        ]);

    Planner::assertPrompted(function (AgentPrompt $prompt): bool {
        $context = json_decode($prompt->prompt, true);

        return ! str_contains($prompt->prompt, 'example.com')
            && ! str_contains($prompt->prompt, 'example.org')
            && ! str_contains($prompt->prompt, '"kind"')
            && ! str_contains($prompt->prompt, 'ada@example.com')
            && $context['focus_item_id'] === 11
            && $context['answering_question']['id'] === 7
            && $context['conversation'] === [['actor' => 'Ada', 'message' => 'Add chat, see [url-2]', 'reply' => 'Added chat.']]
            && count($context['project']['rules']) === 2
            && $context['project']['items'][1]['links'] === ['Spec'];
    });
});

it('lets the SDK select the chat model when no override is set', function (?string $override, string $expected) {
    config([
        'ai.providers.openai.models.text.default' => 'sdk-text-default',
        'atlas.planner.model' => $override,
    ]);
    Planner::fake([['reply' => 'This is Project Me.', 'operations' => []]]);

    app(PlanMessage::class)->handle(intelligenceProject(), 'What is the project name?');

    Planner::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->model === $expected);
})->with([
    'unset' => [null, 'sdk-text-default'],
    'empty' => ['', 'sdk-text-default'],
    'explicit override' => ['custom-chat-model', 'custom-chat-model'],
]);

it('turns planner failures into retryable errors', function () {
    Planner::fake(fn () => throw ProviderOverloadedException::forProvider('openai'));

    expectStatus(503, fn () => app(PlanMessage::class)->handle([], 'Plan a map'));
});

it('rejects an unreadable plan as a provider failure', function () {
    Planner::fake([['reply' => 'No operations key']]);

    expectStatus(503, fn () => app(PlanMessage::class)->handle([], 'Plan a map'));
});

it('rejects an empty message', function () {
    Planner::fake();

    expect(fn () => app(PlanMessage::class)->handle([], '   '))->toThrow(ValidationException::class);

    Planner::assertNeverPrompted();
});

it('lets exact actions through without calling the checker', function () {
    fakeChangeChecks();

    $operations = [
        ['action' => 'status', 'item_id' => 12, 'status' => 'done'],
        ['action' => 'link', 'item_id' => 12, 'label' => 'Docs', 'url' => 'https://docs.example.com'],
        ['action' => 'relate', 'item_id' => 12, 'related_id' => 11],
        ['action' => 'rule', 'item_id' => null, 'text' => 'Ship weekly.', 'decision_id' => null],
        ['action' => 'archive', 'item_id' => 12],
    ];

    expect(app(CheckChanges::class)->handle(intelligenceProject(), $operations))->toBe($operations);

    Classification::assertNothingClassified();
});

it('checks an addition with Laravel AI’s default classifier without an OpenAI key', function () {
    config([
        'atlas.checker.provider' => null,
        'ai.providers.openai.key' => null,
        'ai.providers.typesafe.key' => 'classification-key',
    ]);

    $url = 'https://api.typesafe.ai/v1/systemone';
    Http::preventStrayRequests()->fake([
        $url => Http::response(['answers' => ['c0_clear' => ['type' => 'noul', 'noul' => 0.95]]]),
    ]);

    $operation = ['action' => 'add', 'temp_id' => -1, 'title' => 'Keyboard shortcuts'];
    expect(app(CheckChanges::class)->handle([], [$operation]))->toBe([$operation]);

    Http::assertSent(fn (Request $request): bool => $request->url() === $url
        && $request->hasHeader('Authorization', 'Bearer classification-key')
        && $request['questions']['c0_clear']['type'] === 'noul');
});

it('can opt into OpenAI Decisions for change checks', function () {
    config([
        'atlas.checker.provider' => 'openai',
        'ai.providers.openai.key' => 'test-key',
        'ai.providers.openai.url' => 'https://api.openai.com/v1',
        'ai.providers.openai.models.classification.default' => 'sdk-classification-default',
        'ai.providers.typesafe.key' => null,
    ]);

    $url = 'https://api.openai.com/v1/decisions';
    Http::preventStrayRequests()->fake([
        $url => Http::response([
            'answers' => [['type' => 'predicate', 'name' => 'c0_clear', 'probability' => 0.95]],
        ]),
    ]);

    $operation = ['action' => 'add', 'temp_id' => -1, 'title' => 'Keyboard shortcuts'];

    expect(app(CheckChanges::class)->handle([], [$operation]))->toBe([$operation]);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === $url
        && $request->hasHeader('Authorization', 'Bearer test-key')
        && $request['model'] === 'sdk-classification-default'
        && $request['questions'][0]['type'] === 'predicate'
        && $request['questions'][0]['name'] === 'c0_clear');
});

it('holds a conflicting addition and its dependents while independent work passes', function () {
    fakeChangeChecks(['c0_rule_d6' => 0.92]);

    $operations = [
        ['action' => 'add', 'temp_id' => -1, 'title' => 'Transcript archive', 'description' => 'Keep every raw chat transcript', 'parent_id' => 11],
        ['action' => 'add', 'temp_id' => -2, 'title' => 'Index transcripts', 'description' => '', 'parent_id' => -1],
        ['action' => 'status', 'item_id' => -2, 'status' => 'in_progress'],
        ['action' => 'add', 'temp_id' => -3, 'title' => 'Keyboard shortcuts', 'description' => '', 'parent_id' => 10],
    ];

    $result = app(CheckChanges::class)->handle(intelligenceProject(), $operations);

    expect($result)->toHaveCount(4)
        ->and($result[0])->toMatchArray(['action' => 'ask', 'item_id' => 11, 'proposal' => $operations[0], 'decision_id' => 6])
        ->and($result[0]['text'])->toContain('Chat never stores raw transcripts.')
        ->and($result[1])->toMatchArray(['action' => 'ask', 'item_id' => null, 'proposal' => $operations[1], 'decision_id' => null])
        ->and($result[1]['text'])->toContain('Transcript archive')
        ->and($result[2])->toMatchArray(['action' => 'ask', 'proposal' => $operations[2]])
        ->and($result[3])->toBe($operations[3]);

    Classification::assertClassified(function (ClassificationPrompt $prompt): bool {
        $payload = json_encode([$prompt->state, array_map(fn ($q) => $q->toArray(), $prompt->questions)]);

        return ! str_contains($payload, 'example.com')
            && $prompt->questions['c0_rule_d6'] instanceof Boolean
            && isset($prompt->questions['c0_rule_d5'], $prompt->state['project']['rules']['d6']);
    });
});

it('asks about duplicates and misplaced work', function () {
    fakeChangeChecks([
        'c0_dup_i12' => 0.9,
        'c1_fits' => 0.1,
        'c1_parent' => 'i10',
    ]);

    $operations = [
        ['action' => 'add', 'temp_id' => -1, 'title' => 'Zoom and pan the map', 'description' => '', 'parent_id' => 10],
        ['action' => 'add', 'temp_id' => -2, 'title' => 'Zoom presets', 'description' => '', 'parent_id' => 11],
        ['action' => 'add', 'temp_id' => -3, 'title' => 'Pan and Zoom!', 'description' => '', 'parent_id' => 10],
        ['action' => 'move', 'item_id' => 12, 'parent_id' => 11],
    ];

    $result = app(CheckChanges::class)->handle(intelligenceProject(), $operations);

    expect($result[0])->toMatchArray(['action' => 'ask', 'item_id' => 10, 'proposal' => $operations[0]])
        ->and($result[0]['text'])->toContain('#3 “Pan and zoom”')
        ->and($result[1])->toMatchArray(['action' => 'ask', 'item_id' => 11, 'proposal' => [...$operations[1], 'parent_id' => 10]])
        ->and($result[1]['text'])->toContain('“Map”')
        ->and($result[2])->toMatchArray(['action' => 'ask', 'proposal' => $operations[2]])
        ->and($result[2]['text'])->toContain('repeats #3')
        ->and($result[3])->toBe($operations[3]);

    Classification::assertNotClassified(fn (ClassificationPrompt $prompt): bool => $prompt->asks('c2_clear'));
});

it('turns checker failures into retryable errors', function () {
    Classification::fake(fn () => throw ProviderConnectionException::forProvider('openai'));

    expectStatus(503, fn () => app(CheckChanges::class)->handle(intelligenceProject(), [
        ['action' => 'add', 'temp_id' => -1, 'title' => 'Minimap', 'description' => '', 'parent_id' => 10],
    ]));
});

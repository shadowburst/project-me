<?php

namespace App\Actions\Intelligence;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Step;
use Throwable;

/**
 * Turns one chat message into a reply and proposed operations.
 *
 * The planner never sees raw URLs. It cannot propose resolve or undo. The
 * caller must still pass the operations through CheckChanges and the
 * application's own access, scope and structure validation.
 */
final class PlanMessage
{
    /**
     * @param  array<string, mixed>  $project  Project read model, or [] for a first brief.
     * @return array{name: string, reply: string, operations: list<array<string, mixed>>}
     */
    public function handle(array $project, string $message, ?int $itemId = null, ?int $exchangeId = null, ?int $questionId = null): array
    {
        $message = trim($message);

        if ($message === '') {
            throw ValidationException::withMessages(['message' => 'Write a message first.']);
        }

        $creating = $project === [];
        $index = new ProjectIndex($project);
        $redactor = new UrlRedactor;

        // Redact the message first: only its placeholders may become links.
        $safeMessage = $redactor->redact($message);
        $provided = $redactor->placeholders();

        $context = $creating
            ? ['mode' => 'new_project', 'message' => $safeMessage]
            : $this->context($project, $index, $safeMessage, $itemId, $exchangeId, $questionId);

        $plan = $this->ask($redactor->redactValue($context));

        return [
            'name' => $creating ? $this->projectName($plan, $message, $redactor) : (string) ($project['name'] ?? ''),
            'reply' => $this->reply($plan, $redactor),
            'operations' => $this->operations($plan['operations'], $index, $redactor, $provided),
        ];
    }

    /**
     * @param  array<string, mixed>  $project
     * @return array<string, mixed>
     */
    private function context(array $project, ProjectIndex $index, string $message, ?int $itemId, ?int $exchangeId, ?int $questionId): array
    {
        $focus = $itemId !== null && $index->has($itemId) ? $itemId : null;
        $selected = $this->selectItems($index, $message, $focus);

        $items = array_map(fn (array $item): array => $this->compactItem(
            $item,
            (int) $item['id'] === $focus
                ? (int) config('atlas.context.focus_description_chars', 2000)
                : (int) config('atlas.context.description_chars', 240),
        ), $selected);

        $context = [
            'mode' => 'existing_project',
            'project' => ['name' => (string) ($project['name'] ?? ''), 'items' => array_values($items)],
        ];

        if (($omitted = count($index->items) - count($selected)) > 0) {
            $context['project']['omitted_items'] = $omitted;
        }

        $rules = array_map(fn (array $decision): array => [
            'id' => (int) $decision['id'],
            'item_id' => isset($decision['item_id']) ? (int) $decision['item_id'] : null,
            'text' => Str::limit((string) $decision['text'], 400),
        ], array_values($index->decisions));

        if ($rules !== []) {
            $context['project']['rules'] = $rules;
        }

        $questions = array_map(fn (array $question): array => [
            'id' => (int) $question['id'],
            'item_id' => isset($question['item_id']) ? (int) $question['item_id'] : null,
            'text' => Str::limit((string) $question['text'], 300),
        ], array_slice(array_values($index->questions), 0, (int) config('atlas.context.open_questions', 30)));

        if ($questions !== []) {
            $context['project']['open_questions'] = $questions;
        }

        if ($focus !== null) {
            $context['focus_item_id'] = $focus;
        }

        if ($exchangeId !== null && ($conversation = $this->conversation($project, $exchangeId)) !== []) {
            $context['conversation'] = $conversation;
        }

        if ($questionId !== null && isset($index->questions[$questionId])) {
            $question = $index->questions[$questionId];
            $context['answering_question'] = [
                'id' => $questionId,
                'item_id' => isset($question['item_id']) ? (int) $question['item_id'] : null,
                'text' => Str::limit((string) $question['text'], 600),
                // Kind is internal: the planner never sees it.
                'proposal' => is_array($question['proposal'] ?? null) ? array_diff_key($question['proposal'], ['kind' => true]) : null,
            ];
        }

        $context['message'] = $message;

        return $context;
    }

    /**
     * Keep the whole map when it is small. Otherwise keep the structure, the
     * focus neighbourhood and the items that share words with the message.
     *
     * @return array<int, array<string, mixed>>
     */
    private function selectItems(ProjectIndex $index, string $message, ?int $focus): array
    {
        $max = (int) config('atlas.context.max_items', 300);

        if (count($index->items) <= $max) {
            return $index->items;
        }

        $near = [];

        if ($focus !== null) {
            $parent = $index->parentOf($focus);
            $near = array_flip([$focus, ...$index->ancestors($focus)]);

            foreach ($index->items as $id => $item) {
                $itemParent = $item['parent_id'] ?? null;

                if ($itemParent !== null && ((int) $itemParent === $focus || (int) $itemParent === $parent)) {
                    $near[$id] = true;
                }
            }
        }

        $words = ProjectIndex::tokens($message);
        $parents = array_flip(array_filter(array_map(fn (array $item) => $item['parent_id'] ?? null, $index->items), fn ($id) => $id !== null));
        $scores = [];

        foreach ($index->items as $id => $item) {
            $scores[$id] = (isset($near[$id]) ? 1000 : 0)
                + (($item['parent_id'] ?? null) === null ? 500 : 0)
                + (isset($parents[$id]) ? 100 : 0)
                + 20 * count(array_intersect($words, ProjectIndex::tokens((string) ($item['title'] ?? ''))));
        }

        arsort($scores);
        $keep = array_slice(array_keys($scores), 0, $max);

        return array_intersect_key($index->items, array_flip($keep));
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function compactItem(array $item, int $descriptionChars): array
    {
        $out = [
            'id' => (int) $item['id'],
            'number' => (int) ($item['number'] ?? 0),
            'parent_id' => isset($item['parent_id']) ? (int) $item['parent_id'] : null,
            'title' => Str::limit((string) ($item['title'] ?? ''), 200),
            'status' => (string) ($item['status'] ?? 'planned'),
        ];

        $description = trim((string) ($item['description'] ?? ''));

        if ($description !== '') {
            $out['description'] = Str::limit($description, $descriptionChars);
        }

        if (! empty($item['related_ids'])) {
            $out['related_ids'] = array_map('intval', $item['related_ids']);
        }

        if (! empty($item['links'])) {
            // Labels only: the planner never needs the stored references.
            $out['links'] = array_values(array_map(fn (array $link): string => Str::limit((string) ($link['label'] ?? ''), 80), $item['links']));
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $project
     * @return list<array<string, string>>
     */
    private function conversation(array $project, int $exchangeId): array
    {
        $entries = array_values(array_filter(
            $project['history'] ?? [],
            fn (array $entry): bool => isset($entry['exchange_id']) && (int) $entry['exchange_id'] === $exchangeId,
        ));

        usort($entries, fn (array $a, array $b): int => [(string) ($a['created_at'] ?? ''), (int) ($a['id'] ?? 0)] <=> [(string) ($b['created_at'] ?? ''), (int) ($b['id'] ?? 0)]);

        return array_map(fn (array $entry): array => [
            'actor' => (string) ($entry['actor'] ?? ''),
            'message' => Str::limit((string) ($entry['message'] ?? ''), 600),
            'reply' => Str::limit((string) ($entry['reply'] ?? ''), 600),
        ], array_slice($entries, -1 * (int) config('atlas.context.history_entries', 6)));
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{name?: mixed, reply?: mixed, operations: array<int, mixed>}
     */
    private function ask(array $context): array
    {
        abort_if(! Planner::isFaked() && blank(config('ai.providers.openai.key')), 503, 'Set OPENAI_API_KEY to use project chat.');
        $prompt = (string) json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        try {
            $response = Planner::make()->prompt($prompt);
        } catch (AiException|ConnectionException|RequestException $e) {
            $this->unavailable($e);
        }

        $finish = $response->steps->last() instanceof Step ? $response->steps->last()->finishReason : null;

        if ($finish === FinishReason::Length) {
            throw ValidationException::withMessages(['message' => 'This message needs too large a plan. Split it into smaller messages.']);
        }

        if ($finish === FinishReason::ContentFilter) {
            throw ValidationException::withMessages(['message' => 'Project chat cannot help with this message.']);
        }

        $plan = $response->toArray();

        if (! is_array($plan['operations'] ?? null)) {
            Log::warning('Atlas planner returned an unreadable plan.');

            abort(503, 'Project chat returned an unreadable answer. Try again.');
        }

        return $plan;
    }

    private function unavailable(Throwable $e): never
    {
        Log::warning('Atlas planner failed.', ['exception' => $e::class]);

        abort(503, 'Project chat is unavailable. Try again.');
    }

    /** @param  array<string, mixed>  $plan */
    private function projectName(array $plan, string $message, UrlRedactor $redactor): string
    {
        $name = $this->clean($plan['name'] ?? '', $redactor, 80);

        if ($name !== '') {
            return $name;
        }

        $firstLine = $redactor->strip(Str::before($message, "\n"));

        return Str::limit($firstLine !== '' ? $firstLine : 'New project', 60);
    }

    /** @param  array<string, mixed>  $plan */
    private function reply(array $plan, UrlRedactor $redactor): string
    {
        $reply = $this->clean($plan['reply'] ?? '', $redactor, 2000);

        return $reply !== '' ? $reply : 'I have no change to propose.';
    }

    /**
     * Keep only well-formed operations whose references resolve, in order.
     *
     * @param  array<int, mixed>  $raw
     * @param  list<string>  $provided
     * @return list<array<string, mixed>>
     */
    private function operations(array $raw, ProjectIndex $index, UrlRedactor $redactor, array $provided): array
    {
        $operations = [];
        /** @var array<int, array<string, mixed>> $temps */
        $temps = [];

        $floor = -1;

        foreach ($raw as $op) {
            if (is_array($op) && is_int($op['temp_id'] ?? null)) {
                $floor = min($floor, $op['temp_id'] - 1);
            }
        }

        if (count($raw) > config('atlas.context.max_operations')) {
            throw ValidationException::withMessages(['message' => 'Split this plan into smaller messages.']);
        }

        foreach ($raw as $op) {
            if (! is_array($op)) {
                continue;
            }

            $normalized = $this->operation($op, $index, $redactor, $provided, $temps, $floor);

            if ($normalized !== null) {
                $operations[] = $normalized;
            }
        }

        return $operations;
    }

    /**
     * @param  array<string, mixed>  $op
     * @param  list<string>  $provided
     * @param  array<int, array<string, mixed>>  $temps
     * @return array<string, mixed>|null
     */
    private function operation(array $op, ProjectIndex $index, UrlRedactor $redactor, array $provided, array &$temps, int &$floor): ?array
    {
        $ref = fn (mixed $value): int|false => $this->ref($value, $index, $temps);

        switch ($op['action'] ?? null) {
            case 'add':
                // Kind is internal: keep a valid one, else every new item is a concept.
                $kind = in_array($op['kind'] ?? null, ['concept', 'task'], true) ? $op['kind'] : 'concept';
                $title = $this->clean($op['title'] ?? '', $redactor, 200);
                $parent = ($op['parent_id'] ?? null) === null ? null : $ref($op['parent_id']);

                if ($title === '' || $parent === false) {
                    return null;
                }

                $temp = $op['temp_id'] ?? null;

                if (! is_int($temp) || $temp >= 0 || isset($temps[$temp])) {
                    $temp = $floor--;
                }

                $add = [
                    'action' => 'add',
                    'temp_id' => $temp,
                    'kind' => $kind,
                    'title' => $title,
                    'description' => $this->clean($op['description'] ?? '', $redactor, 5000),
                    'parent_id' => $parent,
                ];

                $temps[$temp] = $add;

                return $add;

            case 'edit':
                $item = $ref($op['item_id'] ?? null);

                if ($item === false) {
                    return null;
                }

                $current = $item > 0 ? $index->item($item) : $temps[$item];
                $currentTitle = (string) ($current['title'] ?? '');
                $currentDescription = (string) ($current['description'] ?? '');

                // URLs that were already in this item's own text may come back.
                $restore = $item > 0 ? $redactor->placeholdersIn($currentTitle.' '.$currentDescription) : [];

                $title = ($op['title'] ?? null) === null ? $currentTitle : $this->clean($op['title'], $redactor, 200, $restore);
                $description = ($op['description'] ?? null) === null ? $currentDescription : $this->clean($op['description'], $redactor, 5000, $restore);

                if ($title === '') {
                    $title = $currentTitle;
                }

                if ($title === $currentTitle && $description === $currentDescription) {
                    return null;
                }

                return ['action' => 'edit', 'item_id' => $item, 'title' => $title, 'description' => $description];

            case 'move':
                $item = $ref($op['item_id'] ?? null);
                $parent = ($op['parent_id'] ?? null) === null ? null : $ref($op['parent_id']);

                if ($item === false || $parent === false || $parent === $item) {
                    return null;
                }

                return ['action' => 'move', 'item_id' => $item, 'parent_id' => $parent];

            case 'status':
                $item = $ref($op['item_id'] ?? null);
                $status = $op['status'] ?? null;

                if ($item === false || ! in_array($status, ['planned', 'in_progress', 'done'], true)) {
                    return null;
                }

                return ['action' => 'status', 'item_id' => $item, 'status' => $status];

            case 'relate':
                $item = $ref($op['item_id'] ?? null);
                $related = $ref($op['related_id'] ?? null);

                if ($item === false || $related === false || $item === $related) {
                    return null;
                }

                return ['action' => 'relate', 'item_id' => $item, 'related_id' => $related];

            case 'link':
                $item = $ref($op['item_id'] ?? null);
                $url = $redactor->linkUrl((string) ($op['url'] ?? ''), $provided);

                if ($item === false || $url === null) {
                    return null;
                }

                $label = $this->clean($op['label'] ?? '', $redactor, 120);

                return [
                    'action' => 'link',
                    'item_id' => $item,
                    'label' => $label !== '' ? $label : (string) parse_url($url, PHP_URL_HOST),
                    'url' => $url,
                ];

            case 'archive':
                $item = $ref($op['item_id'] ?? null);

                return is_int($item) && $item > 0 ? ['action' => 'archive', 'item_id' => $item] : null;

            case 'rule':
                $item = ($op['item_id'] ?? null) === null ? null : $ref($op['item_id']);
                $text = $this->clean($op['text'] ?? '', $redactor, 500);
                $decision = $op['decision_id'] ?? null;

                if ($item === false || (is_int($item) && $item < 0) || $text === '') {
                    return null;
                }

                if ($decision !== null && (! is_int($decision) || ! isset($index->decisions[$decision]))) {
                    $decision = null;
                }

                return ['action' => 'rule', 'item_id' => $item, 'text' => $text, 'decision_id' => $decision];

            case 'ask':
                $item = ($op['item_id'] ?? null) === null ? null : $ref($op['item_id']);
                $text = $this->clean($op['text'] ?? '', $redactor, 500);

                if ($text === '') {
                    return null;
                }

                return [
                    'action' => 'ask',
                    'item_id' => is_int($item) && $item > 0 ? $item : null,
                    'text' => $text,
                    'proposal' => null,
                    'decision_id' => null,
                ];

            default:
                // resolve, undo and unknown actions are never accepted from the planner.
                return null;
        }
    }

    /**
     * An existing item id, or an earlier temporary id of this batch.
     *
     * @param  array<int, array<string, mixed>>  $temps
     */
    private function ref(mixed $value, ProjectIndex $index, array $temps): int|false
    {
        if (! is_int($value)) {
            return false;
        }

        if ($value > 0) {
            return $index->has($value) ? $value : false;
        }

        return isset($temps[$value]) ? $value : false;
    }

    /** @param  list<string>  $restore */
    private function clean(mixed $value, UrlRedactor $redactor, int $limit, array $restore = []): string
    {
        if (! is_string($value)) {
            return '';
        }

        return Str::limit(trim($redactor->scrub($value, $restore)), $limit, '…');
    }
}

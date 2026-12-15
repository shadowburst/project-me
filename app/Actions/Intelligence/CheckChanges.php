<?php

namespace App\Actions\Intelligence;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Ai\Classification;
use Laravel\Ai\Classification\Boolean;
use Laravel\Ai\Classification\Choice;
use Laravel\Ai\Contracts\Question;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Responses\Data\BooleanAnswer;
use Laravel\Ai\Responses\Data\ChoiceAnswer;
use Throwable;

/**
 * Checks proposed operations with TypeSafe Jev before they are applied.
 *
 * Additions, edits and moves are checked for conflicts with the relevant
 * rules, near duplicates, placement and clarity. Exact actions (status,
 * link, relate, rule, archive, resolve, undo, ask) skip the checks.
 * A held change becomes an `ask` operation with the change as proposal.
 * Later changes that use the temp_id of a held addition are held too.
 */
final class CheckChanges
{
    private const CHECKED = ['add', 'edit', 'move'];

    /** @var array<string, Question> */
    private array $questions = [];

    /** @var array<string, mixed> */
    private array $state = [];

    private ProjectIndex $index;

    /** @var array<int, int> temp_id => operation position */
    private array $batch = [];

    /** @var list<array<string, mixed>> */
    private array $operations = [];

    /**
     * @param  array<string, mixed>  $project  Project read model.
     * @param  array<int, array<string, mixed>>  $operations
     * @return list<array<string, mixed>>
     */
    public function handle(array $project, array $operations): array
    {
        $operations = $this->operations = array_values($operations);
        $this->index = new ProjectIndex($project);
        $this->questions = [];
        $this->state = ['project' => ['items' => [], 'rules' => []], 'changes' => []];
        $this->batch = [];

        foreach ($operations as $n => $op) {
            if (($op['action'] ?? null) === 'add' && is_int($op['temp_id'] ?? null)) {
                $this->batch[$op['temp_id']] = $n;
            }
        }

        $plans = [];

        foreach ($operations as $n => $op) {
            if (in_array($op['action'] ?? null, self::CHECKED, true)) {
                $plans[$n] = $this->plan($n, $op, $operations);
            }
        }

        $answers = $this->questions === [] ? [] : $this->classify();

        return $this->decide($operations, $plans, $answers);
    }

    /**
     * Prepare the Jev questions for one operation.
     *
     * @param  array<string, mixed>  $op
     * @param  list<array<string, mixed>>  $operations
     * @return array<string, mixed>|null
     */
    private function plan(int $n, array $op, array $operations): ?array
    {
        $key = 'c'.$n;
        $action = $op['action'];
        $item = is_int($op['item_id'] ?? null) ? $op['item_id'] : null;
        $parent = is_int($op['parent_id'] ?? null) ? $op['parent_id'] : null;

        if ($action !== 'add' && ($item === null || ! $this->index->has($item))) {
            return null; // New or unknown items: the application validates structure.
        }

        $current = $item !== null ? $this->index->item($item) : null;
        $title = $action === 'add'
            ? (string) ($op['title'] ?? '')
            : (string) ($op['title'] ?? $current['title'] ?? '');
        $description = $action === 'add'
            ? (string) ($op['description'] ?? '')
            : (string) ($op['description'] ?? $current['description'] ?? '');

        $titleChanged = $action === 'add'
            || ($action === 'edit' && ProjectIndex::normalize($title) !== ProjectIndex::normalize((string) ($current['title'] ?? '')));

        if ($action === 'edit' && ! $titleChanged && $description === (string) ($current['description'] ?? '')) {
            return null;
        }

        $plan = ['title' => $title, 'rules' => [], 'duplicates' => [], 'exact' => null, 'fits' => null, 'parent' => null, 'options' => [], 'clear' => null];

        if ($titleChanged && ($exact = $this->exactDuplicate($n, $title, $item, $operations)) !== null) {
            $plan['exact'] = $exact;

            if (! $this->index->decisions) {
                return $plan;
            }
        }

        $this->state['changes'][$key] = match ($action) {
            'add' => [
                'change' => 'add a new item',
                'title' => Str::limit($title, 200),
                'description' => Str::limit($description, 400),
                'parent' => $this->label($parent),
            ],
            'edit' => [
                'change' => 'edit an item',
                'item' => $this->label($item),
                'new_title' => Str::limit($title, 200),
                'new_description' => Str::limit($description, 400),
            ],
            'move' => [
                'change' => 'move an item',
                'item' => $this->label($item),
                'new_parent' => $this->label($parent),
            ],
            default => throw new InvalidArgumentException('Unknown change to check.'),
        };

        if ($titleChanged && $plan['exact'] === null) {
            $plan['clear'] = $this->question("{$key}_clear", new Boolean(
                "The title in `changes.{$key}` names one specific, understandable piece of the project",
                [
                    'true' => 'A teammate can tell what the item is about and where it belongs',
                    'false' => 'The title is vague, contradictory, or could mean several different things',
                ],
            ));

            $exclude = $item !== null ? [$item] : [];
            $limit = (int) config('atlas.context.duplicate_candidates', 6);

            foreach ($this->index->similar($title.' '.$description, $exclude, $limit) as $candidate) {
                $label = $this->label($candidate);
                $plan['duplicates'][$this->question("{$key}_dup_i{$candidate}", new Boolean(
                    "After `changes.{$key}`, the project would hold the same idea twice: the changed or new item and {$label}",
                    [
                        'true' => 'Both describe the same work or idea, possibly in other words',
                        'false' => 'They are different ideas, even if related or in the same area',
                    ],
                ))] = $candidate;
            }
        }

        if ($plan['exact'] === null && in_array($action, ['add', 'move'], true) && $parent !== null) {
            $plan['fits'] = $this->question("{$key}_fits", new Boolean(
                "In `changes.{$key}`, the item belongs under its proposed parent",
                [
                    'true' => 'The item is a part of, a detail of, or a step toward the parent idea',
                    'false' => 'The item belongs to a different idea or branch of the project',
                ],
            ));

            $options = $this->parentOptions($title, $item, $n, $operations);

            if (count($options) >= 2) {
                $plan['options'] = array_map(fn (array $option): ?int => $option['ref'], $options);
                $plan['parent'] = $this->question("{$key}_parent", new Choice(
                    "Which parent fits the item in `changes.{$key}` best",
                    array_map(fn (array $option): string => $option['description'], $options),
                ));
            }
        }

        $scope = array_values(array_filter([$item, $this->nearestExisting($parent)], is_int(...)));

        foreach ($this->index->rulesFor($scope, (int) config('atlas.context.rules_per_change', 12)) as $rule) {
            $ruleKey = 'd'.$rule['id'];
            $this->state['project']['rules'][$ruleKey] = [
                'text' => Str::limit((string) $rule['text'], 300),
                'scope' => isset($rule['item_id']) ? $this->label((int) $rule['item_id']) : 'whole project',
            ];

            $plan['rules'][$this->question("{$key}_rule_{$ruleKey}", new Boolean(
                "`changes.{$key}` goes against `project.rules.{$ruleKey}`",
                [
                    'true' => 'Applying the change would break the rule or do what the rule forbids',
                    'false' => 'The change follows the rule, or the rule does not apply to it',
                ],
            ))] = (int) $rule['id'];
        }

        return $plan;
    }

    /**
     * @param  list<array<string, mixed>>  $operations
     * @param  array<int, array<string, mixed>|null>  $plans
     * @param  array<string, BooleanAnswer|ChoiceAnswer>  $answers
     * @return list<array<string, mixed>>
     */
    private function decide(array $operations, array $plans, array $answers): array
    {
        $held = []; // temp_id => title
        $result = [];

        foreach ($operations as $n => $op) {
            $waitsFor = $this->heldReference($op, $held);

            $ask = match (true) {
                $waitsFor !== null => [
                    'text' => 'This change waits for the answer about “'.$waitsFor.'”: '.$this->describe($op, $operations),
                    'proposal' => $op,
                    'decision_id' => null,
                ],
                isset($plans[$n]) => $this->issue($op, $plans[$n], $answers, $operations),
                default => null,
            };

            if ($ask === null) {
                $result[] = $op;

                continue;
            }

            $result[] = [
                'action' => 'ask',
                'item_id' => $this->askItem($op),
                'text' => $ask['text'],
                'proposal' => $ask['proposal'],
                'decision_id' => $ask['decision_id'],
            ];

            if (($op['action'] ?? null) === 'add' && is_int($op['temp_id'] ?? null)) {
                $held[$op['temp_id']] = (string) ($op['title'] ?? '');
            }
        }

        return $result;
    }

    /**
     * The first reason to hold the operation, in priority order.
     *
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $plan
     * @param  array<string, BooleanAnswer|ChoiceAnswer>  $answers
     * @param  list<array<string, mixed>>  $operations
     * @return array{text: string, proposal: array<string, mixed>|null, decision_id: int|null}|null
     */
    private function issue(array $op, array $plan, array $answers, array $operations): ?array
    {
        $thresholds = config('atlas.checker.thresholds');
        $title = $this->quote($plan['title']);
        $change = $this->describe($op, $operations);

        [$ruleQuestion, $conflict] = $this->strongest($plan['rules'], $answers);

        if ($ruleQuestion !== null && $conflict >= (float) $thresholds['conflict']) {
            $decision = $plan['rules'][$ruleQuestion];

            return [
                'text' => "{$change} — it may go against the rule “".Str::limit((string) $this->index->decisions[$decision]['text'], 200).'”. Revise the request or propose a replacement rule.',
                'proposal' => $op,
                'decision_id' => $decision,
            ];
        }

        if ($plan['exact'] !== null) {
            return [
                'text' => "{$change} — it repeats {$this->name($plan['exact'], $operations)}. Apply it anyway?",
                'proposal' => $op,
                'decision_id' => null,
            ];
        }

        [$duplicateQuestion, $duplicate] = $this->strongest($plan['duplicates'], $answers);

        if ($duplicateQuestion !== null && $duplicate >= (float) $thresholds['duplicate']) {
            return [
                'text' => "{$change} — it looks like a duplicate of {$this->name($plan['duplicates'][$duplicateQuestion], $operations)}. Apply it anyway?",
                'proposal' => $op,
                'decision_id' => null,
            ];
        }

        if ($plan['fits'] !== null && $this->probability($answers[$plan['fits']]) < (float) $thresholds['placement']) {
            $suggested = $this->suggestedParent($op, $plan, $answers);

            if ($suggested !== false) {
                return [
                    'text' => "{$title} may fit better under {$this->name($suggested, $operations)} than under {$this->name($op['parent_id'] ?? null, $operations)}. Place it there?",
                    'proposal' => [...$op, 'parent_id' => $suggested],
                    'decision_id' => null,
                ];
            }

            return [
                'text' => "{$change} — {$title} does not seem to belong under {$this->name($op['parent_id'] ?? null, $operations)}. Apply it anyway?",
                'proposal' => $op,
                'decision_id' => null,
            ];
        }

        if ($plan['clear'] !== null && $this->probability($answers[$plan['clear']]) < (float) $thresholds['clarity']) {
            return [
                'text' => "{$change} — {$title} is unclear. What exactly should it cover?",
                'proposal' => $op,
                'decision_id' => null,
            ];
        }

        return null;
    }

    /**
     * An existing parent (or null for top level) that Jev prefers with confidence, else false.
     *
     * @param  array<string, mixed>  $op
     * @param  array<string, mixed>  $plan
     * @param  array<string, BooleanAnswer|ChoiceAnswer>  $answers
     */
    private function suggestedParent(array $op, array $plan, array $answers): int|null|false
    {
        $answer = $plan['parent'] !== null ? $answers[$plan['parent']] : null;

        if (! $answer instanceof ChoiceAnswer || ! array_key_exists($answer->choice, $plan['options'])) {
            return false;
        }

        $confidence = $answer->confidence ?? $answer->probabilityOf($answer->choice);
        $suggested = $plan['options'][$answer->choice];
        $proposed = $op['parent_id'] ?? null;
        $current = ($op['action'] ?? null) === 'move' ? $this->index->parentOf((int) $op['item_id']) : false;

        if ($confidence < (float) config('atlas.checker.thresholds.suggestion')
            || $suggested === $proposed
            || $suggested === $current
            || (is_int($suggested) && $suggested < 0)) {
            return false;
        }

        return $suggested;
    }

    /**
     * @param  array<string, int>  $questions  question key => id
     * @param  array<string, BooleanAnswer|ChoiceAnswer>  $answers
     * @return array{0: string|null, 1: float}
     */
    private function strongest(array $questions, array $answers): array
    {
        $best = [null, 0.0];

        foreach (array_keys($questions) as $question) {
            $probability = $this->probability($answers[$question]);

            if ($best[0] === null || $probability > $best[1]) {
                $best = [$question, $probability];
            }
        }

        return $best;
    }

    private function probability(BooleanAnswer|ChoiceAnswer $answer): float
    {
        return $answer instanceof BooleanAnswer ? $answer->probability : 0.0;
    }

    /**
     * Ask every question in as few System One requests as the budget allows.
     *
     * @return array<string, BooleanAnswer|ChoiceAnswer>
     */
    private function classify(): array
    {
        abort_if(! Classification::isFaked() && blank(config('ai.providers.typesafe.key')), 503, 'Set TYPESAFE_API_KEY to check map changes.');
        $redactor = new UrlRedactor;
        $state = $redactor->redactValue($this->state);
        $answers = [];

        foreach (array_chunk($this->questions, max(1, (int) config('atlas.checker.max_questions', 150)), true) as $chunk) {
            $questions = [];

            foreach ($chunk as $key => $question) {
                $questions[$key] = $question instanceof Choice
                    ? new Choice($question->instructions, $redactor->redactValue($question->options))
                    : $question;
            }

            try {
                $response = Classification::of($state)
                    ->questions($questions)
                    ->timeout((int) config('atlas.checker.timeout', 20))
                    ->classify(config('atlas.checker.provider', 'typesafe'), config('atlas.checker.model'));

                foreach ($questions as $key => $question) {
                    $answer = $response->answer($key);

                    if (! ($question instanceof Choice ? $answer instanceof ChoiceAnswer : $answer instanceof BooleanAnswer)) {
                        throw new InvalidArgumentException("Unexpected answer type for [{$key}].");
                    }

                    $answers[$key] = $answer;
                }
            } catch (AiException|ConnectionException|RequestException|InvalidArgumentException $e) {
                $this->unavailable($e);
            }
        }

        return $answers;
    }

    private function unavailable(Throwable $e): never
    {
        Log::warning('Atlas change check failed.', ['exception' => $e::class]);

        abort(503, 'The change check is unavailable. Try again.');
    }

    private function question(string $key, Boolean|Choice $question): string
    {
        $this->questions[$key] = $question;

        return $key;
    }

    /**
     * Candidate parents for a Choice, keyed by option name.
     *
     * @param  list<array<string, mixed>>  $operations
     * @return array<string, array{ref: int|null, description: string}>
     */
    private function parentOptions(string $title, ?int $item, int $n, array $operations): array
    {
        // Any item can be a parent, whatever its internal kind.
        $candidates = array_values(array_filter(
            array_keys($this->index->items),
            fn (int $id): bool => $item === null || ! $this->index->isWithin($id, $item),
        ));

        $max = (int) config('atlas.context.parent_options', 120);

        if (count($candidates) > $max) {
            $similar = array_values(array_intersect($this->index->similar($title, [], count($candidates)), $candidates));
            $candidates = array_slice(array_values(array_unique([...$similar, ...$candidates])), 0, $max);
        }

        $options = ['top' => ['ref' => null, 'description' => 'Top level: a new main branch of the project']];

        foreach ($candidates as $id) {
            $candidate = $this->index->item($id);
            $options['i'.$id] = [
                'ref' => $id,
                'description' => Str::limit(trim(($candidate['title'] ?? '').': '.($candidate['description'] ?? ''), ': '), 160),
            ];
        }

        foreach ($operations as $k => $other) {
            if ($k < $n && ($other['action'] ?? null) === 'add' && is_int($other['temp_id'] ?? null)) {
                $options['c'.$k] = ['ref' => $other['temp_id'], 'description' => Str::limit('New: '.($other['title'] ?? ''), 160)];
            }
        }

        return $options;
    }

    /**
     * An exact copy by normalized title: an existing item id or an earlier temp_id.
     *
     * @param  list<array<string, mixed>>  $operations
     */
    private function exactDuplicate(int $n, string $title, ?int $item, array $operations): ?int
    {
        $normalized = ProjectIndex::normalize($title);

        if ($normalized === '') {
            return null;
        }

        foreach ($this->index->items as $id => $existing) {
            if ($id !== $item && ProjectIndex::normalize((string) ($existing['title'] ?? '')) === $normalized) {
                return $id;
            }
        }

        foreach ($operations as $k => $other) {
            if ($k < $n && ($other['action'] ?? null) === 'add' && is_int($other['temp_id'] ?? null)
                && ProjectIndex::normalize((string) ($other['title'] ?? '')) === $normalized) {
                return $other['temp_id'];
            }
        }

        return null;
    }

    /**
     * The nearest existing ancestor for a parent reference that may be a temp_id.
     */
    private function nearestExisting(?int $parent): ?int
    {
        $seen = [];

        while ($parent !== null && $parent < 0 && isset($this->batch[$parent]) && ! isset($seen[$parent])) {
            $seen[$parent] = true;
            $parent = $this->operationParent($this->batch[$parent]);
        }

        return $parent !== null && $parent > 0 && $this->index->has($parent) ? $parent : null;
    }

    private function operationParent(int $position): ?int
    {
        $parent = $this->operations[$position]['parent_id'] ?? null;

        return is_int($parent) ? $parent : null;
    }

    /**
     * Reference to an item for the Jev state; adds the item to the state.
     */
    private function label(?int $id): string
    {
        if ($id === null) {
            return 'top level';
        }

        if ($id < 0) {
            return isset($this->batch[$id]) ? '`changes.c'.$this->batch[$id].'`' : 'a new item';
        }

        $item = $this->index->item($id);

        if ($item === null) {
            return 'an unknown item';
        }

        $this->state['project']['items']['i'.$id] ??= array_filter([
            'title' => Str::limit((string) ($item['title'] ?? ''), 200),
            'description' => Str::limit(trim((string) ($item['description'] ?? '')), 160) ?: null,
            'parent' => isset($item['parent_id']) ? 'i'.(int) $item['parent_id'] : null,
        ], fn (mixed $value): bool => $value !== null);

        return '`project.items.i'.$id.'`';
    }

    /**
     * @param  array<string, mixed>  $op
     * @param  array<int, string>  $held
     */
    private function heldReference(array $op, array $held): ?string
    {
        foreach (['parent_id', 'item_id', 'related_id'] as $field) {
            $value = $op[$field] ?? null;

            if (is_int($value) && $value < 0 && isset($held[$value])) {
                return $held[$value];
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $op */
    private function askItem(array $op): ?int
    {
        $candidate = match ($op['action'] ?? null) {
            'add' => $op['parent_id'] ?? null,
            default => $op['item_id'] ?? null,
        };

        return is_int($candidate) && $candidate > 0 && $this->index->has($candidate) ? $candidate : null;
    }

    /**
     * Human-readable summary of an operation for a question.
     *
     * @param  array<string, mixed>  $op
     * @param  list<array<string, mixed>>  $operations
     */
    private function describe(array $op, array $operations): string
    {
        $item = $op['item_id'] ?? null;

        return match ($op['action'] ?? null) {
            'add' => 'Add '.$this->quote((string) ($op['title'] ?? ''))
                .' under '.$this->name($op['parent_id'] ?? null, $operations),
            'edit' => 'Edit '.$this->name($item, $operations).(isset($op['title']) ? ' to '.$this->quote((string) $op['title']) : ''),
            'move' => 'Move '.$this->name($item, $operations).' under '.$this->name($op['parent_id'] ?? null, $operations),
            'status' => 'Set '.$this->name($item, $operations).' to '.str_replace('_', ' ', (string) ($op['status'] ?? '')),
            'relate' => 'Relate '.$this->name($item, $operations).' to '.$this->name($op['related_id'] ?? null, $operations),
            'link' => 'Add the reference '.$this->quote((string) ($op['label'] ?? '')).' to '.$this->name($item, $operations),
            'archive' => 'Archive '.$this->name($item, $operations),
            'rule' => 'Keep the rule '.$this->quote((string) ($op['text'] ?? '')),
            default => 'Apply this change',
        };
    }

    /** @param  list<array<string, mixed>>  $operations */
    private function name(mixed $id, array $operations): string
    {
        if ($id === null) {
            return 'the top level';
        }

        if (is_int($id) && $id < 0) {
            foreach ($operations as $op) {
                if (($op['temp_id'] ?? null) === $id) {
                    return 'the new '.$this->quote((string) ($op['title'] ?? ''));
                }
            }

            return 'a new item';
        }

        $item = is_int($id) ? $this->index->item($id) : null;

        return $item === null ? 'an unknown item' : '#'.($item['number'] ?? $id).' '.$this->quote((string) ($item['title'] ?? ''));
    }

    private function quote(string $text): string
    {
        return '“'.Str::limit($text, 80).'”';
    }
}

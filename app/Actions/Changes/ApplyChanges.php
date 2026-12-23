<?php

namespace App\Actions\Changes;

use App\Models\Change;
use App\Models\Decision;
use App\Models\Item;
use App\Models\Project;
use App\Models\Question;
use App\Models\User;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Applies already checked operations to a project as one atomic, versioned change.
 */
class ApplyChanges
{
    private const array ACTIONS = ['add', 'edit', 'move', 'status', 'relate', 'link', 'archive', 'rule', 'ask', 'undo'];

    /** Fields that undo restores, per tracked record type. */
    private const array FIELDS = [
        'item' => ['parent_id', 'title', 'description', 'status', 'related_ids', 'links', 'archived_at'],
        'decision' => ['item_id', 'text', 'retired_at'],
        'question' => ['closed_at', 'proposal'],
    ];

    /** The field that hides a record from the live project. */
    private const array REMOVED = ['item' => 'archived_at', 'decision' => 'retired_at', 'question' => 'closed_at'];

    private const array MODELS = ['item' => Item::class, 'decision' => Decision::class, 'question' => Question::class];

    private Project $project;

    private CarbonInterface $now;

    private int $exchangeId;

    /** @var array{item: array<int, Item>, decision: array<int, Decision>, question: array<int, Question>} All project records, keyed by id. */
    private array $models;

    /** @var array<int, int> temp_id => item id */
    private array $temp = [];

    /** @var array<string, array{type: string, id: int, before: array<string, mixed>|null}> */
    private array $records = [];

    /** @var list<int> */
    private array $itemIds = [];

    /** @var list<string> */
    private array $lines = [];

    /**
     * @param  list<array<string, mixed>>  $operations
     * @return array{message: string, item_ids: list<int>, change_id: int|null, exchange_id: int|null}
     */
    public function handle(User $actor, Project $project, int $version, array $operations, string $message, string $reply, ?int $exchangeId = null, ?int $questionId = null): array
    {
        $this->now = now()->startOfSecond();
        $this->temp = $this->records = $this->itemIds = $this->lines = [];

        $receipt = DB::transaction(function () use ($actor, $project, $version, $operations, $message, $reply, $exchangeId, $questionId) {
            // Check access under the project lock so a removed member cannot write after removal.
            $this->project = Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();
            $this->project->authorizeMember($actor);
            abort_if((int) $this->project->version !== $version, 409, 'The project changed. Reload it and try again.');

            if ($exchangeId !== null && ! Change::query()->where('project_id', $project->id)->whereKey($exchangeId)->exists()) {
                throw ValidationException::withMessages(['exchange_id' => 'This conversation is not part of the project.']);
            }

            $this->models = [
                'item' => Item::query()->where('project_id', $project->id)->get()->keyBy('id')->all(),
                'decision' => Decision::query()->where('project_id', $project->id)->get()->keyBy('id')->all(),
                'question' => Question::query()->where('project_id', $project->id)->get()->keyBy('id')->all(),
            ];

            if (in_array('undo', array_column($operations, 'action'), true)) {
                return $this->undo($actor, $operations, $reply, $exchangeId, $questionId);
            }

            $change = Change::create([
                'project_id' => $project->id,
                'user_id' => $actor->id,
                'message' => $message,
                'reply' => $reply,
                'exchange_id' => $exchangeId,
                'item_ids' => [],
                'changes' => [],
                'undoable' => false,
                'undo_data' => null,
            ]);
            $this->exchangeId = $exchangeId ?? $change->id;

            if ($questionId !== null) {
                $this->closeQuestion($questionId);
            }

            // Reserve PostgreSQL IDs so a whole branch, including its parents, fits in one insert.
            $count = count(array_filter($operations, fn ($op) => ($op['action'] ?? null) === 'add'));
            $ids = $count ? DB::select("select nextval(pg_get_serial_sequence('items', 'id')) as id from generate_series(1, ?)", [$count]) : [];
            $pending = [];
            $index = 0;
            foreach ($operations as $operation) {
                Validator::make($operation, $this->rules($operation['action'] ?? null))->validate();
                if ($operation['action'] === 'add') {
                    $item = $this->add($operation, $ids[$index++]->id);
                    $pending[$item->id] = $item;

                    continue;
                }
                // Include links between new nodes in the insert instead of two updates per link.
                if ($operation['action'] === 'relate') {
                    $this->relate($operation, $pending);

                    continue;
                }
                if ($pending) {
                    Item::insert(array_map(fn (Item $item) => $item->getAttributes(), $pending));
                    $pending = [];
                }
                $this->apply($operation);
            }
            if ($pending) {
                Item::insert(array_map(fn (Item $item) => $item->getAttributes(), $pending));
            }
            if ($questionId !== null && isset($operations[0]['batch']) && $this->temp) {
                $this->resolveReferences($operations[0]);
            }

            $this->checkStructure();
            $records = $this->finishRecords();

            $itemIds = array_values(array_unique($this->itemIds));
            $change->update([
                // A direct action has no typed message: its history entry names the change itself.
                'message' => $message !== '' ? $message : $this->summary(),
                'exchange_id' => $this->exchangeId,
                'item_ids' => $itemIds,
                'changes' => $this->lines,
                'undoable' => $records !== [],
                'undo_data' => $records === [] ? null : ['records' => $records],
            ]);

            $this->project->version = (int) $this->project->version + 1;
            $this->project->save();

            return [
                'message' => $reply,
                'item_ids' => $itemIds,
                'change_id' => $change->id,
                'exchange_id' => $this->exchangeId,
            ];
        });

        $project->setRawAttributes($this->project->getAttributes(), true);

        return $receipt;
    }

    /** @param array<string, mixed> $op */
    private function apply(array $op): void
    {
        match ($op['action']) {
            'edit' => $this->edit($op),
            'move' => $this->move($op),
            'status' => $this->status($op),
            'link' => $this->link($op),
            'archive' => $this->archive($op),
            'rule' => $this->rule($op),
            'ask' => $this->ask($op),
            default => $this->invalid('Unknown action.'),
        };
    }

    /** @return array<string, mixed> */
    private function rules(mixed $action): array
    {
        $ref = ['required', 'integer'];
        $optionalRef = ['nullable', 'integer'];
        $title = ['required', 'string', 'max:255'];
        $text = ['nullable', 'string', 'max:10000'];

        return match ($action) {
            'add' => ['title' => $title, 'description' => $text, 'parent_id' => $optionalRef, 'temp_id' => ['nullable', 'integer', 'lt:0']],
            'edit' => ['item_id' => $ref, 'title' => ['sometimes', ...$title], 'description' => ['sometimes', ...$text]],
            'move' => ['item_id' => $ref, 'parent_id' => ['present', ...$optionalRef]],
            'status' => ['item_id' => $ref, 'status' => ['required', Rule::in(['planned', 'in_progress', 'done'])]],
            'relate' => ['item_id' => $ref, 'related_id' => $ref],
            'link' => ['item_id' => $ref, 'label' => $title, 'url' => ['required', 'string', 'max:8192', 'url:https']],
            'archive' => ['item_id' => $ref],
            'rule' => ['item_id' => $optionalRef, 'text' => ['required', 'string', 'max:2000'], 'decision_id' => $optionalRef],
            'ask' => ['item_id' => $optionalRef, 'text' => ['required', 'string', 'max:5000'], 'proposal' => ['nullable', 'array'], 'proposal.action' => ['required_with:proposal', 'string'], 'decision_id' => $optionalRef],
            'undo' => ['change_id' => $ref],
            default => ['action' => ['required', Rule::in(self::ACTIONS)]],
        };
    }

    /** @param array<string, mixed> $op */
    private function add(array $op, int $id): Item
    {
        $parent = isset($op['parent_id']) ? $this->item($op['parent_id'], 'parent_id') : null;
        $number = (int) $this->project->next_number;
        $this->project->next_number = $number + 1;

        $item = new Item([
            'id' => $id,
            'created_at' => $this->now,
            'updated_at' => $this->now,
            'project_id' => $this->project->id,
            'number' => $number,
            'parent_id' => $parent?->id,
            'title' => $op['title'],
            'description' => $op['description'] ?? '',
            'status' => 'planned',
            'related_ids' => [],
            'links' => [],
            'archived_at' => null,
        ]);
        $item->exists = true;
        $item->syncOriginal();
        $this->models['item'][$item->id] = $item;

        if (isset($op['temp_id'])) {
            if (isset($this->temp[$op['temp_id']])) {
                throw ValidationException::withMessages(['temp_id' => "Temporary ID {$op['temp_id']} is used twice."]);
            }
            $this->temp[$op['temp_id']] = $item->id;
        }

        $this->records["item:{$item->id}"] = ['type' => 'item', 'id' => $item->id, 'before' => null];
        $this->itemIds[] = $item->id;
        $this->lines[] = "Added {$this->label($item)}".($parent ? " under {$this->label($parent)}" : ' at the top level');

        return $item;
    }

    /** @param array<string, mixed> $op */
    private function edit(array $op): void
    {
        $item = $this->item($op['item_id']);
        $this->touch($item, 'item');

        if (array_key_exists('title', $op) && $op['title'] !== $item->title) {
            $this->lines[] = "Renamed #{$item->number} from “{$item->title}” to “{$op['title']}”";
            $item->title = $op['title'];
        }
        if (array_key_exists('description', $op) && ($op['description'] ?? '') !== $item->description) {
            $this->lines[] = $this->describeEdit($item, $op['description'] ?? '');
            $item->description = $op['description'] ?? '';
        }

        $item->save();
        $this->itemIds[] = $item->id;
    }

    /** @param array<string, mixed> $op */
    private function move(array $op): void
    {
        $item = $this->item($op['item_id']);
        $parent = $op['parent_id'] === null ? null : $this->item($op['parent_id'], 'parent_id');
        $from = $item->parent_id === null ? null : $this->models['item'][$item->parent_id] ?? null;

        $this->touch($item, 'item');
        $item->update(['parent_id' => $parent?->id]);
        $this->itemIds[] = $item->id;
        $this->lines[] = "Moved {$this->label($item)} from ".($from ? $this->label($from) : 'the top level').' to '.($parent ? $this->label($parent) : 'the top level');
    }

    /** @param array<string, mixed> $op */
    private function status(array $op): void
    {
        $item = $this->item($op['item_id']);
        $this->touch($item, 'item');
        $this->lines[] = "Changed the status of {$this->label($item)} from {$this->statusLabel($item->status)} to {$this->statusLabel($op['status'])}";
        $item->update(['status' => $op['status']]);
        $this->itemIds[] = $item->id;
    }

    /**
     * @param  array<string, mixed>  $op
     * @param  array<int, Item>  $pending
     */
    private function relate(array $op, array $pending): void
    {
        $item = $this->item($op['item_id']);
        $related = $this->item($op['related_id'], 'related_id');

        if ($item->id === $related->id) {
            throw ValidationException::withMessages(['related_id' => 'An item cannot be related to itself.']);
        }

        $this->itemIds[] = $item->id;
        $this->itemIds[] = $related->id;
        $changed = false;

        foreach ([[$item, $related], [$related, $item]] as [$from, $to]) {
            if (! in_array($to->id, $from->related_ids ?? [], true)) {
                $this->touch($from, 'item');
                $from->related_ids = [...($from->related_ids ?? []), $to->id];
                if (! isset($pending[$from->id])) {
                    $from->save();
                }
                $changed = true;
            }
        }

        if ($changed) {
            $this->lines[] = "Related {$this->label($item)} and {$this->label($related)}";
        }
    }

    /** @param array<string, mixed> $op */
    private function link(array $op): void
    {
        $item = $this->item($op['item_id']);
        $this->touch($item, 'item');

        $links = array_values(array_filter($item->links ?? [], fn (array $link) => $link['url'] !== $op['url']));
        $item->update(['links' => [...$links, ['label' => $op['label'], 'url' => $op['url']]]]);
        $this->itemIds[] = $item->id;
        $this->lines[] = "Linked “{$op['label']}” to {$this->label($item)}";
    }

    /**
     * Archives the branch and retires the rules and questions that only apply inside it.
     *
     * @param  array<string, mixed>  $op
     */
    private function archive(array $op): void
    {
        $item = $this->item($op['item_id']);

        $children = [];
        foreach ($this->models['item'] as $node) {
            if ($node->archived_at === null && $node->parent_id !== null) {
                $children[$node->parent_id][] = $node;
            }
        }

        $branch = [$item->id => $item];
        $queue = [$item];
        for ($i = 0; $i < count($queue); $i++) {
            foreach ($children[$queue[$i]->id] ?? [] as $child) {
                if (! isset($branch[$child->id])) {
                    $branch[$child->id] = $child;
                    $queue[] = $child;
                }
            }
        }

        $inBranch = fn (Decision|Question $model) => $model->item_id !== null && isset($branch[$model->item_id]);
        $rules = array_filter($this->models['decision'], fn (Decision $rule) => $rule->retired_at === null && $inBranch($rule));
        $questions = array_filter($this->models['question'], fn (Question $question) => $question->closed_at === null && $inBranch($question));

        $this->hide('item', $branch);
        $this->hide('decision', $rules);
        $this->hide('question', $questions);

        $this->itemIds[] = $item->id;
        $nested = count($branch) - 1;
        $this->lines[] = "Archived {$this->label($item)}".($nested ? " and {$nested} nested ".($nested === 1 ? 'item' : 'items') : '');
        foreach ($rules as $rule) {
            $this->lines[] = "Retired rule “{$rule->text}” with the archived branch";
        }
        foreach ($questions as $question) {
            $this->lines[] = "Closed question “{$question->text}” with the archived branch";
        }
    }

    /** @param array<string, mixed> $op */
    private function rule(array $op): void
    {
        $item = isset($op['item_id']) ? $this->item($op['item_id']) : null;
        $scope = $item ? $this->label($item) : 'the project';

        if (isset($op['decision_id'])) {
            $old = $this->activeDecision($op['decision_id']);
            $this->touch($old, 'decision');
            $old->update(['retired_at' => $this->now]);
            $this->lines[] = "Replaced rule “{$old->text}” with “{$op['text']}” for {$scope}";
        } else {
            $this->lines[] = "Added rule “{$op['text']}” for {$scope}";
        }

        $decision = Decision::create([
            'project_id' => $this->project->id,
            'item_id' => $item?->id,
            'text' => $op['text'],
            'retired_at' => null,
        ]);
        $this->models['decision'][$decision->id] = $decision;
        $this->records["decision:{$decision->id}"] = ['type' => 'decision', 'id' => $decision->id, 'before' => null];

        if ($item) {
            $this->itemIds[] = $item->id;
        }
    }

    /** @param array<string, mixed> $op */
    private function ask(array $op): void
    {
        $item = isset($op['item_id']) ? $this->item($op['item_id']) : null;
        $decision = isset($op['decision_id']) ? $this->activeDecision($op['decision_id']) : null;

        // Temporary IDs from this batch become real IDs so the proposal still works later.
        $proposal = $op['proposal'] ?? null;
        foreach (['item_id', 'parent_id', 'related_id'] as $key) {
            $ref = (int) ($proposal[$key] ?? 0);
            if ($ref < 0 && isset($this->temp[$ref])) {
                $proposal[$key] = $this->temp[$ref];
            } elseif ($ref < 0) {
                $proposal['batch'] ??= $this->project->version;
            }
        }
        if (isset($proposal['temp_id'])) {
            $proposal['batch'] ??= $this->project->version;
        }

        $question = Question::create([
            'project_id' => $this->project->id,
            'item_id' => $item?->id,
            'text' => $op['text'],
            'proposal' => $proposal,
            'decision_id' => $decision?->id,
            'exchange_id' => $this->exchangeId,
            'closed_at' => null,
        ]);
        $this->models['question'][$question->id] = $question;
        // Undo closes the question again, unless someone has resolved it since.
        $this->records["question:{$question->id}"] = ['type' => 'question', 'id' => $question->id, 'before' => null];

        if ($item) {
            $this->itemIds[] = $item->id;
        }
        $this->lines[] = "Opened question: {$op['text']}";
    }

    /** @param array<string, mixed> $accepted */
    private function resolveReferences(array $accepted): void
    {
        $batch = $accepted['batch'] ?? null;
        $ref = $accepted['temp_id'] ?? null;
        if ($batch === null || ! isset($this->temp[$ref])) {
            return;
        }

        foreach ($this->models['question'] as $question) {
            $proposal = $question->proposal;
            if ($question->closed_at || ($proposal['batch'] ?? null) !== $batch) {
                continue;
            }
            foreach (['item_id', 'parent_id', 'related_id'] as $field) {
                if (($proposal[$field] ?? null) === $ref) {
                    $proposal[$field] = $this->temp[$ref];
                }
            }
            if ($proposal !== $question->proposal) {
                $this->touch($question, 'question');
                $question->update(['proposal' => $proposal]);
            }
        }
    }

    /**
     * Returns the records of a change to their state before it, and removes the change
     * from the active history. It adds no history entry: the change row keeps its
     * before and after data and records who undid it. The project version still
     * increases, so stale clients get a conflict and other editors reload.
     *
     * The change is reverted only when every record it touched still matches its
     * result, so later work on other records stays and later work on the same
     * records blocks the undo.
     *
     * @param  list<array<string, mixed>>  $operations
     * @return array{message: string, item_ids: list<int>, change_id: null, exchange_id: null}
     */
    private function undo(User $actor, array $operations, string $reply, ?int $exchangeId, ?int $questionId): array
    {
        if (count($operations) !== 1 || $exchangeId !== null || $questionId !== null) {
            $this->invalid('Undo a change on its own.');
        }
        Validator::make($operations[0], $this->rules('undo'))->validate();

        $change = Change::query()->where('project_id', $this->project->id)->whereKey((int) $operations[0]['change_id'])->first();

        if (! $change?->undoable || $change->undone_at !== null || empty($change->undo_data['records'])) {
            throw ValidationException::withMessages(['change_id' => 'This change cannot be undone.']);
        }

        foreach ($change->undo_data['records'] as $record) {
            $model = $this->models[$record['type']][$record['id']] ?? null;

            if (! $model || $this->snapshot($model, $record['type']) != $record['after']) {
                throw ValidationException::withMessages(['change_id' => 'Later work changed the same records. Undo would overwrite it.']);
            }

            $model->update($record['before']);

            if ($record['type'] === 'item') {
                $this->itemIds[] = $model->id;
            }
        }

        $this->checkStructure();
        $change->update(['undoable' => false, 'undone_at' => $this->now, 'undone_by' => $actor->id]);

        $this->project->version = (int) $this->project->version + 1;
        $this->project->save();

        return [
            'message' => $reply,
            'item_ids' => array_values(array_unique($this->itemIds)),
            'change_id' => null,
            'exchange_id' => null,
        ];
    }

    private function closeQuestion(int $questionId): void
    {
        $question = $this->models['question'][$questionId]
            ?? throw ValidationException::withMessages(['question_id' => 'This question is not part of the project.']);

        abort_if($question->closed_at !== null, 409, 'Someone already resolved this question.');

        $this->touch($question, 'question');
        $question->update(['closed_at' => $this->now]);
        $this->lines[] = "Resolved question: {$question->text}";

        if ($question->item_id) {
            $this->itemIds[] = $question->item_id;
        }
    }

    /**
     * Every active item sits at the top or under another active item, no item
     * contains itself, and live rules and questions only point at active items.
     */
    private function checkStructure(): void
    {
        $items = array_filter($this->models['item'], fn (Item $item) => $item->archived_at === null);

        foreach ($items as $item) {
            $seen = [$item->id => true];
            for ($node = $item; $node->parent_id !== null; $node = $parent) {
                $parent = $items[$node->parent_id] ?? null;
                if (! $parent) {
                    $this->invalid("“{$node->title}” needs an active parent.");
                }
                if (isset($seen[$parent->id])) {
                    $this->invalid("“{$item->title}” cannot be placed inside itself.");
                }
                $seen[$parent->id] = true;
            }
        }

        foreach ($this->models['decision'] as $rule) {
            if ($rule->retired_at === null && $rule->item_id !== null && ! isset($items[$rule->item_id])) {
                $this->invalid("Rule “{$rule->text}” needs an active item.");
            }
        }

        foreach ($this->models['question'] as $question) {
            if ($question->closed_at === null && $question->item_id !== null && ! isset($items[$question->item_id])) {
                $this->invalid("Question “{$question->text}” needs an active item.");
            }
        }
    }

    /** @return list<array{type: string, id: int, before: array<string, mixed>, after: array<string, mixed>}> */
    private function finishRecords(): array
    {
        $records = [];

        foreach ($this->records as $record) {
            $after = $this->snapshot($this->models[$record['type']][$record['id']], $record['type']);
            $before = $record['before'] ?? [...$after, self::REMOVED[$record['type']] => $this->now->format('Y-m-d H:i:s')];

            if ($before != $after) {
                $records[] = [...$record, 'before' => $before, 'after' => $after];
            }
        }

        return $records;
    }

    /**
     * Sets the hiding timestamp on many records with one query.
     *
     * @param  array<int, Model>  $models
     */
    private function hide(string $type, array $models): void
    {
        if ($models === []) {
            return;
        }

        $field = self::REMOVED[$type];
        foreach ($models as $model) {
            $this->touch($model, $type);
            $model->setAttribute($field, $this->now);
            $model->syncOriginalAttribute($field);
        }

        self::MODELS[$type]::query()->whereKey(array_map(fn (Model $model) => $model->getKey(), array_values($models)))->update([$field => $this->now]);
    }

    private function touch(Model $model, string $type): void
    {
        $this->records["{$type}:{$model->getKey()}"] ??= ['type' => $type, 'id' => $model->getKey(), 'before' => $this->snapshot($model, $type)];
    }

    /** @return array<string, mixed> */
    private function snapshot(Model $model, string $type): array
    {
        $state = [];
        foreach (self::FIELDS[$type] as $field) {
            $value = $model->getAttribute($field);
            $state[$field] = $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value;
        }

        return $state;
    }

    /** Resolves a project-local item reference, including negative temporary IDs from this batch. */
    private function item(mixed $ref, string $field = 'item_id'): Item
    {
        $ref = (int) $ref;
        $item = $this->models['item'][$ref < 0 ? ($this->temp[$ref] ?? 0) : $ref] ?? null;

        if (! $item || $item->archived_at !== null) {
            throw ValidationException::withMessages([$field => "Item {$ref} is not an active item in this project."]);
        }

        return $item;
    }

    private function activeDecision(mixed $id): Decision
    {
        $decision = $this->models['decision'][(int) $id] ?? null;

        if (! $decision || $decision->retired_at !== null) {
            throw ValidationException::withMessages(['decision_id' => 'This rule is not active in this project.']);
        }

        return $decision;
    }

    private function summary(): string
    {
        $first = Str::limit($this->lines[0] ?? 'Updated the project', 200);
        $more = count($this->lines) - 1;

        return $first.($more > 0 ? " and {$more} more ".($more === 1 ? 'change' : 'changes') : '');
    }

    private function describeEdit(Item $item, string $description): string
    {
        $short = fn (string $text) => Str::limit(preg_replace('/\s+/', ' ', trim($text)), 160);

        return match (true) {
            $item->description === '' => "Added a description to {$this->label($item)}: “{$short($description)}”",
            $description === '' => "Removed the description of {$this->label($item)} (was “{$short($item->description)}”)",
            default => "Changed the description of {$this->label($item)} from “{$short($item->description)}” to “{$short($description)}”",
        };
    }

    private function statusLabel(string $status): string
    {
        return str_replace('_', ' ', $status);
    }

    private function label(Item $item): string
    {
        return "#{$item->number} “{$item->title}”";
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['operations' => $message]);
    }
}

<?php

namespace App\Actions;

use App\Actions\Changes\ApplyChanges;
use App\Actions\Intelligence\CheckChanges;
use App\Actions\Intelligence\PlanMessage;
use App\Models\Project;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class UpdateProject
{
    public function __construct(
        private GetProjectMap $map,
        private PlanMessage $planner,
        private CheckChanges $check,
        private ApplyChanges $apply,
    ) {}

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public function handle(User $actor, Project $project, int $version, array $input): array
    {
        $action = $input['action'];
        if (in_array($action, ['undo', 'status', 'link', 'relate'], true)) {
            $state = [];
        } else {
            $state = $this->map->handle($actor, $project);
            abort_if($version !== $project->version, 409, 'The map changed. Reload it and try again.');
        }
        $question = null;
        if (isset($input['question_id'])) {
            $question = array_column($state['questions'], null, 'id')[$input['question_id']] ?? null;
            abort_unless($question, 409, 'That question has already been resolved.');
        }

        if ($action === 'resolve') {
            abort_unless($question, 422, 'Select an open question.');
            $operations = $input['accept'] ? $this->confirm($state, $question) : [];
            $message = $question['text'];
            $reply = $input['accept'] ? 'Confirmed.' : 'Dismissed. The existing scope is unchanged.';
            $exchange = $question['exchange_id'];
        } elseif ($action === 'chat') {
            $message = $input['message'];
            $exchange = $question['exchange_id'] ?? $input['exchange_id'] ?? null;
            if ($exchange !== null && ! in_array($exchange, array_column($state['history'], 'exchange_id'), true)) {
                throw ValidationException::withMessages(['exchange_id' => 'Select a conversation from this project.']);
            }
            $plan = $this->planner->handle($state, $message, $input['item_id'] ?? null, $exchange, $question['id'] ?? null);
            $operations = $this->prepare($state, $plan['operations']);
            $reply = $plan['reply'];
            if ($operations === []) {
                $question = null;
            }
        } else {
            $message = ''; // ApplyChanges names the entry after the change itself.
            $reply = match ($action) {
                'undo' => 'Change reversed.',
                'status' => 'Status updated.',
                'link' => 'Reference attached.',
                'relate' => 'Nodes connected.',
                default => 'Map updated.',
            };
            $exchange = null;
            $operations = $action === 'undo' ? [$input] : $this->prepare($state, [$input]);
        }

        return $this->save($actor, $project, $version, $operations, $message, $reply, $exchange, $question['id'] ?? null);
    }

    /**
     * @param  array<string,mixed>  $state
     * @param  list<array<string,mixed>>  $operations
     * @return list<array<string,mixed>>
     */
    public function prepare(array $state, array $operations): array
    {
        foreach ($operations as $operation) {
            abort_unless(in_array($operation['action'] ?? null, ['add', 'edit', 'move', 'status', 'link', 'relate', 'rule', 'archive', 'ask'], true), 422, 'Unknown proposal.');
        }
        $checked = $this->check->handle($state, $operations);
        foreach ($checked as $index => $op) {
            if (($op['proposal']['action'] ?? null) === 'edit') {
                $checked[$index]['proposal']['original'] = $this->editSource($state, $op['proposal']['item_id']);
            }
            if (! in_array($op['action'], ['rule', 'archive'], true)) {
                continue;
            }
            $item = $op['item_id'] ?? null;
            $scope = array_column($state['items'] ?? [], null, 'id')[$item] ?? null;
            $title = $scope['title'] ?? ($item ? 'this branch' : 'the project');
            $question = $op['action'] === 'rule'
                ? 'Confirm this rule for '.$title.': '.$op['text']
                : $this->archiveImpact($state, $item);
            $checked[$index] = ['action' => 'ask', 'item_id' => $item, 'text' => $question, 'decision_id' => $op['decision_id'] ?? null, 'proposal' => $op];
        }

        return $checked;
    }

    /**
     * @param  array<string,mixed>  $state
     * @param  array<string,mixed>  $question
     * @return list<array<string,mixed>>
     */
    private function confirm(array $state, array $question): array
    {
        $proposal = $question['proposal'];
        abort_unless($proposal, 422, 'Reply to this question with a specific change.');
        if ($proposal['action'] === 'archive') {
            $impact = $this->archiveImpact($state, $proposal['item_id']);
            if ($impact !== $question['text']) {
                return [['action' => 'ask', 'text' => $impact, 'item_id' => $proposal['item_id'], 'proposal' => $proposal]];
            }

            return [$proposal];
        }
        if ($proposal['action'] === 'rule') {
            return [$proposal];
        }
        if ($proposal['action'] === 'edit' && ($proposal['original'] ?? null) !== $this->editSource($state, $proposal['item_id'])) {
            throw ValidationException::withMessages(['question' => 'This item changed. Review the latest text and propose a new edit.']);
        }
        if ($question['decision_id'] && in_array($question['decision_id'], array_column($state['decisions'], 'id'), true)) {
            throw ValidationException::withMessages(['question' => 'This rule is still active. Propose a replacement or adjust your request in chat.']);
        }

        foreach (['item_id', 'parent_id', 'related_id'] as $field) {
            abort_if(($proposal[$field] ?? 0) < 0, 422, 'Resolve the earlier addition first, or reply with an existing item.');
        }
        $checked = $this->prepare($state, [$proposal]);
        $review = $checked[0];
        // A second check can find a new issue. Do not ask the same question twice.
        if ($review['action'] === 'ask' && ! $review['decision_id']
            && $review['text'] === $question['text'] && $review['proposal'] == $proposal) {
            return [$proposal];
        }

        return $checked;
    }

    /** @param array<string,mixed> $state */
    private function editSource(array $state, int $item): string
    {
        $source = array_column($state['items'], null, 'id')[$item] ?? null;
        abort_unless($source, 422, 'Select an active item.');

        return hash('sha256', serialize([$source['title'], $source['description']]));
    }

    /** @param array<string,mixed> $state */
    private function archiveImpact(array $state, int $item): string
    {
        $children = [];
        foreach ($state['items'] as $entry) {
            $children[$entry['parent_id']][] = $entry;
        }
        $root = array_column($state['items'], null, 'id')[$item] ?? null;
        abort_unless($root, 422, 'Select an active item.');
        $branch = [$root];
        for ($i = 0; $i < count($branch); $i++) {
            foreach ($children[$branch[$i]['id']] ?? [] as $child) {
                $branch[] = $child;
            }
        }
        $links = collect($branch)->sum(fn ($row) => count($row['links']));
        $rules = count(array_intersect(array_column($state['decisions'], 'item_id'), array_column($branch, 'id')));
        $titles = implode(', ', array_slice(array_column($branch, 'title'), 0, 8));
        if (count($branch) > 8) {
            $titles .= ' and '.(count($branch) - 8).' more items';
        }

        return "Archive $titles? This retires $rules rules and hides $links references. Move any work you want to keep first.";
    }

    /**
     * @param  list<array<string,mixed>>  $operations
     * @return array<string,mixed>
     */
    public function save(User $actor, Project $project, int $version, array $operations, string $message, string $reply, ?int $exchange = null, ?int $question = null): array
    {
        $pending = array_filter($operations, fn ($op) => $op['action'] === 'ask');
        if ($pending) {
            $applied = count($operations) - count($pending);
            $reply = ($applied ? "Applied $applied changes. " : '').implode(' ', array_column($pending, 'text'));
        }
        $receipt = $this->apply->handle($actor, $project, $version, $operations, $message, $reply, $exchange, $question);
        $project->notifyEditors();

        return $receipt;
    }
}

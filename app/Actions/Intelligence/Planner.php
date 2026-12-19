<?php

namespace App\Actions\Intelligence;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Promptable;

/**
 * OpenAI agent that turns one chat message into proposed map operations.
 * Use it only through PlanMessage, which redacts input and checks output.
 */
#[Strict]
final class Planner implements Agent, HasProviderOptions, HasStructuredOutput
{
    use Promptable;

    private const INSTRUCTIONS = <<<'TEXT'
    You plan changes to a shared project map. The input is JSON with the current project and one message from a team member.

    Each item is a node in one tree. Nodes can describe goals, behavior, or how the project works. Any node can sit at the top level (parent_id null) or under another node, and any node can hold children. related_ids are cross-links, not dependencies. Rules are confirmed team decisions with a project scope (item_id null) or a branch scope (item_id).

    Return:
    - name: for mode new_project, a short project name (2 to 5 words) from the brief. Otherwise an empty string.
    - reply: a short answer to the person, in the language of their message (1 to 3 sentences). Say what you propose. In replies and questions, refer to nodes by title, never by ID or number. Answer questions about the project only from the given data, and say when the data does not tell.
    - operations: the changes to propose.

    Rules for operations:
    - Propose only what the person asks for or states explicitly. Do not invent features, items, details or descriptions. Put suggestions and speculation in reply, never in operations.
    - A question or a discussion with no explicit request gets no operations.
    - When the request is unclear, could mean several things, or you cannot tell which item it targets, propose one ask operation instead of guessing.
    - When the request goes against a rule, do not change the map. Propose an ask operation that names the rule.
    - Do not add an item that already exists. Use the existing item.
    - Refer to existing items by id. Give each new item a temp_id of -1, -2, -3 and so on, in order. A later operation can use an earlier temp_id as parent_id or item_id. Never use a temp_id before its add.
    - add: parent_id is any existing item or earlier temp_id, or null for the top level. description is an empty string unless the person gave details.
    - edit: set title or description to null to keep it. Descriptions in the input can be shortened (they end with "..."): never rewrite a shortened description.
    - move: parent_id null moves the item to the top level.
    - status: planned, in_progress or done. A done item does not complete its parent.
    - relate: links two items for reference only.
    - link: url must be exactly one [url-N] placeholder from the message. label is a short name for the reference. Never write a URL or a [url-N] placeholder in any other field.
    - rule: only when the person states a constraint or decision to keep. item_id null for the whole project, else the item of the branch it governs. decision_id is the replaced rule, else null. The team confirms every rule.
    - archive: only when the person asks to remove or archive an existing item.
    - You cannot answer open questions or undo changes. When answering_question is present, the message answers it: propose the operations the answer implies, or none.

    For mode new_project, map the explicit ideas of the brief: its main areas as top-level items and the work it names under them. Keep it small and faithful to the brief.
    TEXT;

    public function instructions(): string
    {
        return self::INSTRUCTIONS;
    }

    public function provider(): string
    {
        return (string) config('atlas.planner.provider', 'openai');
    }

    public function model(): ?string
    {
        return config('atlas.planner.model') ?: null;
    }

    public function timeout(): int
    {
        return (int) config('atlas.planner.timeout', 60);
    }

    public function maxTokens(): int
    {
        return (int) config('atlas.planner.max_output_tokens', 6000);
    }

    /** @return array<string, mixed> */
    public function providerOptions(Lab|string $provider): array
    {
        $driver = $provider instanceof Lab ? $provider->value : $provider;

        if ($driver !== 'openai') {
            return [];
        }

        $effort = config('atlas.planner.reasoning_effort');

        return array_filter([
            'store' => false,
            'reasoning' => filled($effort) ? ['effort' => (string) $effort] : null,
        ], fn (mixed $value): bool => $value !== null);
    }

    public function schema(JsonSchema $schema): array
    {
        $id = fn () => $schema->integer()->required();
        $nullableId = fn () => $schema->integer()->nullable()->required();
        $text = fn () => $schema->string()->required();
        $action = fn (string $name) => $schema->string()->enum([$name])->required();

        $operation = $schema->anyOf([
            $schema->object([
                'action' => $action('add'),
                'temp_id' => $id(),
                'title' => $text(),
                'description' => $text(),
                'parent_id' => $nullableId(),
            ]),
            $schema->object([
                'action' => $action('edit'),
                'item_id' => $id(),
                'title' => $schema->string()->nullable()->required(),
                'description' => $schema->string()->nullable()->required(),
            ]),
            $schema->object([
                'action' => $action('move'),
                'item_id' => $id(),
                'parent_id' => $nullableId(),
            ]),
            $schema->object([
                'action' => $action('status'),
                'item_id' => $id(),
                'status' => $schema->string()->enum(['planned', 'in_progress', 'done'])->required(),
            ]),
            $schema->object([
                'action' => $action('relate'),
                'item_id' => $id(),
                'related_id' => $id(),
            ]),
            $schema->object([
                'action' => $action('link'),
                'item_id' => $id(),
                'label' => $text(),
                'url' => $text(),
            ]),
            $schema->object([
                'action' => $action('archive'),
                'item_id' => $id(),
            ]),
            $schema->object([
                'action' => $action('rule'),
                'item_id' => $nullableId(),
                'text' => $text(),
                'decision_id' => $nullableId(),
            ]),
            $schema->object([
                'action' => $action('ask'),
                'item_id' => $nullableId(),
                'text' => $text(),
            ]),
        ]);

        return [
            'name' => $text(),
            'reply' => $text(),
            'operations' => $schema->array()->items($operation)->required(),
        ];
    }
}

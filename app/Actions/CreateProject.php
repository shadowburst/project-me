<?php

namespace App\Actions;

use App\Actions\Intelligence\PlanMessage;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreateProject
{
    public function __construct(private PlanMessage $planner, private UpdateProject $update) {}

    /** @return array{Project,array<string,mixed>} */
    public function handle(User $actor, string $brief, bool $example = false, bool $large = false): array
    {
        $plan = match (true) {
            $example && $large => $this->metro(),
            $example => $this->example(),
            default => $this->planner->handle([], $brief),
        };
        $name = Str::limit(trim($plan['name']) ?: 'New project', 120, '');
        $prefix = strtoupper(substr(preg_replace('/[^a-zA-Z]/', '', Str::ascii($name)) ?: 'PM', 0, 3));
        $key = $prefix.'-'.strtoupper(Str::random(4));
        $operations = $example ? $plan['operations'] : $this->update->prepare([], $plan['operations']);

        return DB::transaction(function () use ($actor, $name, $key, $brief, $plan, $operations) {
            $project = Project::create(['owner_id' => $actor->id, 'name' => $name, 'key' => $key]);
            $receipt = $this->update->save($actor, $project, 0, $operations, $brief, $plan['reply']);
            $actor->last_project_id = $project->id;
            $actor->save();

            return [$project, $receipt];
        });
    }

    /** @return array{operations:list<array<string,mixed>>,reply:string,name:string} */
    private function metro(): array
    {
        $lines = ['Harbor', 'Orchard', 'Museum', 'Crescent', 'Lakeside', 'Summit', 'Airport', 'River', 'University', 'Garden', 'Market', 'Coastal'];
        $stops = ['Quay', 'Gate', 'Park', 'Square', 'Heights', 'Bridge', 'Exchange', 'Road', 'Village', 'Terminal'];
        $systems = ['Platforms', 'Signaling', 'Accessibility', 'Passenger information'];
        $tasks = ['Survey', 'Design review', 'Installation', 'Acceptance test'];
        $operations = [];
        $add = function (string $title, ?int $parent, string $description) use (&$operations): int {
            $id = -count($operations) - 1;
            $operations[] = ['action' => 'add', 'temp_id' => $id, 'parent_id' => $parent, 'title' => $title, 'description' => $description];

            return $id;
        };
        $connect = function (int $a, int $b) use (&$operations): void {
            $operations[] = ['action' => 'relate', 'item_id' => $a, 'related_id' => $b];
        };

        $interchanges = [];
        foreach ($lines as $line) {
            $route = $add("$line line", null, "Upgrade ten stations on the $line line.");
            $previous = [];
            foreach ($stops as $stop) {
                $station = $add("$line $stop", $route, "Coordinate all four work packages at $line $stop.");
                if (isset($interchanges[$stop])) {
                    $connect($station, $interchanges[$stop]);
                }
                $interchanges[$stop] = $station;
                $trades = [];
                foreach ($systems as $system) {
                    $package = $add($system, $station, "$system upgrade at $line $stop.");
                    foreach ($tasks as $task) {
                        $work = $add($task, $package, "$task for ".strtolower($system)." at $line $stop.");
                        // Coordinate each phase across consecutive stations and trades.
                        if (isset($previous[$system][$task])) {
                            $connect($work, $previous[$system][$task]);
                        }
                        if (isset($trades[$task])) {
                            $connect($work, $trades[$task]);
                        }
                        $previous[$system][$task] = $trades[$task] = $work;
                    }
                }
            }
        }

        return ['name' => 'Harbor Metro', 'reply' => 'Explore 12 lines, 120 stations and their connected work packages.', 'operations' => $operations];
    }

    /** @return array{operations:list<array<string,mixed>>,reply:string,name:string} */
    private function example(): array
    {
        // Title => [description, [child title => child description]]. Titles stay stable for existing links.
        $branches = [
            'Living atlas' => ['One shared map of the project. Each node can hold more detail underneath it.', [
                'Zoom into detail' => 'Select a node to see its description, rules, references and branches.',
                'Find related ideas' => 'Related nodes stay linked across branches, so connected work is one step away.',
                'Test keyboard navigation' => 'Move through the map, select nodes and zoom with the keyboard alone.',
            ]],
            'AI conversations' => ['Describe a change in plain words. The map updates, and anything unclear becomes a question.', [
                'Project briefs' => 'A short brief becomes a first map that only holds the ideas the brief names.',
                'Follow-up questions' => 'Unclear or risky requests wait as open questions that anyone on the team can answer.',
                'Check duplicate ideas' => 'A new node that repeats an existing one waits for a teammate to confirm it.',
            ]],
            'Decisions' => ['Rules the team agrees on. They apply to the whole project or to one branch.', [
                'Branch rules' => 'A rule on a node covers that node and everything under it.',
                'Resolve conflicts' => 'A change that goes against a rule waits until the team revises it or replaces the rule.',
                'Confirm a rule' => 'Each new rule needs one more confirmation before it applies.',
            ]],
            'Team access' => ['Only invited people can open a project and change it.', [
                'Email sign-in' => 'Sign in with a one-time link sent by email. No password to remember.',
                'Private projects' => 'A project is visible only to its owner and the people they invite.',
                'Invite an editor' => 'The owner invites a teammate by email and can remove them later.',
            ]],
            'Change history' => ['Every change is recorded with who made it and when.', [
                'Decision timeline' => 'Read how rules were added, replaced and retired over time.',
                'Safe undo' => 'Undo reverses a change only when no later work depends on it.',
                'Review a replacement' => 'History shows each replaced rule next to the rule that replaced it.',
            ]],
            'Connected work' => ['References to work that lives in other tools, attached to the nodes they belong to.', [
                'GitHub pull requests' => 'Attach a pull request to the node it delivers.',
                'OneDrive documents' => 'Keep specs and designs next to the ideas they describe.',
                'Attach a reference' => 'Add any HTTPS link with a short label to a node.',
            ]],
        ];
        $operations = [];
        foreach ($branches as $title => [$description, $children]) {
            $parent = -count($operations) - 1;
            $operations[] = ['action' => 'add', 'title' => $title, 'description' => $description, 'temp_id' => $parent, 'parent_id' => null];
            foreach ($children as $child => $detail) {
                $operations[] = ['action' => 'add', 'title' => $child, 'description' => $detail, 'parent_id' => $parent];
            }
        }

        return ['name' => 'Project Me', 'reply' => 'Created the Project Me example. Select a node to explore it.', 'operations' => $operations];
    }
}

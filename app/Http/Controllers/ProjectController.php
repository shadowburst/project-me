<?php

namespace App\Http\Controllers;

use App\Actions\CreateProject;
use App\Actions\GetProjectMap;
use App\Actions\UpdateProject;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProjectController extends Controller
{
    public function __construct(private GetProjectMap $map) {}

    public function show(Request $request, ?Project $project = null): Response
    {
        /** @var User|null $actor */
        $actor = $request->user();
        $projects = [];
        $state = null;
        if ($actor) {
            $projects = Project::forUser($actor)->orderByDesc('updated_at')->get();
            $project ??= $projects->find($actor->last_project_id) ?? $projects->first();
            if ($project) {
                $state = $this->map->opening($actor, $project, $request->integer('item'));
                if ($actor->last_project_id !== $project->id) {
                    $actor->last_project_id = $project->id;
                    $actor->save();
                }
            }
            $projects = $projects->map->only('id', 'name', 'key');
        }

        return Inertia::render('atlas', [
            'project' => $state,
            'projects' => $projects,
            'focus' => array_column($state['items'] ?? [], 'id', 'number')[$request->integer('item')] ?? null,
            'login_error' => $request->session()->get('login_error'),
        ]);
    }

    public function map(Request $request, Project $project): JsonResponse|StreamedResponse
    {
        if ($request->integer('since', -1) === $project->version) {
            $project->authorizeMember($request->user());

            return response()->json(null, 204)->header('Cache-Control', 'private, no-store');
        }

        if ($request->prefers(['application/json', 'application/x-ndjson']) === 'application/x-ndjson') {
            $project->authorizeMember($request->user());
            abort_if($request->integer('version') !== $project->version, 409);

            return response()->stream(function () use ($project) {
                yield from $this->map->stream($project);
            }, headers: ['Content-Type' => 'application/x-ndjson', 'Cache-Control' => 'private, no-store']);
        }

        return response()->json($this->map->handle($request->user(), $project))->header('Cache-Control', 'private, no-store');
    }

    public function versions(Request $request, Project $project, int $item): JsonResponse
    {
        return response()->json($this->map->versions($request->user(), $project, $item))->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, CreateProject $create): JsonResponse
    {
        $input = $request->validate([
            'message' => 'required_unless:example,true|string|max:16000',
            'example' => 'sometimes|boolean',
            'large' => 'sometimes|boolean|prohibited_unless:example,true',
        ]);
        [$project,$receipt] = $create->handle($request->user(), $input['message'] ?? 'Explore Project Me', $request->boolean('example'), $request->boolean('large'));

        return response()->json(['project' => $this->map->handle($request->user(), $project->refresh()), 'receipt' => $receipt], 201);
    }

    public function update(Request $request, Project $project, UpdateProject $update): JsonResponse
    {
        $action = $request->routeIs('projects.chat') ? 'chat' : $request->input('action');
        $fields = match ($action) {
            'chat' => ['message' => 'required|string|max:16000', 'item_id' => 'nullable|integer|min:1', 'exchange_id' => 'nullable|integer|min:1', 'question_id' => 'nullable|integer|min:1'],
            'add' => ['title' => 'required|string|max:180', 'description' => 'nullable|string|max:5000', 'parent_id' => 'nullable|integer|min:1'],
            'edit' => ['item_id' => 'required|integer|min:1', 'title' => 'required|string|max:180', 'description' => 'nullable|string|max:5000'],
            'move' => ['item_id' => 'required|integer|min:1', 'parent_id' => 'present|nullable|integer|min:1'],
            'status' => ['item_id' => 'required|integer|min:1', 'status' => 'required|in:planned,in_progress,done'],
            'link' => ['item_id' => 'required|integer|min:1', 'label' => 'required|string|max:255', 'url' => 'required|string|url:https|max:8192'],
            'relate' => ['item_id' => 'required|integer|min:1', 'related_id' => 'required|integer|min:1'],
            'rule' => ['item_id' => 'nullable|integer|min:1', 'text' => 'required|string|max:2000', 'decision_id' => 'nullable|integer|min:1'],
            'archive' => ['item_id' => 'required|integer|min:1'],
            'resolve' => ['question_id' => 'required|integer|min:1', 'accept' => 'required|boolean'],
            'undo' => ['change_id' => 'required|integer|min:1'],
            default => abort(422, 'Unknown action.'),
        };
        $input = $request->validate(['version' => 'required|integer|min:0', ...$fields]);
        $version = (int) $input['version'];
        unset($input['version']);
        foreach ($input as $key => $value) {
            if (str_ends_with($key, '_id') && $value !== null) {
                $input[$key] = (int) $value;
            }
        }
        $receipt = $update->handle($request->user(), $project, $version, ['action' => $action, ...$input]);

        return response()->json(['project' => $this->map->handle($request->user(), $project->refresh()), 'receipt' => $receipt]);
    }
}

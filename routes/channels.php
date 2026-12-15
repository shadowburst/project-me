<?php

use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('projects.{id}', fn (User $user, int $id): bool => Project::forUser($user)->whereKey($id)->exists());

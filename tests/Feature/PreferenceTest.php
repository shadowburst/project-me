<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia;

test('new users default to the chalk palette and share it in auth user', function () {
    $user = User::factory()->create();

    expect($user->palette)->toBe('chalk');
    expect($user->refresh()->palette)->toBe('chalk');

    $this->actingAs($user)->get('/')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('auth.user.id', $user->id)
        ->where('auth.user.palette', 'chalk'));
});

test('a user selects a palette for the own account only', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();

    $this->actingAs($user)
        ->postJson('/preferences/palette', ['palette' => 'rose-pine'])
        ->assertOk()
        ->assertExactJson(['palette' => 'rose-pine']);

    expect($user->refresh()->palette)->toBe('rose-pine');
    expect($other->refresh()->palette)->toBe('chalk');

    $this->actingAs($user)->get('/')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('auth.user.palette', 'rose-pine'));
});

test('an unknown palette is rejected and changes nothing', function (mixed $palette) {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson('/preferences/palette', ['palette' => $palette])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('palette');

    expect($user->refresh()->palette)->toBe('chalk');
})->with([['dracula'], [''], [null], [['nord']]]);

test('a guest cannot select a palette', function () {
    $this->postJson('/preferences/palette', ['palette' => 'nord'])->assertUnauthorized();
});

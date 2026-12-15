<?php

use App\Actions\Access\SignInLinkMail;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    Mail::fake();
});

function accessProject(User $owner): Project
{
    $id = DB::table('projects')->insertGetId([
        'owner_id' => $owner->id,
        'name' => 'Project Me',
        'key' => 'PM'.$owner->id,
        'version' => 1,
    ]);

    return Project::query()->findOrFail($id);
}

function accessLastLink(string $email): string
{
    $url = null;

    Mail::assertSent(SignInLinkMail::class, function (SignInLinkMail $mail) use ($email, &$url) {
        if ($mail->hasTo($email)) {
            $url = $mail->url;
        }

        return $mail->hasTo($email);
    });

    return (string) $url;
}

test('requesting a link sends a single-use link without creating an account', function () {
    $this->postJson('/login', ['email' => 'New@Example.com'])->assertNoContent();

    expect(User::query()->count())->toBe(0);
    $link = accessLastLink('new@example.com');
    expect($link)->toContain('/login/')->toContain('signature=');
    (new SignInLinkMail($link))->assertSeeInText($link, false);
    expect(DB::table('sign_in_tokens')->value('token_hash'))->toHaveLength(64);
});

test('the link page does not spend the token and the confirmation signs in once', function () {
    $this->postJson('/login', ['email' => 'ada@example.com']);
    $url = accessLastLink('ada@example.com');

    $this->get($url)->assertOk()->assertViewIs('confirm-login')->assertViewHas('action');
    $this->get($url)->assertOk();
    expect(DB::table('sign_in_tokens')->whereNotNull('used_at')->count())->toBe(0);

    $this->post($url)->assertRedirect('/');
    $user = User::query()->where('email', 'ada@example.com')->firstOrFail();
    $this->assertAuthenticatedAs($user);

    $this->post('/logout')->assertNoContent();
    $this->assertGuest();

    $this->post($url)->assertRedirect('/')->assertSessionHas('login_error');
    $this->assertGuest();
});

test('an expired or altered link is refused', function () {
    $this->postJson('/login', ['email' => 'ada@example.com']);
    $url = accessLastLink('ada@example.com');

    $this->post(str_replace('/login/', '/login/x', $url))->assertRedirect('/')->assertSessionHas('login_error');
    $this->get($url.'0')->assertRedirect('/')->assertSessionHas('login_error');

    $this->travel(16)->minutes();

    $this->get($url)->assertRedirect('/')->assertSessionHas('login_error');
    $this->post($url)->assertRedirect('/')->assertSessionHas('login_error');
    $this->assertGuest();
});

test('link requests are rate limited per email', function () {
    foreach (range(1, 3) as $attempt) {
        $this->postJson('/login', ['email' => 'ada@example.com'])->assertNoContent();
    }

    $this->postJson('/login', ['email' => 'ada@example.com'])->assertTooManyRequests();
    $this->postJson('/login', ['email' => 'nope'])->assertUnprocessable();
});

test('the owner invites an editor whose link opens the project', function () {
    $owner = User::factory()->create();
    $project = accessProject($owner);

    $this->actingAs($owner)
        ->postJson("/projects/{$project->id}/invite", ['email' => 'Grace@Example.com'])
        ->assertOk()->assertJsonCount(2, 'members')->assertJsonPath('version', 2);

    $editor = User::query()->where('email', 'grace@example.com')->firstOrFail();
    expect(DB::table('project_user')->where(['project_id' => $project->id, 'user_id' => $editor->id])->exists())->toBeTrue();

    $url = accessLastLink('grace@example.com');
    $this->post('/logout');

    $this->post($url)->assertRedirect("/projects/{$project->id}");
    $this->assertAuthenticatedAs($editor);
});

test('only the owner can invite or remove editors', function () {
    $owner = User::factory()->create();
    $editor = User::factory()->create();
    $project = accessProject($owner);
    DB::table('project_user')->insert(['project_id' => $project->id, 'user_id' => $editor->id]);

    $this->postJson("/projects/{$project->id}/invite", ['email' => 'x@example.com'])->assertUnauthorized();

    $this->actingAs($editor)
        ->postJson("/projects/{$project->id}/invite", ['email' => 'x@example.com'])
        ->assertForbidden();
    $this->actingAs($editor)
        ->postJson("/projects/{$project->id}/remove", ['user_id' => $editor->id])
        ->assertForbidden();

    $this->actingAs($owner)
        ->postJson("/projects/{$project->id}/remove", ['user_id' => $owner->id])
        ->assertUnprocessable();

    Mail::assertNothingSent();
});

test('removing an editor revokes access and the pending invitation', function () {
    $owner = User::factory()->create();
    $project = accessProject($owner);

    $this->actingAs($owner)->postJson("/projects/{$project->id}/invite", ['email' => 'grace@example.com']);
    $url = accessLastLink('grace@example.com');
    $editor = User::query()->where('email', 'grace@example.com')->firstOrFail();

    $this->actingAs($owner)
        ->postJson("/projects/{$project->id}/remove", ['user_id' => $editor->id])
        ->assertOk()->assertJsonCount(1, 'members');

    expect(DB::table('project_user')->where('project_id', $project->id)->exists())->toBeFalse();

    $this->post('/logout');
    $this->post($url)->assertRedirect('/')->assertSessionHas('login_error');
    $this->assertGuest();
});

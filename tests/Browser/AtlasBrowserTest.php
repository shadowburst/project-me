<?php

use App\Actions\Access\SignInLinkMail;
use App\Actions\Intelligence\Planner;
use App\Models\Decision;
use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

it('requests a sign-in link on a phone', function (string $scheme) {
    Mail::fake();
    visit('/', ['colorScheme' => $scheme])->on()->mobile()
        ->assertSee('Send sign-in link')
        ->assertNoAccessibilityIssues()
        ->assertScript("getComputedStyle(document.querySelector('main')).backgroundColor !== 'rgba(0, 0, 0, 0)'")
        ->assertScript("getComputedStyle(document.querySelector('main')).color.match(/\d+/g)[0] > 128", $scheme === 'dark')
        ->assertScript("Array.from(document.fonts).some(face => face.family.includes('Instrument Sans') && face.status === 'loaded')")
        ->type('input[type=email]', 'editor@example.test')
        ->press('Send sign-in link')
        ->assertSee('Check your inbox')
        ->assertNoJavaScriptErrors();

    Mail::assertSent(SignInLinkMail::class, fn ($mail) => $mail->hasTo('editor@example.test'));
})->with(['light', 'dark']);

it('opens an example, changes an item and undoes the change on the atlas', function (string $scheme) {
    $this->actingAs(User::factory()->create());
    $page = visit('/', ['colorScheme' => $scheme, 'reducedMotion' => 'reduce'])->on()->mobile()->click('Explore a Project Me example')
        ->assertVisible('.map-scene[role=application]')
        ->click('[aria-label="Map outline"]')
        ->assertNoAccessibilityIssues()
        ->click('[aria-label^="Living atlas, level"]')
        ->assertVisible('.focus-card .statuses')
        ->assertNoAccessibilityIssues()
        ->click('Done')
        ->assertSeeIn('.notice', 'Status updated.')
        ->assertDontSeeIn('.composer', 'Status updated.')
        ->assertScript("Math.abs(document.querySelector('.notice').getBoundingClientRect().x + document.querySelector('.notice').offsetWidth / 2 - innerWidth / 2) < 1");

    expect(Item::where('title', 'Living atlas')->value('status'))->toBe('done');
    $page->click('.receipt button:has-text("Undo")')->assertSee('Change reversed.')
        ->click('.receipt button:has-text("History")')
        ->assertSeeIn('.panel', '1 entry')
        ->assertDontSeeIn('.panel', 'Change reversed.')
        ->click('[aria-label="Close panel"]')
        ->click('[aria-label="Fit map"]')->assertVisible('[aria-label="Explore Living atlas"]')
        ->assertNoJavaScriptErrors();
    expect(Item::where('title', 'Living atlas')->value('status'))->toBe('planned');
})->with(['light', 'dark']);

it('saves the account palette and leaves focus on the chat group', function () {
    $this->actingAs(User::factory()->create());
    $page = visit('/', ['colorScheme' => 'dark'])->click('Explore a Project Me example')
        ->assertVisible('.workspace[data-palette="chalk"]')
        ->click('[aria-label="Account"]')
        ->click('Catppuccin')
        ->assertVisible('.palette-list [aria-pressed="true"][aria-disabled="false"] [data-palette="catppuccin"]')
        ->refresh()
        ->assertVisible('.workspace[data-palette="catppuccin"]')
        ->click('[aria-label="Message"]')
        ->assertScript('getComputedStyle(document.activeElement).outlineStyle', 'none')
        ->assertScript("getComputedStyle(document.querySelector('.composer')).boxShadow !== 'none'")
        ->click('[aria-label="Explore Living atlas"]')
        ->assertVisible('.focus-card')
        ->assertScript("getComputedStyle(document.querySelector('.map-scene')).outlineStyle", 'none')
        ->assertNoAccessibilityIssues()
        ->assertNoJavaScriptErrors();
});

it('pulses the center without opening the outline or restarting navigation', function () {
    $this->actingAs(User::factory()->create());
    $page = visit('/')->click('Explore a Project Me example')
        ->click('[aria-label="Dismiss exchange"]')
        ->click('.center .lens-label')->click('.center .lens-label')
        ->assertMissing('dialog[open]')
        ->assertMissing('.lens-description')
        ->click('[aria-label="Explore Living atlas"]')
        ->assertVisible('.statuses');

    $page->script(<<<'JS'
        () => {
            window.repeatedNavigation = false;
            const start = document.startViewTransition.bind(document);
            document.startViewTransition = (...args) => {
                window.repeatedNavigation = true;
                return start(...args);
            };
        }
        JS);
    $page->click('.center .lens-label')
        ->assertScript('window.repeatedNavigation', false)
        ->assertQueryStringHas('item', '1')
        ->assertNoJavaScriptErrors();
});

it('keeps the chat and map tools fixed and follows an idea through each level', function () {
    $this->actingAs(User::factory()->create());
    $page = visit('/')->click('Explore a Project Me example')
        ->assertVisible('[aria-label="Explore Living atlas"]')
        ->click('[aria-label="Dismiss exchange"]');
    $positions = "['.composer', '.map-tools'].map(selector => document.querySelector(selector).getBoundingClientRect().x).join(',')";
    $before = $page->script($positions);
    $chatBottom = $page->script("document.querySelector('.composer').getBoundingClientRect().bottom");
    $page->click('[aria-label="History"]')
        ->assertScript("function() { return $positions; }", $before)
        ->type('[aria-label="Search history"]', 'nonexistent')
        ->assertSee('No matching changes.')
        ->click('Clear filters')
        ->click('.event-toggle')
        ->assertSee('All changes')
        ->assertNoAccessibilityIssues()
        ->click('[aria-label="Close panel"]')
        ->click('[aria-label="Explore Living atlas"]')
        ->assertVisible('.center[data-lens="1"] .lens-label')
        ->assertScript("document.querySelector('.composer').getBoundingClientRect().bottom", $chatBottom)
        ->assertSee('One shared map of the project.')
        ->assertVisible('[aria-label="Explore Test keyboard navigation"]')
        ->click('[aria-label="Explore Zoom into detail"]')
        ->assertVisible('.center[data-lens="2"] .lens-label')
        ->assertScript("document.querySelector('.composer').getBoundingClientRect().bottom", $chatBottom)
        ->click('.focus-path [title="Living atlas"]')
        ->assertVisible('.center[data-lens="1"] .lens-label')
        ->click('[aria-label="Return to Project Me"]')
        ->assertVisible('.center[data-lens="0"] .lens-label')
        ->assertNoJavaScriptErrors();
});

it('edits an idea and reads its history inside the expanded card on a phone', function () {
    $this->actingAs(User::factory()->create());
    fakeJev();
    visit('/', ['reducedMotion' => 'reduce'])->on()->mobile()
        ->click('Explore a Project Me example')
        ->click('[aria-label="Dismiss exchange"]')
        ->click('[aria-label="Explore Living atlas"]')
        ->click('[aria-label="Expand details"]')
        ->assertVisible('.focus-card .item-actions')
        ->assertMissing('.panel')
        ->assertDontSee('Add child')
        ->assertNoAccessibilityIssues()
        ->click('Edit')
        ->type('.focus-card input[name="title"]', 'Shared atlas')
        ->click('Save')
        ->assertSeeIn('.focus-card', 'Shared atlas')
        ->click('Item history')
        ->assertVisible('.focus-card .timeline')
        ->assertMissing('.panel')
        ->click('[aria-label="Back to item details"]')
        ->click('[aria-label="Collapse details"]')
        ->assertVisible('[aria-label="Expand details"]')
        ->assertQueryStringHas('item', '1')
        ->assertNoJavaScriptErrors();
});

it('restores focus and details from history and links without reverting edits', function () {
    $this->actingAs(User::factory()->create());
    $page = visit('/')->click('Explore a Project Me example')
        ->click('[aria-label="Explore Living atlas"]')
        ->assertQueryStringHas('item', '1')
        ->assertVisible('.focus-card .statuses')
        ->assertMissing('.panel')
        ->assertScript("Math.abs(document.querySelector('.focus-card').getBoundingClientRect().x + document.querySelector('.focus-card').offsetWidth / 2 - innerWidth / 2) < 2")
        ->click('Done')
        ->assertSee('Status updated.')
        ->click('[aria-label="Explore Zoom into detail"]')
        ->assertQueryStringHas('item', '2')
        ->assertSeeIn('.focus-card', 'Zoom into detail')
        ->back()
        ->assertVisible('[aria-label="Pulse Living atlas"]')
        ->assertSeeIn('.statuses [aria-pressed="true"]', 'Done')
        ->back()
        ->assertVisible('[aria-label="Pulse project"]')
        ->assertMissing('.panel')
        ->forward()
        ->assertVisible('[aria-label="Pulse Living atlas"]')
        ->forward()
        ->assertVisible('[aria-label="Pulse Zoom into detail"]')
        ->refresh()
        ->assertVisible('[aria-label="Pulse Zoom into detail"]')
        ->assertSeeIn('.focus-card', 'Zoom into detail')
        ->back()
        ->assertVisible('[aria-label="Pulse Living atlas"]')
        ->assertNoJavaScriptErrors();
});

it('uses wheel and pinch to change one level at a time and lets the card scroll', function () {
    $this->actingAs(User::factory()->create());
    $page = visit('/', ['reducedMotion' => 'reduce'])->click('Explore a Project Me example')
        ->assertVisible('[aria-label="Explore Living atlas"]');
    $page->script(<<<'JS'
        () => {
            window.zoomAt = (selector, deltaY, ctrlKey) => {
                const node = document.querySelector(selector);
                const {x, y, width, height} = node.getBoundingClientRect();
                const event = new WheelEvent('wheel', {clientX: x + width / 2, clientY: y + height / 2, deltaY, ctrlKey, bubbles: true, cancelable: true});
                return node.dispatchEvent(event);
            };
        }
        JS);
    $page->assertScript("window.zoomAt('[data-branch]', -100, false)", false)
        ->assertVisible('[aria-label="Pulse Living atlas"]')
        ->assertScript("window.zoomAt('[data-branch]', -42, true)", false)
        ->assertVisible('[aria-label="Pulse Zoom into detail"]')
        ->click('[aria-label="Expand details"]')
        ->assertScript("window.zoomAt('.item-scroll', 100, false)")
        ->click('[aria-label="Collapse details"]')
        ->assertScript("window.zoomAt('.center', 42, true)", false)
        ->assertVisible('[aria-label="Pulse Living atlas"]')
        ->assertScript("window.zoomAt('.center', 100, false)", false)
        ->assertVisible('[aria-label="Explore Living atlas"]')
        ->assertNoJavaScriptErrors();
});

it('draws a brief, follows up on a task and keeps a confirmed rule in history', function () {
    $this->actingAs(User::factory()->create());
    fakeJev();
    Planner::fake(function (string $prompt) {
        $context = json_decode($prompt, true);
        if ($context['mode'] === 'new_project') {
            return ['name' => 'Project Me', 'reply' => 'Added the map and its first task.', 'operations' => [
                ['action' => 'add', 'kind' => 'concept', 'temp_id' => -1, 'title' => 'Map'],
                ['action' => 'add', 'kind' => 'task', 'temp_id' => -2, 'parent_id' => -1, 'title' => 'Test zoom'],
            ]];
        }

        return ['reply' => 'The task is in progress.', 'operations' => [
            ['action' => 'status', 'item_id' => $context['focus_item_id'], 'status' => 'in_progress'],
        ]];
    });

    $page = visit('/')->type('textarea[name=value]', 'Map with a task to test zoom')
        ->press('Create project map')
        ->assertSee('Added the map and its first task.')
        ->click('[aria-label="Map outline"]')
        ->click('[aria-label^="Test zoom, level"]')
        ->assertSee('Focus: Test zoom')
        ->type('[aria-label="Message"]', 'Start this task')
        ->click('[aria-label="Send"]')
        ->assertSee('The task is in progress.');

    expect(Item::where('title', 'Test zoom')->value('status'))->toBe('in_progress');
    $page->click('[aria-label^="Questions and rules"]')
        ->click('Propose rule')
        ->type('textarea[name=text]', 'Keep zoom accessible.')
        ->press('Review rule')
        ->assertSee('Confirm rule');
    expect(Decision::count())->toBe(0);
    $page->press('Confirm rule')->assertSee('Rules · 1')
        ->click('[title="Clear focus"]')
        ->click('[aria-label="History"]')
        ->assertSee('Added rule “Keep zoom accessible.”')
        ->assertSee('Start this task')
        ->assertNoJavaScriptErrors();
});

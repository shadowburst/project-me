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
        ->assertDontSeeIn('.map-index', '#1')
        ->assertNoAccessibilityIssues()
        ->click('[aria-label^="Living atlas, level"]')
        ->assertVisible('.focus-card .statuses')
        ->assertNoAccessibilityIssues()
        ->click('Done')
        ->assertSeeIn('.notice', 'Status updated.')
        ->assertVisible('.statuses [aria-pressed="true"] [title="Done"]')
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
        ->assertSeeIn('[aria-label="Explore Living atlas"]', 'Zoom into detail')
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
        ->assertSeeIn('.event-title', 'Added “Living atlas” at the top level')
        ->assertNoAccessibilityIssues()
        ->click('[aria-label="Close panel"]')
        ->click('[aria-label="Explore Living atlas"]')
        ->assertVisible('.center[data-lens="1"] .lens-label')
        ->assertScript("document.querySelector('.composer').getBoundingClientRect().bottom", $chatBottom)
        ->assertSee('One shared map of the project.')
        ->assertVisible('[aria-label="Explore Test keyboard navigation"]')
        ->assertDontSeeIn('[aria-label="Explore Zoom into detail"]', '#2')
        ->click('[aria-label="Explore Zoom into detail"]')
        ->assertVisible('.center[data-lens="2"] .lens-label')
        ->assertDontSeeIn('.focus-card', '#2')
        ->assertScript("document.querySelector('.composer').getBoundingClientRect().bottom", $chatBottom)
        ->click('.focus-path [title="Living atlas"]')
        ->assertVisible('.center[data-lens="1"] .lens-label')
        ->click('[aria-label="Return to Project Me"]')
        ->assertVisible('.center[data-lens="0"] .lens-label')
        ->assertNoJavaScriptErrors();
});

it('edits a node directly and browses earlier versions on a phone', function () {
    $this->actingAs(User::factory()->create());
    fakeChangeChecks();
    visit('/', ['reducedMotion' => 'reduce'])->on()->mobile()
        ->click('Explore a Project Me example')
        ->click('[aria-label="Dismiss exchange"]')
        ->click('[aria-label="Explore Living atlas"]')
        ->assertVisible('.focus-card .node-actions')
        ->assertMissing('.panel')
        ->assertDontSee('Add child')
        ->assertNoAccessibilityIssues()
        ->click('Edit')
        ->assertScript("document.querySelector('.node-editor [type=submit]').getBoundingClientRect().bottom <= document.querySelector('.panel').getBoundingClientRect().bottom")
        ->type('.panel input[name="title"]', 'Shared atlas')
        ->click('Save')
        ->assertSeeIn('.focus-card', 'Shared atlas')
        ->click('[aria-label="Node history"]')
        ->assertSeeIn('.versions', '2 of 2')
        ->assertSeeIn('.version-strip [aria-current="true"]', 'Changed: Title')
        ->assertNoAccessibilityIssues()
        ->click('Older')
        ->assertSeeIn('.version-strip [aria-current="true"]', 'Living atlas')
        ->keys('.version-strip', 'ArrowRight')
        ->assertSeeIn('.version-strip [aria-current="true"]', 'Shared atlas')
        ->assertMissing('.panel')
        ->click('[aria-label="Close history"]')
        ->assertVisible('.node-actions')
        ->assertQueryStringHas('item', '1')
        ->assertNoJavaScriptErrors();
});

it('browses and searches the map to pick destinations without changing the source URL', function () {
    $this->actingAs(User::factory()->create());
    fakeChangeChecks();
    visit('/', ['reducedMotion' => 'reduce'])->click('Explore a Project Me example')
        ->click('[aria-label="Explore Living atlas"]')
        ->click('Move')
        ->assertMissing('[aria-label="Message"]')
        ->assertSeeIn('.focus-card', 'Choose a new parent')
        ->click('[aria-label="Explore Zoom into detail"]')
        ->assertSeeIn('.focus-card', 'Inside the moving branch')
        ->assertDontSee('Move here')
        ->type('[aria-label="Find a node"]', 'Project briefs')
        ->assertSeeIn('.node-results', 'AI conversations')
        ->assertNoAccessibilityIssues()
        ->keys('[aria-label="Find a node"]', 'Enter')
        ->assertSeeIn('.focus-card', 'Project briefs')
        ->assertQueryStringHas('item', '1')
        ->click('Move here')
        ->assertSeeIn('.focus-card', 'Living atlas')
        ->assertSeeIn('.focus-path', 'Project briefs')
        ->click('Relate')
        ->click('[aria-label="Return to Project Me"]')
        ->click('[aria-label="Explore Team access"]')
        ->click('Relate to this node')
        ->assertSeeIn('.focus-card', 'Living atlas')
        ->click('Relate')
        ->type('[aria-label="Find a node"]', 'Team access')
        ->assertSee('No matching nodes.')
        ->keys('[aria-label="Find a node"]', 'Escape')
        ->click('Links')
        ->assertSeeIn('.panel', 'Team access')
        ->type('input[name=url]', 'https://example.test/guide')
        ->type('input[name=label]', 'Guide')
        ->press('Add link')
        ->assertSeeIn('.panel a', 'Guide')
        ->click('[aria-label="Close panel"]')
        ->click('[aria-label="Node history"]')
        ->assertSeeIn('.versions', '4 of 4')
        ->assertNoJavaScriptErrors();
});

it('finds an exact destination among 2000 nodes with repeated titles on a phone', function () {
    $this->actingAs(User::factory()->create());
    $project = $this->postJson('/projects', ['example' => true])->json('project');
    $rows = [];
    foreach (range(25, 2000) as $number) {
        $rows[] = [
            'project_id' => $project['id'], 'number' => $number, 'title' => 'Review',
            'parent_id' => $project['items'][$number % 2 ? 4 : 8]['id'],
        ];
    }
    Item::insert($rows);
    visit('/projects/'.$project['id'].'?item=1', ['reducedMotion' => 'reduce'])->on()->mobile()
        ->click('Relate')
        ->type('[aria-label="Find a node"]', 'Review')
        ->assertSeeIn('.node-results', 'AI conversations')
        ->assertSeeIn('.node-results', 'Decisions')
        ->assertScript("document.querySelectorAll('.node-results li').length <= 12")
        ->type('[aria-label="Find a node"]', '#2000')
        ->click('.node-results li')
        ->assertDontSeeIn('.focus-card', '#2000')
        ->assertSeeIn('.focus-card', 'Review')
        ->click('Relate to this node')
        ->assertSeeIn('.focus-card', 'Living atlas')
        ->assertNoJavaScriptErrors();
    expect(Item::findOrFail($project['items'][0]['id'])->related_ids)
        ->toBe([Item::where('number', 2000)->firstOrFail()->id]);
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
        ->assertVisible('[aria-label="Explore Living atlas"] [title="Done"]')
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
    $page->assertScript("window.zoomAt('[data-branch]', -320, false)", false)
        ->assertVisible('[aria-label="Pulse Living atlas"]')
        ->assertScript("window.zoomAt('[data-branch]', -140, true)", false)
        ->assertVisible('[aria-label="Pulse Zoom into detail"]')
        ->click('Edit')
        ->assertScript("window.zoomAt('.panel textarea', 100, false)")
        ->click('[aria-label="Close panel"]')
        ->assertScript("window.zoomAt('.center', 140, true)", false)
        ->assertVisible('[aria-label="Pulse Living atlas"]')
        ->assertScript("window.zoomAt('.center', 320, false)", false)
        ->assertVisible('[aria-label="Explore Living atlas"]')
        ->assertNoJavaScriptErrors();
});

it('resists a single wheel notch and releases the pressure after a pause', function () {
    $this->actingAs(User::factory()->create());
    $page = visit('/')->click('Explore a Project Me example')
        ->click('[aria-label="Explore Living atlas"]')
        ->assertVisible('[aria-label="Pulse Living atlas"]');

    $result = $page->script(<<<'JS'
        async () => {
            const scene = document.querySelector('.map-scene');
            for (const deltaY of [100, 100, -100]) {
                scene.dispatchEvent(new WheelEvent('wheel', {deltaY, bubbles: true, cancelable: true}));
                await new Promise(resolve => setTimeout(resolve, 450));
                if (!scene.querySelector('[aria-label="Pulse Living atlas"]')) return false;
            }
            return !document.querySelector('.map-outgoing');
        }
        JS);

    expect($result)->toBeTrue();
});

it('bounces on release and stops a fading flick at the first parent', function () {
    $this->actingAs(User::factory()->create());
    $page = visit('/', ['reducedMotion' => 'no-preference'])->click('Explore a Project Me example')
        ->click('[aria-label="Explore Living atlas"]')
        ->click('[aria-label="Explore Zoom into detail"]')
        ->assertVisible('[aria-label="Pulse Zoom into detail"]');

    $result = $page->script(<<<'JS'
        async () => {
            const scene = document.querySelector('.map-scene');
            const scroll = deltaY => scene.dispatchEvent(new WheelEvent('wheel', {
                deltaY, bubbles: true, cancelable: true,
            }));
            const sample = async (duration, tail = []) => {
                const end = performance.now() + duration;
                const scales = [];
                while (performance.now() < end) {
                    if (tail.length) scroll(tail.shift());
                    await new Promise(requestAnimationFrame);
                    scales.push(new DOMMatrix(getComputedStyle(scene).transform).a);
                }
                return scales;
            };
            const release = await sample(800, [100]);
            const landing = await sample(1100, [180, 155, 130, 110, 90, 75, 62, 50, 40, 30, 20, 10, 5, 2]);
            const arrival = landing.findIndex(scale => scale > 1);
            return [
                Math.min(...release) < 1 && Math.max(...release) > 1,
                arrival >= 0 && landing.slice(arrival).some(scale => scale < 1),
                scene.querySelector('.center button').getAttribute('aria-label'),
                landing.at(-1),
            ];
        }
        JS);

    expect($result)->toBe([true, true, 'Pulse Living atlas', 1]);
    $page->assertNoJavaScriptErrors();
});

it('moves through successive parents in one wheel burst', function () {
    $this->actingAs(User::factory()->create());
    $page = visit('/', ['reducedMotion' => 'no-preference'])->click('Explore a Project Me example')
        ->click('[aria-label="Explore Living atlas"]')
        ->click('[aria-label="Explore Zoom into detail"]')
        ->assertVisible('[aria-label="Pulse Zoom into detail"]');

    $result = $page->script(<<<'JS'
        async () => {
            const scene = document.querySelector('.map-scene');
            const scroll = deltaY => {
                scene.dispatchEvent(new WheelEvent('wheel', {
                    clientX: innerWidth / 2, clientY: innerHeight / 2,
                    deltaY, bubbles: true, cancelable: true,
                }));
            };
            const waitFor = async condition => {
                const deadline = performance.now() + 1500;
                while (!condition() && performance.now() < deadline) await new Promise(requestAnimationFrame);
            };
            const label = () => scene.querySelector('.center button').getAttribute('aria-label');
            for (let n = 0; n < 8; n++) {
                scroll(80);
                await new Promise(resolve => setTimeout(resolve, 65));
            }
            await waitFor(() => !scene.style.transform);
            const root = label();
            scroll(-200);
            await waitFor(() => Number(scene.style.opacity) > 0.1);
            const before = Number(scene.style.opacity);
            scroll(80);
            await new Promise(requestAnimationFrame);
            const after = Number(scene.style.opacity);
            await waitFor(() => !scene.style.transform);
            return [root, before > after && before < 1, label()];
        }
        JS);

    expect($result)->toBe(['Pulse project', true, 'Pulse project']);
    $page->assertVisible('[aria-label="Pulse project"]')
        ->back()
        ->assertVisible('[aria-label="Pulse Living atlas"]')
        ->assertNoJavaScriptErrors();
});

it('zooms out at the root and returns without fading the map', function () {
    $this->actingAs(User::factory()->create());
    $page = visit('/', ['reducedMotion' => 'no-preference'])->click('Explore a Project Me example')
        ->click('[aria-label="Dismiss exchange"]')
        ->assertVisible('[aria-label="Pulse project"]');

    $result = $page->script(<<<'JS'
        async () => {
            await document.fonts.ready;
            const center = document.querySelector('.center');
            // Let the example map finish its entrance before measuring the resting camera.
            const timeout = performance.now() + 2000;
            while (center.style.getPropertyValue('--arrival') !== '1' && performance.now() < timeout) {
                await new Promise(requestAnimationFrame);
            }
            const radius = () => center.querySelector('.node-art').getBoundingClientRect().width / 2;
            const initial = radius();
            const position = center.style.transform;
            const { x, y } = center.getBoundingClientRect();
            const scroll = (deltaY, dx = 120) => center.dispatchEvent(new WheelEvent('wheel', {
                clientX: x + dx, clientY: y + 80, deltaY, bubbles: true, cancelable: true,
            }));
            const start = document.startViewTransition.bind(document);
            let transitions = 0;
            document.startViewTransition = (...args) => {
                transitions++;
                return start(...args);
            };
            scroll(10);
            await new Promise(requestAnimationFrame);
            const shrank = radius() < initial && center.getBoundingClientRect().x > x;
            scroll(-10, -120);
            await new Promise(requestAnimationFrame);
            const reversed = radius() === initial;
            scroll(100, -120);
            await new Promise(requestAnimationFrame);
            const followed = center.getBoundingClientRect().x < x;
            await new Promise(resolve => setTimeout(resolve, 800));
            const restored = radius() === initial && center.style.transform === position;
            scroll(-100, 0);
            await new Promise(requestAnimationFrame);
            await new Promise(requestAnimationFrame);
            const preview = !!document.querySelector('.map-scene .lens-description');
            return { shrank, reversed, followed, restored, transitions, preview };
        }
        JS);

    expect($result)->toBe(['shrank' => true, 'reversed' => true, 'followed' => true, 'restored' => true, 'transitions' => 0, 'preview' => false]);
    $page->assertVisible('[aria-label="Pulse project"]')->assertNoJavaScriptErrors();
});

it('draws a brief, follows up on a task and keeps a confirmed rule in history', function () {
    $this->actingAs(User::factory()->create());
    fakeChangeChecks();
    Planner::fake(function (string $prompt) {
        $context = json_decode($prompt, true);
        if ($context['mode'] === 'new_project') {
            return ['name' => 'Project Me', 'reply' => 'Added the map and its first task.', 'operations' => [
                ['action' => 'add', 'temp_id' => -1, 'title' => 'Map'],
                ['action' => 'add', 'temp_id' => -2, 'parent_id' => -1, 'title' => 'Test zoom'],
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

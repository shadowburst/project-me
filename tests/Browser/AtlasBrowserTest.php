<?php

use App\Actions\Access\SignInLinkMail;
use App\Actions\Intelligence\Planner;
use App\Models\Decision;
use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

function countMapLinks(string $selector = '.edge'): string
{
    return "[...document.querySelectorAll('$selector')].reduce((count, path) => count + path.getAttribute('d').split('M').length - 1, 0)";
}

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

it('keeps every node on one map and sizes it by parent depth', function () {
    $this->actingAs(User::factory()->create());
    $page = visit('/', ['reducedMotion' => 'reduce'])->click('Explore a Project Me example')
        ->click('[aria-label="Dismiss exchange"]')
        ->assertVisible('.network')
        ->assertScript("document.querySelectorAll('.vertex').length", 25)
        ->assertScript(countMapLinks(), 24)
        ->assertScript(<<<'JS'
            () => {
                const radius = depth => document.querySelector(`[data-depth="${depth}"]`).r.baseVal.value;
                return radius(0) > radius(1) && radius(1) > radius(2);
            }
            JS)
        ->click('[aria-label="Explore Living atlas"]')
        ->assertVisible('.statuses')
        ->assertScript("document.querySelectorAll('.vertex').length", 25)
        ->assertScript(countMapLinks('.edge.active'), 4)
        ->assertScript("document.querySelectorAll('.neighbor').length", 4)
        ->keys('.map-scene', 'Escape')
        ->assertMissing('.focus-card')
        ->assertNoJavaScriptErrors();
});

it('keeps the chat and map tools fixed and follows the selected path', function () {
    $this->actingAs(User::factory()->create());
    $page = visit('/')->click('Explore a Project Me example')
        ->assertVisible('[aria-label="Explore Living atlas"]')
        ->assertScript("document.querySelectorAll('.vertex[data-depth=\"2\"]').length", 18)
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
        ->assertVisible('.selected[data-depth="1"]')
        ->assertScript("document.querySelector('.composer').getBoundingClientRect().bottom", $chatBottom)
        ->assertSee('One shared map of the project.')
        ->assertVisible('[aria-label="Explore Test keyboard navigation"]')
        ->assertDontSeeIn('[aria-label="Explore Zoom into detail"]', '#2')
        ->click('[aria-label="Explore Zoom into detail"]')
        ->assertVisible('.selected[data-depth="2"]')
        ->assertDontSeeIn('.focus-card', '#2')
        ->assertScript("document.querySelector('.composer').getBoundingClientRect().bottom", $chatBottom)
        ->click('.focus-path [title="Living atlas"]')
        ->assertVisible('.selected[data-depth="1"]')
        ->click('[aria-label="Return to Project Me"]')
        ->assertMissing('.focus-card')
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
        ->assertVisible('.map-scene[aria-busy="false"]')
        ->assertScript(countMapLinks('.related.active'), 1)
        ->assertScript(countMapLinks('.edge:not(.related)'), 24)
        ->assertVisible('.selected[data-depth="3"]')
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
        ->assertVisible('.network')
        ->assertScript("document.querySelectorAll('.vertex').length", 2001)
        ->assertScript(countMapLinks(), 2000)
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
        ->assertScript("document.querySelector('.focus-card').getBoundingClientRect().left >= document.querySelector('.map-scene').getBoundingClientRect().right")
        ->click('Done')
        ->assertSee('Status updated.')
        ->click('[aria-label="Explore Zoom into detail"]')
        ->assertQueryStringHas('item', '2')
        ->assertSeeIn('.focus-card', 'Zoom into detail')
        ->back()
        ->assertSeeIn('.focus-card', 'Living atlas')
        ->assertSeeIn('.statuses [aria-pressed="true"]', 'Done')
        ->back()
        ->assertMissing('.focus-card')
        ->assertVisible('[aria-label="Explore Living atlas"] [title="Done"]')
        ->assertMissing('.panel')
        ->forward()
        ->assertSeeIn('.focus-card', 'Living atlas')
        ->forward()
        ->assertSeeIn('.focus-card', 'Zoom into detail')
        ->refresh()
        ->assertVisible('.selected[data-depth="2"]')
        ->assertSeeIn('.focus-card', 'Zoom into detail')
        ->back()
        ->assertSeeIn('.focus-card', 'Living atlas')
        ->assertNoJavaScriptErrors();
});

it('zooms at the pointer without changing focus and lets the editor scroll', function () {
    $this->actingAs(User::factory()->create());
    $page = visit('/', ['reducedMotion' => 'reduce'])->click('Explore a Project Me example')
        ->click('[aria-label="Explore Living atlas"]')
        ->assertVisible('.selected');
    $page->script(<<<'JS'
        () => {
            window.scale = () => document.querySelector('.network > g').getScreenCTM().a;
            window.initial = scale();
            window.zoomAt = (selector, deltaY, ctrlKey) => {
                const node = document.querySelector(selector);
                const {x, y, width, height} = node.getBoundingClientRect();
                const event = new WheelEvent('wheel', {clientX: x + width / 2, clientY: y + height / 2, deltaY, ctrlKey, bubbles: true, cancelable: true});
                return node.dispatchEvent(event);
            };
            const point = document.querySelector('.neighbor').getBoundingClientRect();
            window.anchor = point.x + point.width / 2;
        }
        JS);
    $page->assertScript("window.zoomAt('.neighbor', -160, false)", false)
        ->assertScript('window.scale() > window.initial')
        ->assertScript("() => { const p = document.querySelector('.neighbor').getBoundingClientRect(); return Math.abs(p.x + p.width / 2 - window.anchor) < 1; }")
        ->assertScript("window.zoomAt('.map-scene', 100, true)", false)
        ->assertScript('window.scale() < window.initial')
        ->assertQueryStringHas('item', '1')
        ->click('Edit')
        ->assertScript("window.zoomAt('.panel textarea', 100, false)")
        ->click('[aria-label="Close panel"]')
        ->assertSeeIn('.focus-card', 'Living atlas')
        ->assertNoJavaScriptErrors();
});

it('pans without moving the details panel and fits the full network again', function () {
    $this->actingAs(User::factory()->create());
    $page = visit('/', ['reducedMotion' => 'reduce'])->click('Explore a Project Me example')
        ->click('[aria-label="Explore Living atlas"]')
        ->assertVisible('.selected')
        ->assertScript(<<<'JS'
            () => {
                const scene = document.querySelector('.map-scene').getBoundingClientRect();
                const node = document.querySelector('.selected').getBoundingClientRect();
                return Math.abs(node.x + node.width / 2 - scene.x - scene.width / 2) < 1;
            }
            JS);
    $x = $page->script("document.querySelector('.selected').getBoundingClientRect().x");
    $panel = $page->script("document.querySelector('.focus-card').getBoundingClientRect().x");
    $page->keys('.map-scene', 'ArrowRight')
        ->assertScript("document.querySelector('.selected').getBoundingClientRect().x < $x")
        ->assertScript("document.querySelector('.focus-card').getBoundingClientRect().x", $panel)
        ->click('[aria-label="Fit map"]')
        ->assertMissing('.focus-card')
        ->assertScript(<<<'JS'
            () => {
                const scene = document.querySelector('.map-scene').getBoundingClientRect();
                return [...document.querySelectorAll('.vertex')].every(node => {
                    const r = node.getBoundingClientRect();
                    return r.x >= scene.x && r.right <= scene.right && r.y >= scene.y && r.bottom <= scene.bottom;
                });
            }
            JS)
        ->assertNoJavaScriptErrors();
});

it('shows all 500 nodes and reveals more labels without overlap when zooming', function () {
    $this->actingAs(User::factory()->create());
    $project = $this->postJson('/projects', ['example' => true])->json('project');
    $rows = [];
    foreach (range(25, 500) as $number) {
        $rows[] = [
            'project_id' => $project['id'], 'number' => $number, 'title' => 'Task '.$number,
            'parent_id' => $project['items'][$number % 24]['id'],
        ];
    }
    Item::insert($rows);
    $page = visit('/projects/'.$project['id'])
        ->assertVisible('.map-scene[aria-busy="false"] .network')
        ->assertScript("document.querySelectorAll('.vertex').length", 501)
        ->assertScript(countMapLinks(), 500);
    $before = $page->script("document.querySelectorAll('.lens-label').length");
    $page->keys('.map-scene', ['=', '=', '=', '='])
        ->assertScript("document.querySelectorAll('.lens-label').length > $before")
        ->assertScript(<<<'JS'
            () => {
                const labels = [...document.querySelectorAll('.lens-label')].map(el => el.getBoundingClientRect());
                return labels.every(a => labels.every(b => a === b || a.right <= b.left || a.left >= b.right || a.top >= b.bottom || a.bottom <= b.top));
            }
            JS)
        ->assertNoJavaScriptErrors();
});

it('opens and revisits Harbor Metro with all of its connections', function () {
    $this->actingAs(User::factory()->create());
    $page = visit('/')->click('button:has-text("Explore Harbor Metro")')
        ->assertVisible('.network')
        ->assertScript("document.querySelectorAll('.vertex').length", 2533)
        ->assertScript(countMapLinks('.related'), 3278)
        ->assertScript(countMapLinks(), 5810)
        ->assertNoJavaScriptErrors();
    $harbor = Item::where('title', 'Harbor Quay')->firstOrFail();
    $orchard = Item::where('title', 'Orchard Quay')->firstOrFail();
    expect($harbor->related_ids)->toContain($orchard->id);
    expect($orchard->related_ids)->toContain($harbor->id);
    // Pest buffers streamed responses. Pause partway through the second record.
    $page->page()->context()->addInitScript(<<<'JS'
        const request = window.fetch;
        window.fetch = async (...args) => {
            const response = await request(...args);
            if (!response.headers.get('Content-Type')?.includes('ndjson')) return response;
            const bytes = new Uint8Array(await response.arrayBuffer());
            const split = bytes.indexOf(10) + 10;
            return new Response(new ReadableStream({
                start(controller) {
                    controller.enqueue(bytes.slice(0, split));
                    window.finishMap = () => {
                        controller.enqueue(bytes.slice(split));
                        controller.close();
                    };
                }
            }));
        };
        JS);
    $page->refresh()->assertVisible('.network')
        ->assertScript("document.querySelectorAll('.vertex').length > 65")
        ->assertScript("document.querySelectorAll('.vertex').length < 2533")
        ->click('.vertex[data-node="'.$harbor->id.'"]')
        ->assertSeeIn('.focus-card', 'Harbor Quay')
        ->assertVisible('.node-actions:disabled');
    $page->script('window.finishMap()');
    $page
        ->assertVisible('.map-scene[aria-busy="false"]')
        ->assertVisible('.node-actions:enabled')
        ->assertScript("document.querySelectorAll('.vertex').length", 2533)
        ->assertScript(countMapLinks(), 5810)
        ->assertSeeIn('.focus-card', 'Harbor Quay')
        ->assertScript(countMapLinks('.related.active'), 1)
        ->assertNoJavaScriptErrors();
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

# Project Me · first release

The project is the shared record. Chat is the quickest way to change it. People return
to a map, not an inbox. Sign in by single-use email link. A project is private. Its
owner manages invitations and access. Every member can edit and resolve a question.

## Run locally

Use PHP 8.5, PostgreSQL, Node 24 and pnpm. Copy `.env.example` to `.env`.
Set `APP_URL`, database credentials and mail delivery. For local sign-in links,
use Mailpit or the `log` mailer. Run `composer setup`, `pnpm install` and
`pnpm run build`. Serve the app and start the Reverb worker. Set the public
Reverb host, port and scheme before building. The server must allow the app host.

Set `OPENAI_API_KEY` for chat and `TYPESAFE_API_KEY` for change checks.
Use `OPENAI_MODEL` to override the chat model. To use OpenAI Decisions
instead of TypeSafe, set `ATLAS_CHECKER_PROVIDER=openai` and use an OpenAI
key with Decisions access.
Without keys, sign in and choose **Explore a Project Me example**. Use the
outline to select a node. Try status changes, named links, rules and Undo.
For a larger example, choose **New project → Explore Harbor Metro**. This creates
an editable project with 2,532 nodes and 3,278 cross-links across 12 transit lines.

For live frontend updates, start the Vite worker for each checkout in lerd.
The project uses Vite Plus. The pnpm workspace exposes its Vite package to lerd.
Stop that checkout's worker before running browser tests against a production build.

## Verify

Create a separate PostgreSQL database named `project_me_testing`. Build assets
before the browser tests. The tests use Laravel AI fakes and need no API keys.
With lerd, run:

```sh
lerd pest:browser install
lerd pest:browser doctor
lerd pest --agent='visit("/")->assertSee("Send sign-in link")->assertNoJavaScriptErrors();'
lerd test
```

In CI, `pnpm exec playwright install --with-deps chromium` installs Chromium.
Keep Playwright at 1.65.0 until Pest Browser supports the change to standard
input handling in 1.66. `composer test` runs PHP lint, PHPStan and all Pest suites.

## What people see

- Start with a single input. A brief creates a project and draws the explicit ideas.
  Return to the last map with a fresh input. Switch projects by name.
- Under Account → Color scheme, choose Chalk (default), Catppuccin, Nord, Gruvbox,
  Solarized or Rosé Pine. Each account keeps one choice across projects. The colors
  follow the system light or dark mode.
- Large maps show the first branches and the selected path immediately. The other
  nodes and links appear in batches. You can pan, zoom and select while they load.
  Editing becomes available when the full project arrives. The project is the largest
  circle. Each step down the parent tree reduces the size to a minimum. A solid
  line connects a child to its parent. A dashed curve connects two related nodes.
  Parent links hold branches together. Cross-links draw related nodes closer.
  A worker calculates positions when connections change. The layout stays still
  while you explore. More titles appear as space permits.
- Drag to pan. Use the wheel or pinch to zoom at the pointer or between your fingers.
  Arrow keys pan, + and − zoom, and Home fits the map. The outline lists every node.
  Select a circle or title to center it and highlight its direct connections.
  The details and actions stay at the side, or below the map on phones.
  Click empty space or press Escape to clear the selection. Use Add to create a
  branch under the selected idea. The path under the input links to its ancestors.
- Back and Forward follow the ideas you visited, including jumps between branches.
  Reloading or opening `/projects/{project}?item={number}` restores focus and details.
  Reduced motion skips camera animations.
- Select a node to see **Edit**, **Move**, **Relate**, **Links** and **History**.
  Edit shows the full text, permanent link, branch progress, archive review,
  rules and questions. Links shows external references and related nodes. Set the
  status on the card: Planned, In progress, or Done. A completed child does not
  complete its parent. See [interaction research](node-interactions.md).
- Move and Relate keep the source in the header and start the map there. Browse
  or search by title. Use the path to tell matching titles apart.
  Confirm on the destination card or press Escape to return without saving.
  A move can place the branch at the project root. Relate keeps both parents.
- Node history opens at the current version. Scroll left for older versions.
  Use the arrow keys or Older and Newer to compare the text, status, parent,
  relations and links. Each card names the editor, time and changed fields.
  The project History panel holds the searchable activity log and Undo.
- Keep the input above the map with visible, removable focus. Keep one row for
  the path, including the project root, so navigation does not shift the map.
  Show the reply in a bottom-center toast with Show, Undo or History as applicable.
  The toast can expire without ending the conversation. Dismiss it to end the exchange.
  Move the author's view once per addition or group. Other editors get an update
  without a camera move. Panels keep the input and controls in place. Filter the
  history by item or editor, search exchanges and open the affected items.
- Support touch, keyboard navigation, visible focus, and reduced motion. Target smooth
  laptop navigation at 500 items. Stress test at 2,000. These are not limits.

## Action semantics

Laravel actions take an actor and structured data. The browser, chat, and future CLI,
MCP tools and integrations use the same operations. A view chooses which facts to
show. Every item represents one node, from the project goal to a specific detail.
Each node can have one parent and any number of children. Cross-links are not dependencies. Future Kanban ordering and Gantt
dates do not change the hierarchy. No board, schedule, or external sync in this release.

The chat planner proposes changes. Laravel AI checks placement, duplicates and conflicts.
The application validates access, scope and structure. Never give either model raw
external URLs. Keep the full HTTPS reference on the item without fetching it.
Exact status and link actions need no AI. Provider failure must not look like success.

Apply independent clear additions as one undoable change. Keep speculation in chat.
Hold ambiguous, conflicting, or dependent changes as shared questions. Always confirm
a rule and its project or branch scope. Recheck the latest state before resolution.
Superseded rules stay in history only. Before archiving a branch, review the impact
and move any work to retain.

Undo returns the records of one change to their state before it. It adds no history
entry. The change leaves the active history, and the next earlier change can be undone
the same way. The change row stays for audit with `undone_at` and `undone_by`. There is
no redo. Undo must not overwrite later work: it is refused if a later change touched the
same records, and later work on other records stays. Undo closes the questions its
change opened, but not a question that someone has resolved since. The project
`version` is a concurrency token, not a history position. Every write, undo included,
increases it, so stale clients get 409 and other editors reload.

## Application contract

`GET /` renders Inertia `atlas` with `auth.user`, `projects: [{id,name,key}]`,
`project: Project|null`, and `focus: number|null`. Guests see the sign-in form.
`GET /projects/{project}?item=42` opens a project at an item **number**.
Above 200 active nodes, Inertia sends the first 64 nodes in breadth-first order,
the selected path and a `branches` index of child IDs for layout. The page requests
`GET /projects/{project}/map?version=N` with `Accept: application/x-ndjson`.
Each line contains an `items` batch, except the last line, which contains `version`,
`history`, `questions`, `decisions` and `members`. The client merges nodes by ID
and retries with the full JSON map if the stream fails or the version changes.
For live updates, `GET /projects/{project}/map?since=N` returns 204 if the version matches.
`GET /projects/{project}/items/{item}/versions` takes an active node **id**.
It returns `[{id,actor,created_at,state}]` in change order. `state` holds the
saved node fields except `id` and `number`. Only changes that wrote the node
appear. Undone changes, questions and chat messages do not create versions.
`POST /preferences/palette` takes and returns `{palette}` for the signed-in user.
`POST /projects` takes `{message}`, `{example:true}` or `{example:true,large:true}`.
`POST /projects/{project}/actions` takes
`{version, action, ...fields}`. `POST /projects/{project}/chat` takes
`{version,message,item_id?,exchange_id?,question_id?}`. JSON successes return
`{project, receipt:{message,item_ids:number[],change_id:number|null,exchange_id:number|null}}`.
An undo receipt has `change_id` and `exchange_id` null, and `item_ids` lists the restored items.
Return validation errors with a message, 409 for stale state, and 503 for retryable
provider failure. Broadcast `.project.changed` with `{version}` on private
`projects.{id}` after commit. Reload project data on remote changes.

`Project` extends the project summary with `version, owner_id, items, decisions,
questions, history, members`. IDs are numeric. Use nullable `parent_id` for top-level
items. Fields below are also the JSON read model.

- Item (node): `id,number,parent_id,title,description,status`
  (`planned|in_progress|done`), `related_ids:number[],links:[{label,url}]`.
- Decision: `id,item_id|null,text`. Question: `id,item_id|null,text,proposal|null,
  decision_id|null,exchange_id|null`. Proposal is an action object. History entry:
  `id,actor` (name), `message` (request or reason), `reply,item_ids,exchange_id|null,
  undoable,created_at` (ISO), `changes` (list of human-readable before/after strings).
  Member: `id,name,email`.
- Operations: `add` (title,description,parent_id), `edit` (item_id,title,description),
  `move` (item_id,parent_id), `status` (item_id,status), `relate` (item_id,related_id),
  `link` (item_id,label,url), `archive` (item_id), `rule` (item_id nullable,text,
  decision_id optional for replacement), `resolve` (question_id,accept boolean),
  `undo` (change_id, alone, not in chat). All use `action` as discriminator. New items in a batch can
  specify a negative `temp_id` and refer to earlier items by that temporary ID.

## Acceptance walkthrough

1. Plan Project Me with a brief about the map, chat, history and team access.
   Check the first map, explore a branch, add an item and follow its permanent link.
2. Invite a second editor. Add an HTTPS reference and update status. Verify the
   other view updates in place. Check that a nonmember cannot read or change the map.
3. Confirm “Keep pasted URLs out of AI requests.” Request a conflicting feature
   and an independent one. Only the independent addition should land. Have the other
   editor answer the question and inspect its source in history.
4. Undo an isolated change. Try undoing a change another editor has built on.
   Verify that the newer work survives. Simulate an unavailable provider and retry.

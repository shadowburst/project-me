import {
    Archive,
    ArrowUpRight,
    ArrowUpDown,
    ChevronLeft,
    ChevronRight,
    History,
    Link2,
    Maximize2,
    MessageSquareText,
    Minimize2,
    Pencil,
    Plus,
    RotateCcw,
    Search,
    X,
} from 'lucide-react';
import { type MouseEvent, useLayoutEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input, Select, Textarea } from './Fields';
import './panel.css';
import type {
    HistoryEntry,
    Item,
    Member,
    Operation,
    Project,
    Question,
} from './types';

export type View =
    | 'Item'
    | 'Questions'
    | 'History'
    | 'Team'
    | 'Add item'
    | null;
type Props = {
    view: View;
    item?: Item;
    user: Member;
    project: Project;
    busy: boolean;
    act: (op: Operation) => Promise<boolean>;
    team: (action: 'invite' | 'remove', data: object) => Promise<boolean>;
    visit: (id: number) => void;
    answer: (q: Question) => void;
    close: () => void;
};

const statuses = {
    planned: 'Planned',
    in_progress: 'In progress',
    done: 'Done',
};
const reference = (project: Project, item: Item) =>
    `${project.key}-${item.number}`;

function Editor({
    project,
    item,
    act,
    close,
    mode,
}: Pick<Props, 'project' | 'item' | 'act' | 'close'> & { mode: string }) {
    const [original] = useState(item);
    const [scope, setScope] = useState(item?.id ?? '');
    const [rule, setRule] = useState('');
    const rules = project.decisions.filter(
        (d) => d.item_id === (Number(scope) || null),
    );
    const edit = mode === 'Edit';
    const stale =
        edit &&
        (original?.title !== item?.title ||
            original?.description !== item?.description);
    const moving = mode === 'Move';
    const parents = new Map(project.items.map((i) => [i.id, i.parent_id]));
    const options = project.items.filter((i) => {
        if (mode === 'Relate')
            return i.id !== item?.id && !item?.related_ids.includes(i.id);
        if (moving) {
            let id: number | null = i.id;
            while (id !== null) {
                if (id === item?.id) return false;
                id = parents.get(id) ?? null;
            }
        }
        return true;
    });

    return (
        <form
            className="editor"
            onSubmit={async (e) => {
                e.preventDefault();
                const fields = new FormData(e.currentTarget);
                const read = (name: string) =>
                    (fields.get(name) as string | null)?.trim() ?? '';
                const title = read('title'),
                    description = read('description'),
                    parent_id = Number(read('parent')) || null;
                const save = async (op: Operation) => {
                    if (await act(op)) close();
                };
                if (mode === 'Rule') {
                    await save({
                        action: 'rule',
                        item_id: Number(scope) || null,
                        text: read('text'),
                        decision_id: Number(rule) || null,
                    });
                } else if (mode === 'Add') {
                    await save({
                        action: 'add',
                        title,
                        description,
                        parent_id,
                    });
                } else if (item) {
                    const item_id = item.id;
                    if (edit)
                        await save({
                            action: 'edit',
                            item_id,
                            title,
                            description,
                        });
                    if (moving)
                        await save({ action: 'move', item_id, parent_id });
                    if (mode === 'Reference')
                        await save({
                            action: 'link',
                            item_id,
                            label: read('label'),
                            url: read('url'),
                        });
                    if (mode === 'Relate')
                        await save({
                            action: 'relate',
                            item_id,
                            related_id: Number(read('related')),
                        });
                }
            }}
        >
            {(mode === 'Add' || edit) && (
                <>
                    <label>
                        Title
                        <Input
                            required
                            name="title"
                            defaultValue={edit ? item?.title : ''}
                        />
                    </label>
                    <label>
                        Description
                        <Textarea
                            name="description"
                            rows={3}
                            defaultValue={edit ? item?.description : ''}
                        />
                    </label>
                </>
            )}
            {(mode === 'Add' || moving) && (
                <label>
                    Parent
                    <Select
                        name="parent"
                        defaultValue={
                            moving ? (item?.parent_id ?? '') : (item?.id ?? '')
                        }
                    >
                        <option value="">Project root</option>
                        {options.map((i) => (
                            <option key={i.id} value={i.id}>
                                {reference(project, i)} · {i.title}
                            </option>
                        ))}
                    </Select>
                </label>
            )}
            {mode === 'Reference' && (
                <>
                    <label>
                        Label
                        <Input name="label" required />
                    </label>
                    <label>
                        HTTPS address
                        <Input
                            name="url"
                            type="url"
                            pattern="https://.+"
                            placeholder="https://"
                            required
                        />
                    </label>
                </>
            )}
            {mode === 'Relate' && (
                <label>
                    Related item
                    <Select name="related" required>
                        <option value="">Choose an item</option>
                        {options.map((i) => (
                            <option key={i.id} value={i.id}>
                                {reference(project, i)} · {i.title}
                            </option>
                        ))}
                    </Select>
                </label>
            )}
            {mode === 'Rule' && (
                <>
                    <label>
                        Applies to
                        <Select
                            value={scope}
                            onChange={(e) => {
                                setScope(e.target.value);
                                setRule('');
                            }}
                        >
                            <option value="">Whole project</option>
                            {options.map((i) => (
                                <option key={i.id} value={i.id}>
                                    {i.title}
                                </option>
                            ))}
                        </Select>
                    </label>
                    {rules.length > 0 && (
                        <label>
                            Change
                            <Select
                                value={rule}
                                onChange={(e) => setRule(e.target.value)}
                            >
                                <option value="">New rule</option>
                                {rules.map((d) => (
                                    <option value={d.id} key={d.id}>
                                        Replace: {d.text}
                                    </option>
                                ))}
                            </Select>
                        </label>
                    )}
                    <label>
                        Rule
                        <Textarea required name="text" rows={3} />
                    </label>
                </>
            )}
            {stale && (
                <p role="alert">
                    This item changed. Reopen the editor to review the latest
                    version.
                </p>
            )}
            <div className="row">
                <Button type="submit" className="solid" disabled={stale}>
                    {mode === 'Rule'
                        ? 'Review rule'
                        : mode === 'Add'
                          ? 'Add item'
                          : 'Save'}
                </Button>
                <button type="button" onClick={close}>
                    Cancel
                </button>
            </div>
        </form>
    );
}

function Discussion({
    project,
    act,
    visit,
    answer,
    item,
}: Pick<Props, 'project' | 'act' | 'visit' | 'answer' | 'item'>) {
    const [writing, setWriting] = useState(false);
    const scope = (id: number | null) => project.items.find((i) => i.id === id);
    const ancestors = new Set<number | null>([null]);
    let node = item;
    while (node && !ancestors.has(node.id)) {
        ancestors.add(node.id);
        node = scope(node.parent_id);
    }
    const questions = project.questions.filter(
        (q) => !item || ancestors.has(q.item_id),
    );
    const decisions = project.decisions.filter(
        (d) => !item || ancestors.has(d.item_id),
    );
    return (
        <>
            <h3>Open questions · {questions.length}</h3>
            {!questions.length && <small>No open questions.</small>}
            {questions.map((q) => {
                const proposal = q.proposal;
                const source = q.exchange_id
                    ? project.history.filter(
                          (h) => h.exchange_id === q.exchange_id,
                      )
                    : [];
                const decision = project.decisions.find(
                    (d) => d.id === q.decision_id,
                );
                return (
                    <article className="question" key={q.id}>
                        {q.item_id ? (
                            <button onClick={() => visit(q.item_id!)}>
                                <ArrowUpRight size={14} />
                                {scope(q.item_id)?.title}
                            </button>
                        ) : (
                            <small>Whole project</small>
                        )}
                        <p>{q.text}</p>
                        {decision && (
                            <p>
                                <strong>Current rule:</strong> {decision.text}
                            </p>
                        )}
                        {proposal?.action === 'rule' && (
                            <p>
                                <strong>
                                    Proposed rule ·{' '}
                                    {scope(proposal.item_id)?.title ??
                                        'Whole project'}
                                    :
                                </strong>{' '}
                                {proposal.text}
                            </p>
                        )}
                        {proposal?.action === 'archive' && (
                            <small>
                                Before you confirm, move any work you want to
                                keep.
                            </small>
                        )}
                        {!!source.length && (
                            <details>
                                <summary>Source in history</summary>
                                {source.map((h) => (
                                    <p key={h.id}>
                                        <strong>{h.actor}</strong> · {h.message}
                                        <br />
                                        {h.reply}
                                    </p>
                                ))}
                            </details>
                        )}
                        <div className="row">
                            {proposal &&
                                (!decision || proposal.action === 'rule') && (
                                    <button
                                        className="solid"
                                        onClick={() =>
                                            act({
                                                action: 'resolve',
                                                question_id: q.id,
                                                accept: true,
                                            })
                                        }
                                    >
                                        {proposal.action === 'archive'
                                            ? 'Confirm archive'
                                            : proposal.action === 'rule'
                                              ? 'Confirm rule'
                                              : 'Accept'}
                                    </button>
                                )}
                            <button className="soft" onClick={() => answer(q)}>
                                Reply
                            </button>
                            <button
                                onClick={() =>
                                    act({
                                        action: 'resolve',
                                        question_id: q.id,
                                        accept: false,
                                    })
                                }
                            >
                                {proposal ? 'Decline' : 'Close'}
                            </button>
                        </div>
                    </article>
                );
            })}
            <div className="row between">
                <h3>Rules · {decisions.length}</h3>
                <button onClick={() => setWriting(!writing)}>
                    <Plus size={15} />
                    Propose rule
                </button>
            </div>
            {writing && (
                <Editor
                    {...{ act, project }}
                    item={item}
                    mode="Rule"
                    close={() => setWriting(false)}
                />
            )}
            {decisions.map((d) => (
                <article key={d.id}>
                    <small>{scope(d.item_id)?.title ?? 'Whole project'}</small>
                    <p>{d.text}</p>
                </article>
            ))}
        </>
    );
}

type ItemProps = Pick<
    Props,
    'project' | 'busy' | 'act' | 'visit' | 'answer'
> & {
    item: Item;
    expanded: boolean;
    toggle: () => void;
};

export function ItemDetails(props: ItemProps) {
    const { item, busy, act, expanded, toggle } = props;
    const button = useRef<HTMLButtonElement>(null);
    const label = expanded ? 'Collapse details' : 'Expand details';
    return (
        <div
            className="item-details"
            onKeyDown={(e) => {
                if (
                    e.key === 'Escape' &&
                    expanded &&
                    !e.nativeEvent.isComposing
                ) {
                    e.preventDefault();
                    toggle();
                    button.current?.focus({ preventScroll: true });
                }
            }}
        >
            <button
                className="item-expand"
                ref={button}
                aria-label={label}
                title={label}
                aria-expanded={expanded}
                aria-controls="item-details"
                onClick={toggle}
            >
                {expanded ? <Minimize2 /> : <Maximize2 />}
            </button>
            <div className="item-scroll">
                {item.description && (
                    <p className="lens-description">{item.description}</p>
                )}
                <fieldset
                    className="statuses"
                    aria-label="Status"
                    disabled={busy}
                >
                    {(Object.keys(statuses) as Item['status'][]).map(
                        (status) => (
                            <button
                                key={status}
                                aria-pressed={status === item.status}
                                onClick={() =>
                                    status !== item.status &&
                                    act({
                                        action: 'status',
                                        item_id: item.id,
                                        status,
                                    })
                                }
                            >
                                <span className={`dot ${status}`} />
                                {statuses[status]}
                            </button>
                        ),
                    )}
                </fieldset>
                <div id="item-details" className="item-fold" inert={!expanded}>
                    <div className="atlas-ui">
                        <fieldset
                            className="panel-body item-body"
                            disabled={busy}
                        >
                            <ItemActions {...props} />
                        </fieldset>
                    </div>
                </div>
            </div>
        </div>
    );
}

function ItemActions(props: ItemProps) {
    const { item, project, act, visit } = props;
    const [mode, setMode] = useState('');
    const heading = useRef<HTMLButtonElement>(null);
    const trigger = useRef<HTMLButtonElement>(null);
    useLayoutEffect(() => {
        if (mode && heading.current) {
            const back = heading.current;
            back.focus({ preventScroll: true });
            back.closest('.item-scroll')?.scrollTo(0, back.offsetTop - 8);
        } else trigger.current?.focus();
    }, [mode]);
    const show = (name: string) => (event: MouseEvent<HTMLButtonElement>) => {
        trigger.current = event.currentTarget;
        setMode(name);
    };
    const children = project.items.filter((i) => i.parent_id === item.id);
    const related = project.items.filter((i) =>
        item.related_ids.includes(i.id),
    );
    const action = mode && (
        <>
            <div className="item-mode">
                <button
                    className="back-to-item"
                    aria-label="Back to item details"
                    ref={heading}
                    onClick={() => setMode('')}
                >
                    <ChevronLeft />
                </button>
                <h3>
                    {mode === 'Reference'
                        ? 'Add link'
                        : mode === 'Relate'
                          ? 'Relate item'
                          : mode}
                </h3>
                {mode === 'Edit' && (
                    <button
                        className="danger"
                        aria-label="Review archive"
                        title="Review archive"
                        onClick={() =>
                            act({ action: 'archive', item_id: item.id })
                        }
                    >
                        <Archive />
                    </button>
                )}
            </div>
            {mode === 'Item history' ? (
                <Log {...props} scoped />
            ) : mode === 'Questions & rules' ? (
                <Discussion {...props} />
            ) : (
                <Editor
                    {...{ act, item, project, mode }}
                    close={() => setMode('')}
                />
            )}
        </>
    );
    const jump = (i: Item) => (
        <button className="jump" key={i.id} onClick={() => visit(i.id)}>
            <span className={`dot ${i.status}`} />
            {i.title}
            <ChevronRight size={15} />
        </button>
    );
    return (
        <>
            {action}
            <div hidden={!!mode}>
                <div className="item-path">
                    <a
                        className="permalink"
                        title="Permanent link to this item"
                        href={`/projects/${project.id}?item=${item.number}`}
                    >
                        {reference(project, item)}
                    </a>
                    {!!children.length && (
                        <small>
                            {children.filter((i) => i.status === 'done').length}
                            /{children.length} branches done
                        </small>
                    )}
                </div>
                <div className="row item-actions">
                    <button onClick={show('Edit')}>
                        <Pencil size={14} />
                        Edit
                    </button>
                    <button onClick={show('Move')}>
                        <ArrowUpDown size={14} />
                        Move
                    </button>
                    <button onClick={show('Relate')}>
                        <Plus />
                        Relate
                    </button>
                    <button onClick={show('Reference')}>
                        <Link2 />
                        Add link
                    </button>
                </div>
                {!!related.length && (
                    <div className="item-list">
                        <h3>Related</h3>
                        <div>{related.map(jump)}</div>
                    </div>
                )}
                {!!item.links.length && (
                    <div className="item-list">
                        <h3>References</h3>
                        <div>
                            {item.links.map((l) => (
                                <a
                                    key={l.url}
                                    className="jump"
                                    href={l.url}
                                    title={l.url}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                >
                                    {l.label || l.url}
                                    <ArrowUpRight size={15} />
                                </a>
                            ))}
                        </div>
                    </div>
                )}
                <div className="item-footer">
                    <button onClick={show('Questions & rules')}>
                        <MessageSquareText />
                        Questions & rules
                    </button>
                    <button onClick={show('Item history')}>
                        <History />
                        Item history
                    </button>
                </div>
            </div>
        </>
    );
}

const date = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium' });
const time = new Intl.DateTimeFormat(undefined, { timeStyle: 'short' });

function historyLine(change: string) {
    return change
        .replace(/^Added (concept|task) /, 'Added ')
        .replace(
            /: (planned|in_progress|done) → (planned|in_progress|done)$/,
            (_, from: Item['status'], to: Item['status']) =>
                `: ${statuses[from]} → ${statuses[to]}`,
        );
}

function TimelineEntry({
    entry,
    items,
    project,
    act,
    visit,
}: Pick<Props, 'project' | 'act' | 'visit'> & {
    entry: HistoryEntry;
    items: Map<number, Item>;
}) {
    const [expanded, setExpanded] = useState(false);
    const changes = entry.changes;
    const headline =
        changes.find((line) => !line.startsWith('Resolved question:')) ??
        changes[0];
    const when = new Date(entry.created_at);
    const affected = entry.item_ids
        .map((id) => items.get(id))
        .filter((i) => i !== undefined);
    return (
        <li>
            <div className="event-meta">
                <strong>{entry.actor}</strong>
                <time dateTime={entry.created_at} title={when.toLocaleString()}>
                    {time.format(when)}
                </time>
            </div>
            <details onToggle={(e) => setExpanded(e.currentTarget.open)}>
                <summary>
                    <span className="event-title">
                        {headline ? historyLine(headline) : entry.reply}
                    </span>
                    {entry.message && !entry.message.startsWith(headline) && (
                        <span className="event-message">{entry.message}</span>
                    )}
                    <span className="event-toggle">
                        <MessageSquareText size={14} />
                        {expanded
                            ? 'Hide details'
                            : entry.exchange_id
                              ? 'View exchange'
                              : 'View details'}
                        {changes.length > 1 && ` · ${changes.length} changes`}
                        <ChevronRight size={15} />
                    </span>
                </summary>
                {expanded && (
                    <div className="event-body">
                        <div className="event-reply">
                            <strong>Reply</strong>
                            <p>{entry.reply}</p>
                        </div>
                        {changes.length > 1 && (
                            <details>
                                <summary>
                                    All changes · {changes.length}
                                </summary>
                                <ol>
                                    {changes.map((change, index) => (
                                        <li key={index}>
                                            {historyLine(change)}
                                        </li>
                                    ))}
                                </ol>
                            </details>
                        )}
                    </div>
                )}
            </details>
            {affected.length > 1 && (
                <details className="affected-items">
                    <summary>Affected items · {affected.length}</summary>
                    {affected.map((i) => (
                        <button
                            key={i.id}
                            className="jump"
                            onClick={() => visit(i.id)}
                        >
                            <span>
                                <small>{reference(project, i)}</small>
                                {i.title}
                            </span>
                            <ArrowUpRight size={15} />
                        </button>
                    ))}
                </details>
            )}
            <div className="row event-actions">
                {affected.length === 1 && (
                    <button
                        onClick={() => visit(affected[0].id)}
                        title={affected[0].title}
                    >
                        {reference(project, affected[0])}
                        <ArrowUpRight size={14} />
                    </button>
                )}
                {entry.undoable && (
                    <button
                        onClick={() =>
                            act({ action: 'undo', change_id: entry.id })
                        }
                    >
                        <RotateCcw size={14} />
                        Undo
                    </button>
                )}
            </div>
        </li>
    );
}

function Log({
    project,
    item,
    act,
    visit,
    scoped,
}: Pick<Props, 'project' | 'item' | 'act' | 'visit'> & { scoped?: boolean }) {
    const [filter, setFilter] = useState(String(item?.id ?? ''));
    const [actor, setActor] = useState('');
    const [search, setSearch] = useState('');
    const items = new Map(project.items.map((i) => [i.id, i]));
    const query = search.trim().toLowerCase();
    const entries = project.history.filter(
        (h) =>
            (!actor || h.actor === actor) &&
            (!filter || h.item_ids.includes(Number(filter))) &&
            (!query ||
                [
                    h.actor,
                    h.message,
                    h.reply,
                    ...h.changes.map(historyLine),
                ].some((value) => value.toLowerCase().includes(query)) ||
                h.item_ids.some((id) => {
                    const i = items.get(id);
                    return (
                        i &&
                        `${reference(project, i)} ${i.title}`
                            .toLowerCase()
                            .includes(query)
                    );
                })),
    );
    const days = Map.groupBy(entries, (entry) =>
        date.format(new Date(entry.created_at)),
    );
    return (
        <>
            {!scoped && (
                <div className="history-filters">
                    <div className="history-search">
                        <Search size={16} />
                        <Input
                            aria-label="Search history"
                            type="search"
                            placeholder="Search history"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                        />
                    </div>
                    <Select
                        aria-label="Filter by item"
                        value={filter}
                        onChange={(e) => setFilter(e.target.value)}
                    >
                        <option value="">All items</option>
                        {project.items.map((i) => (
                            <option key={i.id} value={i.id}>
                                {i.title}
                            </option>
                        ))}
                    </Select>
                    <Select
                        aria-label="Filter by editor"
                        value={actor}
                        onChange={(e) => setActor(e.target.value)}
                    >
                        <option value="">All editors</option>
                        {[...new Set(project.history.map((h) => h.actor))].map(
                            (a) => (
                                <option key={a}>{a}</option>
                            ),
                        )}
                    </Select>
                </div>
            )}
            <div className="row between history-results">
                <small role="status">
                    {entries.length
                        ? `${entries.length} ${entries.length === 1 ? 'entry' : 'entries'}`
                        : 'No matching changes.'}
                </small>
                {!scoped && (search || actor || filter) && (
                    <button
                        onClick={() => {
                            setSearch('');
                            setActor('');
                            setFilter('');
                        }}
                    >
                        Clear filters
                    </button>
                )}
            </div>
            {[...days].map(([day, events]) => (
                <section key={day} className="timeline">
                    <h3>{day}</h3>
                    <ol>
                        {events.map((entry) => (
                            <TimelineEntry
                                key={entry.id}
                                {...{ entry, items, project, act, visit }}
                            />
                        ))}
                    </ol>
                </section>
            ))}
        </>
    );
}

function Team({
    project,
    user,
    team,
}: Pick<Props, 'project' | 'user' | 'team'>) {
    const owner = project.owner_id === user.id;
    const [sent, setSent] = useState('');
    const [remove, setRemove] = useState<number | null>(null);
    return (
        <>
            {owner && (
                <form
                    className="editor"
                    onSubmit={async (e) => {
                        e.preventDefault();
                        const form = e.currentTarget;
                        const email = (
                            new FormData(form).get('email') as string
                        ).trim();
                        if (await team('invite', { email })) {
                            setSent(email);
                            form.reset();
                        }
                    }}
                >
                    <label>
                        Invite an editor
                        <Input
                            name="email"
                            type="email"
                            placeholder="you@example.com"
                            required
                        />
                    </label>
                    <Button type="submit" className="solid">
                        Send invitation
                    </Button>
                    {sent && (
                        <small role="status">Invitation sent to {sent}.</small>
                    )}
                </form>
            )}
            {project.members.map((m) => (
                <article key={m.id}>
                    <strong>{m.name}</strong> ·{' '}
                    {m.id === project.owner_id ? 'Owner' : 'Editor'}
                    <small>{m.email}</small>
                    {owner &&
                        m.id !== user.id &&
                        (remove === m.id ? (
                            <div className="row">
                                <button
                                    className="danger"
                                    onClick={() =>
                                        team('remove', { user_id: m.id })
                                    }
                                >
                                    Confirm removal
                                </button>
                                <button onClick={() => setRemove(null)}>
                                    Cancel
                                </button>
                            </div>
                        ) : (
                            <button onClick={() => setRemove(m.id)}>
                                Remove access
                            </button>
                        ))}
                </article>
            ))}
        </>
    );
}

export default function Panel(props: Props) {
    const { view, item, busy, close } = props;
    return (
        <aside className="panel" aria-label={view ?? undefined}>
            <div className="row between">
                <h2>{view === 'Questions' ? 'Questions & rules' : view}</h2>
                <button onClick={close} aria-label="Close panel">
                    <X size={19} />
                </button>
            </div>
            <fieldset className="panel-body" key={item?.id} disabled={busy}>
                {view === 'Add item' && <Editor {...props} mode="Add" />}
                {view === 'Team' && <Team {...props} />}
                {view === 'History' && <Log {...props} />}
                {view === 'Questions' && (
                    <Discussion {...props} item={undefined} />
                )}
            </fieldset>
        </aside>
    );
}

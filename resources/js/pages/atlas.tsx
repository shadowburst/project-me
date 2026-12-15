import { Head } from '@inertiajs/react';
import {
    ArrowUp,
    Check,
    ChevronDown,
    ChevronRight,
    CircleHelp,
    History,
    LoaderCircle,
    LogOut,
    Orbit,
    MessageCircle,
    Plus,
    RotateCcw,
    Users,
    X,
} from 'lucide-react';
import {
    lazy,
    Suspense,
    useEffect,
    useEffectEvent,
    useLayoutEffect,
    useRef,
    useState,
} from 'react';
import { flushSync } from 'react-dom';
import { post, useProjectUpdates } from '../atlas/client';
import { Textarea } from '../atlas/Fields';
import Panel, { ItemDetails } from '../atlas/Panel';
import type { View } from '../atlas/Panel';
import { palettes, type Palette } from '../atlas/types';
import type {
    AtlasProps,
    Item,
    Operation,
    Project,
    Question,
    Receipt,
} from '../atlas/types';
import Welcome, { Brand } from '../atlas/Welcome';
import '../atlas/shell.css';

const AtlasMap = lazy(() => import('../atlas/AtlasMap'));
type Result = { project: Project; receipt: Receipt };
type Reveal = { ids: number[]; animate: boolean };

function FocusPath({
    project,
    item,
    select,
}: {
    project: Project;
    item?: Item;
    select: (id: number | null) => void;
}) {
    const ref = useRef<HTMLOListElement>(null);
    const items = new Map(project.items.map((i) => [i.id, i]));
    const path = [];
    for (
        let i: Item | undefined = item;
        i;
        i = i.parent_id === null ? undefined : items.get(i.parent_id)
    )
        path.push(i);
    useLayoutEffect(() => {
        if (ref.current) ref.current.scrollLeft = ref.current.scrollWidth;
    }, [item?.id]);
    if (!item)
        return (
            <div className="focus-path">
                <span className="path-root" aria-current="location">
                    <Orbit size={16} />
                    <span>{project.name}</span>
                </span>
            </div>
        );
    return (
        <div className="focus-path">
            <button
                aria-label={`Return to ${project.name}`}
                title={project.name}
                onClick={() => select(null)}
            >
                <Orbit size={16} />
                <span>{project.name}</span>
            </button>
            <ol aria-label="Map path" ref={ref}>
                {path.reverse().map((i) => (
                    <li key={i.id}>
                        <ChevronRight size={14} />
                        <button
                            aria-current={i === item ? 'location' : undefined}
                            title={i.title}
                            onClick={() => select(i.id)}
                        >
                            <span>
                                {i === item && (
                                    <span className="sr-only">Focus: </span>
                                )}
                                {i.title}
                            </span>
                        </button>
                    </li>
                ))}
            </ol>
            <button
                title="Clear focus"
                aria-label="Clear focus"
                onClick={() => select(null)}
            >
                <X size={14} />
            </button>
        </div>
    );
}

export default function Atlas({
    auth: { user },
    project: initial,
    projects,
    focus,
    login_error,
}: AtlasProps) {
    const [project, setProject] = useState(initial);
    const [palette, setPalette] = useState<Palette>(user?.palette ?? 'chalk');
    const [savingPalette, setSavingPalette] = useState(false);
    const [paletteError, setPaletteError] = useState('');
    const [selected, setSelected] = useState(focus);
    const [view, setView] = useState<View>(null);
    const [reveal, setReveal] = useState<Reveal | null>(
        focus ? { ids: [focus], animate: false } : null,
    );
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(login_error ?? '');
    const [reply, setReply] = useState<Receipt | null>(null);
    const [exchange, setExchange] = useState<number | null>(null);
    const [reading, setReading] = useState(false);
    const [question, setQuestion] = useState<Question | null>(null);
    const [message, setMessage] = useState('');
    const [updated, setUpdated] = useState('');
    const input = useRef<HTMLTextAreaElement>(null);
    const item = project?.items.find((i) => i.id === selected);
    const base = project ? `/projects/${project.id}` : '/';
    const [list, setList] = useState(projects);
    const questions = project?.questions.length ?? 0;
    const change = project?.history.find((h) => h.id === reply?.change_id);
    const affected = project?.items.find((i) => reply?.item_ids.includes(i.id));

    useEffect(() => {
        if (!reply || reading || busy) return;
        const timer = window.setTimeout(
            () => setReply(null),
            Math.max(7000, reply.message.length * 55),
        );
        return () => clearTimeout(timer);
    }, [reply, reading, busy]);

    useEffect(() => {
        if (!user) return;
        const url = new URL(location.href);
        const old = url.searchParams.get('item');
        const number = item?.number.toString() ?? null;
        if (url.pathname === base && old === number) return;
        const replace =
            url.pathname !== base ||
            (old !== null &&
                !project?.items.some((i) => String(i.number) === old));
        url.pathname = base;
        if (number) url.searchParams.set('item', number);
        else url.searchParams.delete('item');
        if (!replace) {
            history.pushState({ atlas: base }, '', url);
            return;
        }
        // Let Inertia finish writing the initial page before normalizing the URL.
        const frame = requestAnimationFrame(() =>
            history.replaceState({ atlas: base }, '', url),
        );
        return () => cancelAnimationFrame(frame);
    }, [base, item?.number, user, project]);

    const restore = useEffectEvent((event: Event) => {
        if (!project || location.pathname !== base) return;
        event.preventDefault();
        const number = new URLSearchParams(location.search).get('item');
        const target = project.items.find((i) => String(i.number) === number);
        if (number && !target) history.replaceState({ atlas: base }, '', base);
        select(target?.id ?? null);
    });
    useEffect(() => {
        window.addEventListener('atlas:restore', restore);
        return () => window.removeEventListener('atlas:restore', restore);
    }, []);
    useProjectUpdates(project, (next) => {
        setProject(next);
        setReply(null);
        if (!next.history.some((h) => h.exchange_id === exchange))
            setExchange(null);
        setUpdated('Map updated by another editor');
        if (selected && !next.items.some((i) => i.id === selected)) {
            setSelected(null);
            setView(null);
        }
        if (question && !next.questions.some((q) => q.id === question.id)) {
            setQuestion(null);
            setUpdated(
                'Another editor closed this question. Review your message before sending.',
            );
        }
    });

    async function run(task: () => Promise<void>) {
        if (busy) return false;
        setBusy(true);
        setError('');
        setUpdated('');
        try {
            await task();
            return true;
        } catch (e) {
            setError(e instanceof Error ? e.message : 'Please try again.');
            return false;
        } finally {
            setBusy(false);
        }
    }

    function focusItem(id: number | null) {
        setSelected(id);
        setView(null);
        setQuestion(null);
        setReveal(null);
    }
    function transition(id: number | null, change: () => void) {
        if (
            !document.startViewTransition ||
            matchMedia('(prefers-reduced-motion: reduce)').matches
        ) {
            change();
            return;
        }
        const out = id === null || item?.parent_id === id;
        const label =
            id !== selected &&
            document.querySelector<HTMLElement>(
                out ? '.lens.center .lens-label' : `[data-branch="${id}"]`,
            );
        const oldTitle = label && label.querySelector('.lens-title')!;
        const title = oldTitle && oldTitle.getBoundingClientRect();
        const oldStyle = oldTitle && getComputedStyle(oldTitle);
        const fontSize = oldStyle && parseFloat(oldStyle.fontSize);
        const singleLine =
            title &&
            oldStyle &&
            title.height <= parseFloat(oldStyle.lineHeight) + 1;
        // The live label travels with the camera. Exclude its old copy from the fading map.
        if (label) label.style.viewTransitionName = 'old-label';
        document.documentElement.style.removeProperty('--depart-transform');
        document.documentElement.style.removeProperty('--depart-hole');
        const transition = document.startViewTransition(() => {
            if (label) label.style.removeProperty('view-transition-name');
            flushSync(change);
            if (!title || !fontSize) return;
            const next = document.querySelector<HTMLElement>(
                out
                    ? `[data-branch="${selected}"] .lens-title`
                    : '.lens.center .lens-title',
            );
            if (!next) return;
            const rect = next.getBoundingClientRect();
            const style = getComputedStyle(next);
            // Match the exact width unless wrapping changes the shape of the title.
            const scale =
                singleLine &&
                rect.width &&
                rect.height <= parseFloat(style.lineHeight) + 1
                    ? title.width / rect.width
                    : fontSize / parseFloat(style.fontSize);
            const dx = title.x - rect.x + (title.width - rect.width) / 2;
            const dy = title.y - rect.y + (title.height - rect.height) / 2;
            next.animate(
                [
                    {
                        transform: `translate(${dx}px, ${dy}px) scale(${scale})`,
                    },
                    { transform: 'none' },
                ],
                { duration: 390, easing: 'cubic-bezier(.27,.01,.18,1)' },
            );
        });
        // A faster navigation can replace the animation before its first frame.
        void transition.ready.catch((error) => {
            if (error.name !== 'AbortError') throw error;
        });
    }
    function select(id: number | null) {
        setReply(null);
        transition(id, () => focusItem(id));
    }
    function startOver() {
        setReply(null);
        setExchange(null);
        setQuestion(null);
        setMessage('');
        setError('');
    }
    function updateProject(next: Project) {
        setProject((current) =>
            current?.id === next.id && current.version > next.version
                ? current
                : next,
        );
    }
    function receive({ project: next, receipt }: Result) {
        updateProject(next);
        if (!project)
            setList([{ id: next.id, name: next.name, key: next.key }, ...list]);
        setReply(receipt);
        setExchange(receipt.exchange_id);
        setReading(false);
        setQuestion(null);
        const ids = receipt.item_ids.filter(
            (id) => !project?.items.some((i) => i.id === id),
        );
        if (ids.length) {
            const first = next.items.find((i) => i.id === ids[0]);
            focusItem(first?.parent_id ?? null);
            setReveal({ ids, animate: true });
        }
        if (selected && !next.items.some((i) => i.id === selected))
            focusItem(null);
        if (
            next.questions.some(
                (q) => !project?.questions.some((old) => old.id === q.id),
            )
        )
            setView('Questions');
    }
    function act(op: Operation) {
        return run(async () => {
            receive(
                await post<Result>(`${base}/actions`, {
                    version: project?.version,
                    ...op,
                }),
            );
        });
    }
    function create(data: object) {
        return run(async () => receive(await post<Result>('/projects', data)));
    }
    function answer(q: Question) {
        startOver();
        focusItem(q.item_id);
        setQuestion(q);
        input.current?.focus();
    }
    async function choosePalette(next: Palette) {
        if (next === palette || savingPalette) return;
        const previous = palette;
        setPalette(next);
        setSavingPalette(true);
        setPaletteError('');
        try {
            await post('/preferences/palette', { palette: next });
        } catch (e) {
            setPalette(previous);
            setPaletteError(
                e instanceof Error ? e.message : 'Could not save your palette.',
            );
        } finally {
            setSavingPalette(false);
        }
    }
    const account = user && (
        <div className="account">
            <button
                popoverTarget="account-menu"
                className="avatar"
                aria-label="Account"
                title={user.email}
            >
                {user.name.slice(0, 1).toUpperCase()}
            </button>
            <div popover="auto" id="account-menu" className="menu">
                <strong>{user.name}</strong>
                <small>{user.email}</small>
                <fieldset className="palette-list">
                    <legend>Color scheme</legend>
                    {(Object.keys(palettes) as Palette[]).map((id) => (
                        <button
                            key={id}
                            aria-pressed={palette === id}
                            aria-disabled={savingPalette}
                            onClick={() => choosePalette(id)}
                        >
                            <span
                                className="palette-sample"
                                data-palette={id}
                                aria-hidden="true"
                            />
                            {palettes[id]}
                            {palette === id && <Check size={16} />}
                        </button>
                    ))}
                    {paletteError && <small role="alert">{paletteError}</small>}
                </fieldset>
                <button
                    disabled={busy}
                    onClick={() =>
                        run(async () => {
                            await post('/logout');
                            location.assign('/');
                        })
                    }
                >
                    <LogOut size={16} />
                    Sign out
                </button>
            </div>
        </div>
    );
    const switcher = user && list.length > 0 && (
        <>
            <button
                className="switch"
                popoverTarget="project-menu"
                aria-label="Switch projects"
            >
                <span>{project?.name ?? 'Projects'}</span>
                <ChevronDown size={16} />
            </button>
            <div popover="auto" id="project-menu" className="menu">
                <small>Your projects</small>
                {list.map((p) => (
                    <a key={p.id} href={`/projects/${p.id}`}>
                        {p.name}
                        {project?.id === p.id && <Check size={16} />}
                    </a>
                ))}
                {project && (
                    <button
                        disabled={busy}
                        popoverTarget="project-menu"
                        popoverTargetAction="hide"
                        onClick={() => {
                            startOver();
                            focusItem(null);
                            setProject(null);
                        }}
                    >
                        <Orbit size={17} />
                        New project
                    </button>
                )}
            </div>
        </>
    );
    if (!project || !user)
        return (
            <main className="atlas atlas-ui opening" data-palette={palette}>
                <Head title={user ? 'New project' : 'Sign in'} />
                <header>
                    <Brand />
                    {switcher}
                    {account}
                </header>
                <Welcome
                    signedIn={!!user}
                    busy={busy}
                    error={error}
                    example={() => create({ example: true })}
                    submit={(value) =>
                        user
                            ? create({ message: value })
                            : run(() => post('/login', { email: value }))
                    }
                />
            </main>
        );

    return (
        <main className="atlas workspace" data-palette={palette}>
            <Head
                title={item ? `${item.title} · ${project.name}` : project.name}
            />
            <Suspense
                fallback={
                    <span className="sr-only" role="status">
                        Opening map…
                    </span>
                }
            >
                <AtlasMap
                    project={project}
                    expanded={view === 'Item'}
                    details={
                        item && (
                            <ItemDetails
                                {...{ item, project, busy, act, answer }}
                                expanded={view === 'Item'}
                                toggle={() => {
                                    setReply(null);
                                    setView(view === 'Item' ? null : 'Item');
                                }}
                                visit={select}
                            />
                        )
                    }
                    selected={selected}
                    onSelect={select}
                    reveal={reveal}
                />
            </Suspense>
            <div className="atlas-ui chrome">
                <header>
                    <Brand />
                    {switcher}
                    <nav>
                        <button
                            aria-label="Add item"
                            title="Add item"
                            aria-pressed={view === 'Add item'}
                            onClick={() =>
                                setView(view === 'Add item' ? null : 'Add item')
                            }
                        >
                            <Plus size={18} />
                            <span>Add</span>
                        </button>
                        <button
                            aria-label={`Questions and rules, ${questions} open`}
                            title="Questions and rules"
                            aria-pressed={view === 'Questions'}
                            onClick={() =>
                                setView(
                                    view === 'Questions' ? null : 'Questions',
                                )
                            }
                        >
                            <CircleHelp size={18} />
                            <span>Questions</span>
                            {questions > 0 && <b>{questions}</b>}
                        </button>
                        <button
                            aria-label="History"
                            title="History"
                            aria-pressed={view === 'History'}
                            onClick={() =>
                                setView(view === 'History' ? null : 'History')
                            }
                        >
                            <History size={18} />
                            <span>History</span>
                        </button>
                        <button
                            aria-label="Team"
                            title="Team"
                            aria-pressed={view === 'Team'}
                            onClick={() =>
                                setView(view === 'Team' ? null : 'Team')
                            }
                        >
                            <Users size={18} />
                            <span>Team</span>
                        </button>
                    </nav>
                    {account}
                </header>
                <section className="composer" aria-label="Project chat">
                    <form
                        onSubmit={async (e) => {
                            e.preventDefault();
                            if (!message.trim()) return;
                            if (
                                await run(async () =>
                                    receive(
                                        await post<Result>(`${base}/chat`, {
                                            version: project.version,
                                            message: message.trim(),
                                            item_id: item?.id,
                                            exchange_id:
                                                question?.exchange_id ??
                                                exchange ??
                                                undefined,
                                            question_id: question?.id,
                                        }),
                                    ),
                                )
                            )
                                setMessage('');
                        }}
                    >
                        <MessageCircle size={19} />
                        <Textarea
                            aria-label="Message"
                            ref={input}
                            rows={1}
                            placeholder={
                                question
                                    ? 'Answer the question…'
                                    : 'Ask or change anything…'
                            }
                            readOnly={busy}
                            value={message}
                            onChange={(e) => setMessage(e.target.value)}
                            onKeyDown={(e) => {
                                if (
                                    e.key === 'Enter' &&
                                    !e.shiftKey &&
                                    !e.nativeEvent.isComposing
                                ) {
                                    e.preventDefault();
                                    e.currentTarget.form?.requestSubmit();
                                }
                            }}
                        />
                        <button
                            className="solid"
                            disabled={busy || !message.trim()}
                            aria-label="Send"
                        >
                            {busy ? (
                                <LoaderCircle size={19} className="working" />
                            ) : (
                                <ArrowUp size={19} />
                            )}
                        </button>
                    </form>
                    <FocusPath project={project} item={item} select={select} />
                    {question && (
                        <button
                            className="chip"
                            title="Clear question"
                            onClick={() => select(null)}
                        >
                            <span>{question.text}</span>
                            <X size={14} />
                        </button>
                    )}
                    {busy && (
                        <span className="sr-only" role="status">
                            Working…
                        </span>
                    )}
                </section>
                {view && view !== 'Item' && (
                    <Panel
                        key={view}
                        {...{
                            view,
                            user,
                            project,
                            item,
                            act,
                            answer,
                            busy,
                        }}
                        team={(action, data) =>
                            run(async () =>
                                updateProject(
                                    await post<Project>(
                                        `${base}/${action}`,
                                        data,
                                    ),
                                ),
                            )
                        }
                        visit={select}
                        close={() => transition(selected, () => setView(null))}
                    />
                )}
                {reply && !error && !updated && (
                    <div
                        className="notice receipt"
                        onMouseEnter={() => setReading(true)}
                        onMouseLeave={(e) =>
                            setReading(e.currentTarget.matches(':focus-within'))
                        }
                        onFocus={() => setReading(true)}
                        onBlur={(e) =>
                            setReading(e.currentTarget.matches(':hover'))
                        }
                    >
                        <p role="status">{reply.message}</p>
                        {affected && affected.id !== selected && change && (
                            <button
                                onClick={() => {
                                    focusItem(
                                        reply.item_ids.length === 1
                                            ? affected.id
                                            : affected.parent_id,
                                    );
                                    setReveal({
                                        ids: reply.item_ids,
                                        animate: false,
                                    });
                                }}
                            >
                                Show
                            </button>
                        )}
                        {change?.undoable ? (
                            <button
                                disabled={busy}
                                onClick={() =>
                                    act({
                                        action: 'undo',
                                        change_id: change.id,
                                    })
                                }
                            >
                                <RotateCcw size={14} /> Undo
                            </button>
                        ) : (
                            <button
                                onClick={() => {
                                    setView('History');
                                    setReply(null);
                                }}
                            >
                                History
                            </button>
                        )}
                        <button
                            aria-label="Dismiss exchange"
                            title="Dismiss exchange"
                            className="dismiss"
                            onClick={() => {
                                setReply(null);
                                setExchange(null);
                            }}
                        >
                            <X size={16} />
                        </button>
                    </div>
                )}
                {(error || updated) && (
                    <div className="notice" role={error ? 'alert' : 'status'}>
                        {error || updated}
                        <button
                            aria-label="Dismiss notice"
                            onClick={() => {
                                setUpdated('');
                                setError('');
                            }}
                        >
                            <X size={17} />
                        </button>
                    </div>
                )}
            </div>
        </main>
    );
}

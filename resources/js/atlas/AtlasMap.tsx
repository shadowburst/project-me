import { CircleHelp, ListTree, Maximize, Minus, Plus, X } from 'lucide-react';
import {
    memo,
    useEffect,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
} from 'react';
import { frame, mountMap, type Camera, type Size } from './mapCamera';
import {
    connections,
    radius,
    seed,
    tree,
    type Edge,
    type Positions,
} from './mapLayout';
import { StatusIcon } from './StatusIcon';
import type { Item, Project } from './types';
import './map.css';

type Props = {
    project: Project;
    selected: number | null;
    onSelect: (id: number | null) => void;
    details: React.ReactNode;
    picking: boolean;
    reveal: number[] | null;
};

function useLayout(edges: Edge[], branches: Project['branches']) {
    const [preview] = useState(() => branches && seed(branches));
    const topology = useMemo(
        () => (branches ? null : JSON.stringify(edges)),
        [edges, branches],
    );
    const previous = useRef<Positions>(new Map());
    const [layout, setLayout] = useState<{
        topology: string;
        positions: Positions;
    }>();
    useEffect(() => {
        if (!topology) return;
        const worker = new Worker(
            new URL('./mapLayout.worker.ts', import.meta.url),
            { type: 'module' },
        );
        worker.onmessage = ({ data }: MessageEvent<Positions>) => {
            previous.current = data;
            setLayout({ topology, positions: data });
            worker.terminate();
        };
        worker.postMessage({
            edges: JSON.parse(topology),
            previous: previous.current,
        });
        return () => worker.terminate();
    }, [topology]);
    return {
        positions: layout?.positions ?? preview,
        previewing: !!preview && !layout,
        ready: layout?.topology === topology,
    };
}

type Node = {
    id: number;
    title: string;
    item?: Item;
    depth: number;
    tone: number;
    question: boolean;
    x: number;
    y: number;
};

const Network = memo(function Network({
    nodes,
    edges,
    selected,
    neighbors,
}: {
    nodes: Node[];
    edges: Edge[];
    selected: number | null;
    neighbors: Set<number>;
}) {
    const byId = new Map(nodes.map((node) => [node.id, node]));
    // Batch nearby links so the browser can skip groups outside the viewport.
    const strokes = new Map<
        string,
        { tone: number; style: string; segments: string[] }
    >();
    for (const { source, target, related } of edges) {
        const a = byId.get(source);
        const b = byId.get(target);
        if (!a || !b) continue;
        const active = selected === source || selected === target;
        const tone = b.tone;
        const style = `edge${related ? ' related' : ''}${active ? ' active' : ''}`;
        const key = `${style}-${tone}-${Math.floor(b.x / 800)}-${Math.floor(b.y / 800)}`;
        const stroke = strokes.get(key) ?? { tone, style, segments: [] };
        const bend = related
            ? `Q${(a.x + b.x) / 2 + (b.y - a.y) * 0.18},${(a.y + b.y) / 2 - (b.x - a.x) * 0.18}`
            : 'L';
        stroke.segments.push(`M${a.x},${a.y}${bend} ${b.x},${b.y}`);
        strokes.set(key, stroke);
    }
    return (
        <>
            {Array.from(strokes, ([key, stroke]) => (
                <path
                    key={key}
                    className={stroke.style}
                    style={{ '--tone': stroke.tone } as React.CSSProperties}
                    d={stroke.segments.join('')}
                />
            ))}
            {nodes.map((node) => (
                <circle
                    key={node.id}
                    data-node={node.id}
                    data-depth={node.depth}
                    className={`vertex${node.id === selected ? ' selected' : neighbors.has(node.id) ? ' neighbor' : ''}`}
                    cx={node.x}
                    cy={node.y}
                    r={radius(node.depth)}
                    style={{ '--tone': node.tone } as React.CSSProperties}
                >
                    <title>{node.title}</title>
                </circle>
            ))}
        </>
    );
});

// Keep text at screen size. Reserve space for dots first, then place titles in priority order.
function labels(nodes: Node[], camera: Camera, size: Size) {
    const { width, height } = size;
    const occupied = new Set<number>();
    const stride = Math.ceil(width / 8) + 2;
    function box(x: number, y: number, w: number, h: number, mark: boolean) {
        for (let row = Math.floor(y / 8); row < (y + h) / 8; row++) {
            for (let col = Math.floor(x / 8); col < (x + w) / 8; col++) {
                const cell = row * stride + col;
                if (mark) occupied.add(cell);
                else if (occupied.has(cell)) return false;
            }
        }
        return true;
    }
    const visible = [];
    for (const node of nodes) {
        const x = width / 2 + (node.x - camera.x) * camera.scale;
        const y = height / 2 + (node.y - camera.y) * camera.scale;
        const r = radius(node.depth) * camera.scale;
        if (x < 0 || y < 0 || x > width || y > height) continue;
        box(x - r, y - r, 2 * r, 2 * r, true);
        if (r >= 5 || node.depth <= 1) visible.push({ node, x, y, r });
    }
    const placed = [];
    for (const { node, x, y, r } of visible) {
        const w = Math.min(
            196,
            width,
            34 + node.title.length * 7 + (node.question ? 18 : 0),
        );
        const offsets = node.depth <= 1 ? [0, -w / 4, w / 4] : [0];
        placement: for (const offset of offsets) {
            const left = Math.max(0, Math.min(width - w, x - w / 2 + offset));
            for (const top of [y + r + 8, y - r - 36]) {
                if (
                    top < 0 ||
                    top + 28 > height ||
                    !box(left, top, w, 28, false)
                )
                    continue;
                box(left, top, w, 28, true);
                placed.push({ node, left, top, width: w });
                break placement;
            }
        }
    }
    return placed;
}

export default function AtlasMap({
    project,
    selected,
    onSelect,
    details,
    picking,
    reveal,
}: Props) {
    const scene = useRef<HTMLDivElement>(null);
    const camera = useRef<ReturnType<typeof mountMap> | null>(null);
    const outline = useRef<HTMLDialogElement>(null);
    const [open, setOpen] = useState(false);
    const [size, setSize] = useState({ width: 0, height: 0 });
    const [view, setView] = useState<Camera>({ x: 0, y: 0, scale: 1 });
    const { outline: rows, children } = useMemo(
        () => tree(project.items),
        [project.items],
    );
    const edges = useMemo(() => connections(project.items), [project.items]);
    const { positions, ready, previewing } = useLayout(edges, project.branches);
    const focus = project.items.find((item) => item.id === selected);
    const count = children.get(selected)?.length ?? 0;
    const neighbors = useMemo(() => {
        const ids = new Set<number>();
        for (const edge of edges) {
            if (edge.source === selected) ids.add(edge.target);
            if (edge.target === selected) ids.add(edge.source);
        }
        return ids;
    }, [edges, selected]);
    const nodes = useMemo(() => {
        const questions = new Set(project.questions.map((q) => q.item_id));
        const all: Node[] = [
            {
                id: 0,
                title: project.name,
                depth: 0,
                tone: 0,
                question: questions.has(null),
                x: 0,
                y: 0,
            },
        ];
        for (const row of rows) {
            const { id, title } = row.item;
            const point = positions?.get(id);
            if (point)
                all.push({
                    ...row,
                    id,
                    title,
                    question: questions.has(id),
                    ...point,
                });
        }
        const priority = (node: Node) =>
            node.id === selected
                ? -2
                : neighbors.has(node.id)
                  ? -1
                  : node.depth;
        return all.sort((a, b) => priority(a) - priority(b));
    }, [positions, rows, selected, neighbors, project.questions, project.name]);

    function measure() {
        const element = scene.current!;
        const width = element.clientWidth;
        const height = element.clientHeight;
        setSize((old) =>
            old.width === width && old.height === height
                ? old
                : { width, height },
        );
    }
    useLayoutEffect(measure, [selected, picking]);
    useLayoutEffect(() => {
        const element = scene.current!;
        const map = mountMap(element, setView);
        camera.current = map;
        const workspace = element.closest<HTMLElement>('.workspace')!;
        const composer = workspace.querySelector<HTMLElement>('.composer')!;
        const resize = () => {
            workspace.style.setProperty(
                '--panel-top',
                `${composer.getBoundingClientRect().bottom + 12}px`,
            );
            measure();
        };
        let pending = 0;
        const observer = new ResizeObserver(() => {
            cancelAnimationFrame(pending);
            pending = requestAnimationFrame(resize);
        });
        observer.observe(composer);
        observer.observe(element);
        resize();
        return () => {
            cancelAnimationFrame(pending);
            observer.disconnect();
            map.destroy();
        };
    }, []);
    useLayoutEffect(() => {
        if (open) outline.current?.showModal();
    }, [open]);

    const last = useRef<{
        selected: number | null;
        reveal: number[] | null;
        size: Size;
        previewing: boolean;
    }>(null);
    const keepView = useRef(false);
    function focusScale() {
        const element = scene.current!;
        return Math.max(
            camera.current!.scale,
            Math.min(
                1.45,
                element.clientWidth / 510,
                element.clientHeight / 510,
            ),
        );
    }
    useLayoutEffect(() => {
        if (
            (!ready && !previewing) ||
            !positions ||
            !size.width ||
            !size.height
        )
            return;
        const map = camera.current!;
        const overview = frame(positions.values(), size);
        map.setMinimum(overview.scale * 0.6);
        const old = last.current;
        last.current = { selected, reveal, size, previewing };
        const changed =
            !old || old.selected !== selected || old.reveal !== reveal;
        if (keepView.current && selected === null && !reveal) return;
        keepView.current = false;
        if (!changed) {
            if (map.manual) return;
            if (
                old.previewing === previewing &&
                (old.size === size || selected !== null)
            )
                return;
        }
        const point = positions.get(selected ?? 0);
        if (!point) return;
        const added = reveal?.flatMap((id) => positions.get(id) ?? []) ?? [];
        if (added.length && added.length < positions.size - 1) {
            map.show(frame([point, ...added], size), !!old && changed);
        } else if (selected !== null) {
            map.show({ ...point, scale: focusScale() }, !!old && changed);
        } else map.show(overview, !!old && changed);
    }, [positions, ready, previewing, selected, reveal, size]);

    function choose(id: number | null, preserve = false) {
        scene.current?.focus({ preventScroll: true });
        keepView.current = preserve;
        if (id === selected && positions) {
            const map = camera.current!;
            map.show(
                id === null
                    ? frame(positions.values(), size)
                    : {
                          ...positions.get(id)!,
                          scale: focusScale(),
                      },
                true,
            );
        }
        onSelect(id);
    }
    function clear() {
        if (selected === null || picking) return;
        choose(null, true);
    }
    // Let the compositor move the drawing between scale steps. Repaint at each step for sharp lines.
    const basis = 2 ** Math.floor(Math.log2(view.scale));
    const tileWidth = Math.max(1, size.width);
    const tileHeight = Math.max(1, size.height);
    const originX = tileWidth * (1 - Math.round((view.x * basis) / tileWidth));
    const originY =
        tileHeight * (1 - Math.round((view.y * basis) / tileHeight));
    return (
        <div
            className="atlas-map"
            onKeyDown={(event) => {
                if (
                    open ||
                    event.defaultPrevented ||
                    event.ctrlKey ||
                    event.altKey ||
                    event.metaKey
                )
                    return;
                const map = camera.current!;
                switch (event.key) {
                    case 'Escape':
                        clear();
                        break;
                    case 'Home':
                    case '0':
                        choose(null);
                        break;
                    case 'ArrowLeft':
                        map.pan(80, 0);
                        break;
                    case 'ArrowRight':
                        map.pan(-80, 0);
                        break;
                    case 'ArrowUp':
                        map.pan(0, 80);
                        break;
                    case 'ArrowDown':
                        map.pan(0, -80);
                        break;
                    case '-':
                        map.zoom(0.8);
                        break;
                    case '=':
                    case '+':
                        map.zoom(1.25);
                        break;
                    default:
                        return;
                }
                event.preventDefault();
            }}
        >
            <div
                className="map-scene"
                ref={scene}
                tabIndex={0}
                role="application"
                aria-label={`${project.name} map. Arrow keys pan. Plus and minus zoom. Home fits the map. Use the outline to select any node.`}
                aria-busy={!ready}
                onClick={(event) => {
                    const target = (
                        event.target as Element
                    ).closest<HTMLElement>('[data-node]');
                    if (target)
                        return choose(Number(target.dataset.node) || null);
                    // Give small circles a usable touch target without covering a closer node.
                    const rect = event.currentTarget.getBoundingClientRect();
                    const x = event.clientX - rect.x - size.width / 2;
                    const y = event.clientY - rect.y - size.height / 2;
                    let nearest;
                    let distance = 12;
                    for (const node of nodes) {
                        const d = Math.hypot(
                            (node.x - view.x) * view.scale - x,
                            (node.y - view.y) * view.scale - y,
                        );
                        if (d < distance) {
                            nearest = node;
                            distance = d;
                        }
                    }
                    if (nearest) choose(nearest.id || null);
                    else clear();
                }}
            >
                {positions ? (
                    <>
                        <div
                            className="map-plane"
                            style={{
                                transform: `translate(${size.width / 2}px, ${size.height / 2}px) scale(${view.scale / basis}) translate(${-originX - view.x * basis}px, ${-originY - view.y * basis}px)`,
                            }}
                        >
                            <svg
                                className={`network${nodes.length > 200 ? ' dense' : ''}`}
                                aria-hidden="true"
                                style={
                                    {
                                        '--unit': `${1 / basis}px`,
                                    } as React.CSSProperties
                                }
                            >
                                <g
                                    transform={`translate(${originX} ${originY}) scale(${basis})`}
                                >
                                    <Network
                                        {...{
                                            nodes,
                                            edges,
                                            selected,
                                            neighbors,
                                        }}
                                    />
                                </g>
                            </svg>
                        </div>
                        {labels(nodes, view, size).map(({ node, ...style }) => (
                            <button
                                key={node.id}
                                data-node={node.id}
                                className="lens-label"
                                style={style}
                                title={node.title}
                                aria-current={node.id === selected}
                                aria-label={
                                    node.id
                                        ? `Explore ${node.title}`
                                        : `Return to ${project.name} overview`
                                }
                            >
                                {node.item && (
                                    <StatusIcon status={node.item.status} />
                                )}
                                <span className="lens-title">{node.title}</span>
                                {node.question && (
                                    <CircleHelp aria-label="Open question" />
                                )}
                            </button>
                        ))}
                        {!rows.length && (
                            <p className="empty-map">
                                Add your first idea above
                            </p>
                        )}
                    </>
                ) : (
                    <p role="status">Arranging map…</p>
                )}
            </div>
            {(focus || picking) && (
                <aside className="focus-card" aria-label="Node details">
                    <h2>{focus?.title ?? project.name}</h2>
                    <p className="lens-meta">
                        {focus &&
                            `Level ${rows.find((row) => row.item.id === selected)?.depth} · `}
                        {project.branches
                            ? 'Loading branches…'
                            : `${count} ${count === 1 ? 'branch' : 'branches'}`}
                        {!!focus?.related_ids.length &&
                            ` · ${focus.related_ids.length} related`}
                    </p>
                    {details}
                </aside>
            )}
            <div className="map-tools" role="group" aria-label="Map controls">
                <button
                    aria-label="Map outline"
                    title="Map outline"
                    onClick={() => setOpen(true)}
                >
                    <ListTree />
                </button>
                <button
                    aria-label="Zoom out"
                    title="Zoom out (−)"
                    onClick={() => camera.current?.zoom(0.8)}
                >
                    <Minus />
                </button>
                <button
                    aria-label="Zoom in"
                    title="Zoom in (+)"
                    onClick={() => camera.current?.zoom(1.25)}
                >
                    <Plus />
                </button>
                <button
                    aria-label="Fit map"
                    title="Fit map (Home)"
                    onClick={() => choose(null)}
                >
                    <Maximize />
                </button>
            </div>
            {open && (
                <dialog
                    ref={outline}
                    className="map-index"
                    aria-label="Map outline"
                    onClose={() => setOpen(false)}
                >
                    <header>
                        <h2>{project.name}</h2>
                        <button
                            aria-label="Close outline"
                            onClick={() => outline.current?.close()}
                        >
                            <X />
                        </button>
                    </header>
                    <ol>
                        {rows.map(({ item, depth }) => (
                            <li
                                key={item.id}
                                style={{
                                    paddingInlineStart:
                                        Math.min(depth - 1, 8) * 14,
                                }}
                            >
                                <button
                                    aria-current={item.id === selected}
                                    aria-label={`${item.title}, level ${depth}, ${item.status.replace('_', ' ')}`}
                                    onClick={() => {
                                        outline.current?.close();
                                        choose(item.id);
                                    }}
                                >
                                    <StatusIcon status={item.status} />
                                    {item.title}
                                </button>
                            </li>
                        ))}
                    </ol>
                    {!rows.length && <p>No nodes yet.</p>}
                </dialog>
            )}
        </div>
    );
}

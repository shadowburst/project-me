import type { Item } from './types';

// Item IDs are positive. Zero represents the project in the drawing only.
export type Edge = { source: number; target: number; related: boolean };
export type Point = { x: number; y: number };
export type Positions = Map<number, Point>;

// Use the full tree for spacing even while only the first branches have arrived.
export function seed(
    children: Record<number, number[]>,
    previous: Positions = new Map(),
) {
    const order = [0];
    for (const id of order)
        for (const child of children[id] ?? []) order.push(child);
    const weights = new Map<number, number>();
    for (const id of order.reverse()) {
        const group = children[id] ?? [];
        weights.set(
            id,
            1 + group.reduce((sum, child) => sum + weights.get(child)!, 0),
        );
    }
    const positions: Positions = new Map([[0, { x: 0, y: 0 }]]);
    for (const [parent, point] of positions) {
        const group = children[parent] ?? [];
        const distance = Math.min(
            68 * Math.sqrt(weights.get(parent)!),
            220 * group.length,
        );
        group.forEach((id, i) => {
            const angle = (i * 2 * Math.PI) / group.length;
            positions.set(
                id,
                previous.get(id) ?? {
                    x:
                        point.x +
                        Math.cos(angle) * distance * (parent === 0 ? 1.4 : 1),
                    y: point.y + Math.sin(angle) * distance,
                },
            );
        });
    }
    return positions;
}

export function tree(items: Item[]) {
    const children = new Map<number | null, Item[]>();
    for (const item of items) {
        const group = children.get(item.parent_id) ?? [];
        group.push(item);
        children.set(item.parent_id, group);
    }
    const outline = [];
    const stack = (children.get(null) ?? [])
        .map((item, i) => ({ item, depth: 1, tone: (i + 1) * 137.5 }))
        .reverse();
    while (stack.length) {
        const row = stack.pop()!;
        outline.push(row);
        const group = children.get(row.item.id) ?? [];
        for (let i = group.length - 1; i >= 0; i--)
            stack.push({
                item: group[i],
                depth: row.depth + 1,
                tone: row.tone,
            });
    }
    return { children, outline };
}

export function connections(items: Item[]) {
    const ids = new Set(items.map((item) => item.id));
    const edges: Edge[] = [];
    for (const { id, parent_id, related_ids } of items) {
        edges.push({ source: parent_id ?? 0, target: id, related: false });
        // Relations are stored on both ends.
        for (const other of related_ids)
            if (id < other && ids.has(other))
                edges.push({ source: id, target: other, related: true });
    }
    return edges;
}

export function radius(depth: number) {
    return 8 + 26 * 0.58 ** depth;
}

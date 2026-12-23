import {
    forceCollide,
    forceLink,
    forceManyBody,
    forceSimulation,
} from 'd3-force';
import { seed, type Edge, type Point, type Positions } from './mapLayout';

type Body = Point & { id: number; fx?: number; fy?: number };

self.onmessage = ({
    data,
}: MessageEvent<{ edges: Edge[]; previous: Positions }>) => {
    const { edges, previous } = data;
    const children: Record<number, number[]> = {};
    for (const { source, target, related } of edges) {
        if (!related) (children[source] ??= []).push(target);
    }
    const nodes: Body[] = Array.from(
        seed(children, previous),
        ([id, point]) => ({ id, ...point }),
    );
    nodes[0].fx = nodes[0].fy = 0;
    const large = nodes.length > 200;
    // Keep the main branches in place as their children fill in.
    const roots = children[0]?.length ?? 0;
    if (large && roots <= 64) {
        for (const node of nodes.slice(1, roots + 1)) {
            node.fx = node.x;
            node.fy = node.y;
        }
    }
    const links = forceLink<Body, Edge>(edges)
        .id((node) => node.id)
        .distance((edge) => (edge.related ? 180 : 135))
        .strength((edge) => (edge.related ? 0.045 : 0.48));
    forceSimulation(nodes)
        .stop()
        .alphaDecay(large ? 0.23 : 0.115)
        .force('links', links)
        .force('charge', forceManyBody().strength(-1800).distanceMax(850))
        .force('space', forceCollide(46))
        .tick(large ? 20 : 46);
    self.postMessage(new Map(nodes.map(({ id, x, y }) => [id, { x, y }])));
};

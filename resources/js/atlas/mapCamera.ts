import type { Point } from './mapLayout';

export type Camera = Point & { scale: number };
export type Size = { width: number; height: number };

export function frame(
    points: Iterable<Point>,
    { width, height }: Size,
): Camera {
    let left = Infinity,
        top = Infinity,
        right = -Infinity,
        bottom = -Infinity;
    for (const { x, y } of points) {
        left = Math.min(left, x);
        right = Math.max(right, x);
        top = Math.min(top, y);
        bottom = Math.max(bottom, y);
    }
    return {
        x: (left + right) / 2,
        y: (top + bottom) / 2,
        scale: Math.min(
            1.25,
            width / (right - left + 130),
            height / (bottom - top + 160),
        ),
    };
}

export function mountMap(scene: HTMLElement, render: (camera: Camera) => void) {
    const reduced = matchMedia('(prefers-reduced-motion: reduce)');
    const pointers = new Map<number, PointerEvent>();
    let camera: Camera = { x: 0, y: 0, scale: 1 };
    let minimum = 0.1;
    let animation = 0;
    let paint = 0;
    let manual = false;
    let dragged = false;
    let origin: PointerEvent;

    function move(next: Camera) {
        manual = true;
        cancelAnimationFrame(animation);
        camera = next;
        if (!paint)
            paint = requestAnimationFrame(() => {
                paint = 0;
                render(camera);
            });
    }
    function show(next: Camera, animate: boolean) {
        manual = false;
        cancelAnimationFrame(animation);
        cancelAnimationFrame(paint);
        paint = 0;
        const from = camera;
        const start = performance.now();
        function step(now: number) {
            const t = Math.min(1, (now - start) / 280);
            const k = 1 - (1 - t) ** 3;
            camera = {
                x: from.x + k * (next.x - from.x),
                y: from.y + k * (next.y - from.y),
                scale: from.scale + k * (next.scale - from.scale),
            };
            render(camera);
            if (t < 1) animation = requestAnimationFrame(step);
        }
        if (animate && !reduced.matches)
            animation = requestAnimationFrame(step);
        else {
            camera = next;
            render(camera);
        }
    }
    function pan(dx: number, dy: number) {
        move({
            x: camera.x - dx / camera.scale,
            y: camera.y - dy / camera.scale,
            scale: camera.scale,
        });
    }
    function zoom(factor: number, x = 0, y = 0) {
        const scale = Math.max(minimum, Math.min(5, camera.scale * factor));
        // Keep the world point under the cursor or pinch midpoint fixed.
        const shift = 1 / camera.scale - 1 / scale;
        move({ x: camera.x + x * shift, y: camera.y + y * shift, scale });
    }
    function wheel(event: WheelEvent) {
        event.preventDefault();
        const rect = scene.getBoundingClientRect();
        const unit =
            event.deltaMode === 1
                ? 16
                : event.deltaMode === 2
                  ? rect.height
                  : 1;
        zoom(
            Math.exp(-event.deltaY * unit * (event.ctrlKey ? 0.008 : 0.002)),
            event.clientX - rect.x - rect.width / 2,
            event.clientY - rect.y - rect.height / 2,
        );
    }
    function down(event: PointerEvent) {
        if (event.button !== 0 || pointers.size >= 2) return;
        if (!pointers.size) {
            origin = event;
            dragged = false;
        } else {
            dragged = true;
            for (const id of pointers.keys()) scene.setPointerCapture(id);
        }
        pointers.set(event.pointerId, event);
        (dragged ? scene : (event.target as Element)).setPointerCapture(
            event.pointerId,
        );
    }
    function drag(event: PointerEvent) {
        const before = pointers.get(event.pointerId);
        if (!before) return;
        if (
            !dragged &&
            Math.hypot(
                event.clientX - origin.clientX,
                event.clientY - origin.clientY,
            ) < 5
        )
            return;
        if (!dragged) scene.setPointerCapture(event.pointerId);
        dragged = true;
        pointers.set(event.pointerId, event);
        const dx = event.clientX - before.clientX;
        const dy = event.clientY - before.clientY;
        if (pointers.size === 1) return pan(dx, dy);
        const other = Array.from(pointers.values()).find((p) => p !== event)!;
        const distance = (p: PointerEvent) =>
            Math.hypot(p.clientX - other.clientX, p.clientY - other.clientY);
        const rect = scene.getBoundingClientRect();
        pan(dx / 2, dy / 2);
        zoom(
            distance(event) / Math.max(1, distance(before)),
            (event.clientX + other.clientX - rect.width) / 2 - rect.x,
            (event.clientY + other.clientY - rect.height) / 2 - rect.y,
        );
    }
    function up(event: PointerEvent) {
        pointers.delete(event.pointerId);
    }
    function click(event: MouseEvent) {
        if (dragged && event.detail) event.stopPropagation();
    }
    const controller = new AbortController();
    const { signal } = controller;
    scene.addEventListener('wheel', wheel, { passive: false, signal });
    scene.addEventListener('pointerdown', down, { signal });
    scene.addEventListener('pointermove', drag, { signal });
    scene.addEventListener('pointerup', up, { signal });
    scene.addEventListener('pointercancel', up, { signal });
    scene.addEventListener('click', click, { capture: true, signal });
    return {
        show,
        pan,
        zoom,
        setMinimum(scale: number) {
            minimum = scale;
        },
        get scale() {
            return camera.scale;
        },
        get manual() {
            return manual;
        },
        destroy() {
            controller.abort();
            cancelAnimationFrame(animation);
            cancelAnimationFrame(paint);
        },
    };
}

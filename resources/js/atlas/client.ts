import { echo, echoIsConfigured } from '@laravel/echo-react';
import { startTransition, useEffect, useEffectEvent } from 'react';
import type { Item, Project } from './types';

export async function post<T = void>(path: string, data?: object): Promise<T> {
    const token = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/)?.[1];
    const socket = echoIsConfigured() && echo().socketId();
    const response = await fetch(path, {
        method: 'POST',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-XSRF-TOKEN': decodeURIComponent(token ?? ''),
            ...(socket ? { 'X-Socket-ID': socket } : {}),
        },
        body: JSON.stringify(data ?? {}),
    });
    if (!response.ok) {
        if ([401, 419].includes(response.status)) {
            throw new Error('Your session expired. Reload to sign in again.');
        }
        const error = (await response.json().catch(() => null)) as {
            message?: string;
        } | null;
        throw new Error(
            response.status === 500
                ? 'Could not save your request. Please try again.'
                : error?.message || 'Please try again.',
        );
    }
    return response.status === 204
        ? (undefined as T)
        : (response.json() as Promise<T>);
}

type Batch =
    | { items: Item[] }
    | Pick<
          Project,
          'version' | 'history' | 'questions' | 'decisions' | 'members'
      >;

async function loadMap(
    project: Project,
    signal: AbortSignal,
    receive: (next: Project) => void,
) {
    const response = await fetch(
        `/projects/${project.id}/map?version=${project.version}`,
        {
            headers: { Accept: 'application/x-ndjson' },
            signal,
        },
    );
    if (!response.ok || !response.body) throw new Error('Map unavailable');
    const reader = response.body
        .pipeThrough(new TextDecoderStream())
        .getReader();
    const items = new Map(project.items.map((item) => [item.id, item]));
    let buffer = '';
    let frame = 0;
    try {
        while (true) {
            const { done, value } = await reader.read();
            if (done) throw new Error('Incomplete map');
            buffer += value;
            const lines = buffer.split('\n');
            buffer = lines.pop()!;
            for (const line of lines) {
                const batch = JSON.parse(line) as Batch;
                if (!('items' in batch)) {
                    if (batch.version !== project.version)
                        throw new Error('Map changed');
                    receive({
                        ...project,
                        ...batch,
                        branches: undefined,
                        items: [...items.values()].sort(
                            (a, b) => a.number - b.number,
                        ),
                    });
                    return;
                }
                for (const item of batch.items) items.set(item.id, item);
                if (!frame)
                    frame = requestAnimationFrame(() => {
                        frame = 0;
                        receive({ ...project, items: [...items.values()] });
                    });
            }
        }
    } finally {
        cancelAnimationFrame(frame);
        reader.releaseLock();
    }
}

export function useProjectUpdates(
    project: Project | null,
    onUpdate: (project: Project) => void,
    onLoad: (project: Project) => void,
    onError: () => void,
) {
    const id = project?.id;
    const branches = project?.branches;
    const receive = useEffectEvent((next: Project) => {
        if (next.id !== project?.id) return;
        if (next.version > project.version) onUpdate(next);
        else if (project.branches && next.version === project.version)
            startTransition(() => onLoad(next));
    });
    const refresh = useEffectEvent(
        async (signal: AbortSignal, retry = false) => {
            if (!project) return;
            const query = retry ? '' : `?since=${project.version}`;
            try {
                const response = await fetch(
                    `/projects/${project.id}/map${query}`,
                    {
                        headers: { Accept: 'application/json' },
                        signal,
                    },
                );
                if (response.status === 204) return;
                if ([401, 403, 404].includes(response.status))
                    return location.assign('/');
                if (!response.ok) throw new Error('Map unavailable');
                const next = (await response.json()) as Project;
                if (!signal.aborted) receive(next);
            } catch {
                if (retry && !signal.aborted) onError();
            }
        },
    );
    const load = useEffectEvent(async (signal: AbortSignal) => {
        if (!project?.branches) return;
        try {
            await loadMap(project, signal, (next) => {
                if (!signal.aborted) receive(next);
            });
        } catch {
            // A concurrent edit or interrupted stream requires a fresh, complete snapshot.
            if (!signal.aborted) await refresh(signal, true);
        }
    });
    useEffect(() => {
        if (!branches) return;
        const controller = new AbortController();
        void load(controller.signal);
        return () => controller.abort();
    }, [branches]);
    useEffect(() => {
        if (!id) return;
        const controller = new AbortController();
        const sync = () => refresh(controller.signal);
        const name = `projects.${id}`;
        const connection = echoIsConfigured() ? echo() : null;
        connection
            ?.private(name)
            .listen('.project.changed', sync)
            .subscribed(sync);
        window.addEventListener('focus', sync);
        return () => {
            controller.abort();
            connection?.leave(name);
            window.removeEventListener('focus', sync);
        };
    }, [id]);
}

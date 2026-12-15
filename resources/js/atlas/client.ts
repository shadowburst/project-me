import { echo, echoIsConfigured } from '@laravel/echo-react';
import { useEffect, useEffectEvent } from 'react';
import type { Project } from './types';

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

export function useProjectUpdates(
    project: Project | null,
    onUpdate: (project: Project) => void,
) {
    const id = project?.id;
    const receive = useEffectEvent((next: Project) => {
        if (next.id === project?.id && next.version > project.version)
            onUpdate(next);
    });
    useEffect(() => {
        if (!id) return;
        const controller = new AbortController();
        const refresh = async () => {
            const response = await fetch(`/projects/${id}/map`, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            }).catch(() => null);
            if (response?.ok) receive((await response.json()) as Project);
            else if (response && [401, 403, 404].includes(response.status))
                location.assign('/');
        };
        const name = `projects.${id}`;
        const connection = echoIsConfigured() ? echo() : null;
        connection
            ?.private(name)
            .listen('.project.changed', refresh)
            .subscribed(refresh);
        window.addEventListener('focus', refresh);
        return () => {
            controller.abort();
            connection?.leave(name);
            window.removeEventListener('focus', refresh);
        };
    }, [id]);
}

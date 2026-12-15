import { createInertiaApp } from '@inertiajs/react';
import { configureEcho } from '@laravel/echo-react';

const appName = 'Project Me';

// Handle in-map history before Inertia can remount a stale project snapshot.
if (!import.meta.env.SSR) {
    window.addEventListener(
        'popstate',
        (event) => {
            if (
                !window.dispatchEvent(
                    new Event('atlas:restore', { cancelable: true }),
                )
            )
                event.stopImmediatePropagation();
        },
        true,
    );
}

if (!import.meta.env.SSR && import.meta.env.VITE_REVERB_APP_KEY) {
    configureEcho({ broadcaster: 'reverb' });
}

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    progress: {
        color: '#4B5563',
    },
});

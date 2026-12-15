import { createInertiaApp } from '@inertiajs/react';
import { configureEcho } from '@laravel/echo-react';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

if (!import.meta.env.SSR && import.meta.env.VITE_REVERB_APP_KEY) {
    configureEcho({ broadcaster: 'reverb' });
}

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    progress: {
        color: '#4B5563',
    },
});

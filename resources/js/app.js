import '../css/app.css';

import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import AppLayout from './Layouts/AppLayout.vue';

/** Screens drawn without the app frame (no menu exists before sign-in). */
const BARE = ['Auth/Login', 'Auth/VerifyCode'];

createInertiaApp({
    title: (title) => (title ? `${title} · Healthware CRM` : 'Healthware CRM'),
    resolve: (name) => {
        const pages = import.meta.glob('./Pages/**/*.vue', { eager: true });
        const page = pages[`./Pages/${name}.vue`];

        if (!page) {
            throw new Error(`Unknown page: ${name}`);
        }

        if (page.default.layout === undefined && !BARE.includes(name)) {
            page.default.layout = AppLayout;
        }

        return page;
    },
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .mount(el);
    },
    progress: { color: '#127A6A' },
});

// The field app works without signal (docs/SPEC.md section 14): see public/sw.js.
if ('serviceWorker' in navigator && window.isSecureContext) {
    window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(() => {}));
}

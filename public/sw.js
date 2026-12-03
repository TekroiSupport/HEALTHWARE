/*
 * Healthware CRM service worker (docs/SPEC.md section 14, "Offline").
 *
 * - The app's built files are kept on the phone, so screens open without signal.
 * - Pages always come from the network. Only Today, Sync and Approvals are kept, as the user
 *   last saw them online; without signal any other screen falls back to Today, or to a "No signal" page.
 * - Nothing that changes data passes through here: changes made offline are queued by the
 *   app itself and sent when the phone is back online.
 * Signing out clears all of it (Clear-Site-Data).
 */
const SHELL = 'hw-shell-v1';
const PAGES = 'hw-pages-v1';
const OFFLINE = '/offline.html';

async function buildFiles() {
    const r = await fetch('/build/manifest.json', { cache: 'no-store' });
    if (!r.ok) return null;
    const m = await r.json();
    const files = new Set();
    for (const k of Object.keys(m)) {
        files.add('/build/' + m[k].file);
        (m[k].css ?? []).forEach((f) => files.add('/build/' + f));
    }
    return [...files];
}

/** Keep this build's files and drop earlier builds'. */
async function refreshShell() {
    const c = await caches.open(SHELL);
    const files = await buildFiles();
    if (!files) return;
    await Promise.all(files.map((f) => c.match(f).then((hit) => hit ?? c.add(f)).catch(() => {})));
    for (const req of await c.keys()) {
        const path = new URL(req.url).pathname;
        if (path.startsWith('/build/') && !files.includes(path)) await c.delete(req);
    }
}

const KEPT = ['/today', '/today/sync', '/approvals'];

/** Keep Today, Sync and Approvals as the user sees them now: only real pages for a signed-in user, never a redirect. */
async function keepToday() {
    const c = await caches.open(PAGES);
    for (const path of KEPT) {
        const r = await fetch(path, { credentials: 'same-origin', headers: { Accept: 'text/html' }, cache: 'no-store' });
        if (r.ok && !r.redirected && new URL(r.url).pathname === path) {
            await c.put(path, r);
        }
    }
}

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches
            .open(SHELL)
            .then((c) => c.addAll([OFFLINE, '/manifest.webmanifest', '/icons/icon-192.png']))
            .then(() => refreshShell().catch(() => {}))
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) => Promise.all(keys.filter((k) => ![SHELL, PAGES].includes(k)).map((k) => caches.delete(k))))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('message', (event) => {
    if (event.data === 'keep-today') {
        event.waitUntil(Promise.all([keepToday(), refreshShell()]).catch(() => {}));
    }
});

self.addEventListener('fetch', (event) => {
    const req = event.request;
    const url = new URL(req.url);
    if (req.method !== 'GET' || url.origin !== self.location.origin) return;

    if (url.pathname.startsWith('/build/') || url.pathname.startsWith('/icons/')) {
        event.respondWith(
            caches.match(req).then(
                (hit) =>
                    hit ??
                    fetch(req).then((res) => {
                        if (res.ok) {
                            const copy = res.clone();
                            caches.open(SHELL).then((c) => c.put(req, copy));
                        }
                        return res;
                    }),
            ),
        );
        return;
    }

    if (req.mode === 'navigate') {
        event.respondWith(
            fetch(req).catch(async () => {
                const c = await caches.open(PAGES);
                return (KEPT.includes(url.pathname) ? await c.match(url.pathname) : null) ?? (await c.match('/today')) ?? caches.match(OFFLINE);
            }),
        );
    }
});

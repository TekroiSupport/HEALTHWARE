/**
 * The field app's copy on the phone (docs/SPEC.md section 14, "Offline").
 *
 * - `pack`: Today as last read from the server (plan, overdue, Account 360, dropdowns).
 * - `queue`: changes made on the phone, in the order they were made. They are sent one at a time,
 *   oldest first; one that needs an earlier one waits for it. The server answers applied, conflict
 *   or failed; a conflict waits for the user to choose. Nothing is dropped without the user.
 *
 * Kept in this browser's storage for the signed-in user only; signing out clears it.
 */
import { computed, reactive } from 'vue';

const key = (uid) => `hw.field.${uid}`;
const SYNCED_KEPT_HOURS = 24;

export const field = reactive({
    userId: null,
    pack: null,
    queue: [],
    online: typeof navigator === 'undefined' ? true : navigator.onLine,
    syncing: false,
    lastSync: null,
    signInNeeded: false,
});

function save() {
    if (field.userId === null) return;
    try {
        localStorage.setItem(key(field.userId), JSON.stringify({ pack: field.pack, queue: field.queue, lastSync: field.lastSync }));
    } catch {
        // storage full or blocked: the queue still lives in memory until the page closes
    }
}

/** Load the user's copy; another user's copy on this phone is removed. */
export function useField(userId) {
    if (userId && field.userId !== userId) {
        try {
            for (const k of Object.keys(localStorage)) {
                if (k.startsWith('hw.field.') && k !== key(userId)) localStorage.removeItem(k);
            }
            const stored = JSON.parse(localStorage.getItem(key(userId)) ?? 'null');
            field.pack = stored?.pack ?? null;
            field.queue = stored?.queue ?? [];
            field.lastSync = stored?.lastSync ?? null;
        } catch {
            field.pack = null;
            field.queue = [];
        }
        field.userId = userId;
        prune();
    }
    return field;
}

export const pending = computed(() => field.queue.filter((q) => q.state !== 'synced'));
export const needsYou = computed(() => field.queue.filter((q) => q.state === 'conflict' || q.state === 'failed'));

/** Take a newer Today from the server. */
export function setPack(pack) {
    if (!pack || pack.userId !== field.userId) return;
    if (!field.pack || pack.generatedAt >= field.pack.generatedAt) {
        field.pack = pack;
        save();
    }
}

export async function refreshPack() {
    if (!navigator.onLine) return;
    try {
        const r = await fetch('/today/pack', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) setPack(await r.json());
    } catch {
        // offline: keep what we have
    }
}

/**
 * Queue a change made on the phone. `needs` is the id of an earlier queued change it depends on
 * (completing an unplanned visit made offline needs that visit first).
 */
export function enqueue(kind, payload, label, needs = null) {
    const item = {
        id: crypto.randomUUID(),
        kind,
        payload: { ...payload, at: new Date().toISOString() },
        label,
        needs,
        madeAt: new Date().toISOString(),
        state: 'waiting',
        message: null,
        canKeepMine: false,
        keepMine: false,
        activityId: null,
    };
    field.queue.push(item);
    save();
    sync();
    return item;
}

/** The change queued for an activity, if any (to show "waiting to sync" on Today). */
export function queuedFor(activityId, kind) {
    const madeHere = (q) => q.needs && field.queue.find((b) => b.id === q.needs)?.activityId === activityId;
    return field.queue.find((q) => q.kind === kind && q.state !== 'synced' && (q.payload.activity_id === activityId || madeHere(q))) ?? null;
}

function xsrf() {
    const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

/** Send what is waiting, oldest first. Stops at the first change that cannot go yet. */
export async function sync() {
    if (field.syncing || !navigator.onLine) return;
    field.syncing = true;
    field.signInNeeded = false;
    try {
        for (const item of field.queue) {
            if (item.state !== 'waiting') continue;
            const payload = { ...item.payload };
            if (item.needs) {
                const before = field.queue.find((q) => q.id === item.needs);
                if (before && before.state !== 'synced') break; // keep the order
                if (before) payload.activity_id = before.activityId;
            }
            let res;
            try {
                res = await fetch('/today/sync', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest' },
                    body: JSON.stringify({ client_id: item.id, kind: item.kind, payload, keep_mine: item.keepMine }),
                });
            } catch {
                break; // no signal after all
            }
            if (res.status === 401 || res.status === 419) {
                field.signInNeeded = true;
                break;
            }
            if (!res.ok) break; // the server is having trouble: try later, in the same order
            const out = await res.json();
            item.state = out.status === 'applied' ? 'synced' : out.status;
            item.message = out.status === 'failed' && out.errors && Object.keys(out.errors).length ? `${out.message} ${Object.values(out.errors).join(' ')}` : out.message;
            item.canKeepMine = !!out.canKeepMine;
            item.needsReason = !!out.needsReason;
            item.matches = out.matches ?? null;
            item.leadId = out.leadId ?? item.leadId ?? null;
            item.activityId = out.activityId ?? item.activityId;
            item.syncedAt = out.status === 'applied' ? new Date().toISOString() : null;
            save();
            if (item.state !== 'synced') {
                // later changes for the same activity wait until the user decides
                const blocked = item.payload.activity_id;
                if (field.queue.some((q) => q.state === 'waiting' && (q.needs === item.id || (blocked && q.payload.activity_id === blocked)))) break;
            }
        }
        field.lastSync = new Date().toISOString();
        prune();
        save();
    } finally {
        field.syncing = false;
    }
    if (navigator.onLine && field.queue.some((q) => q.state === 'synced')) refreshPack();
}

/**
 * The user's choice on a conflict or a failure: "keep" theirs (the server keeps both), "retry"
 * (after fixing what failed, e.g. the phone's clock), or "discard" it and what depends on it.
 */
export function resolve(item, action, extra = null) {
    if (extra) item.payload = { ...item.payload, ...extra };
    if (action === 'discard') {
        field.queue = field.queue.filter((q) => q.id !== item.id && q.needs !== item.id);
    } else {
        item.keepMine = action === 'keep';
        item.state = 'waiting';
        item.message = null;
    }
    save();
    if (action !== 'discard') sync();
}

/** Synced changes stay listed for a day, then go. */
function prune() {
    const cut = Date.now() - SYNCED_KEPT_HOURS * 3600 * 1000;
    field.queue = field.queue.filter((q) => q.state !== 'synced' || new Date(q.syncedAt ?? q.madeAt).getTime() > cut);
}

/** Before signing out: everything on the phone goes (the server also clears it). */
export async function clearField() {
    try {
        for (const k of Object.keys(localStorage)) if (k.startsWith('hw.field.')) localStorage.removeItem(k);
        if ('caches' in window) for (const k of await caches.keys()) await caches.delete(k);
    } catch {
        // nothing to clear
    }
    field.userId = null;
    field.pack = null;
    field.queue = [];
}

if (typeof window !== 'undefined') {
    window.addEventListener('online', () => {
        field.online = true;
        sync();
    });
    window.addEventListener('offline', () => (field.online = false));
    setInterval(() => {
        if (field.userId && field.queue.some((q) => q.state === 'waiting')) sync();
    }, 60000);
}

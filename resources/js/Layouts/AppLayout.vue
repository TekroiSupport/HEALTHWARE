<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { clearField, field, needsYou, pending, useField } from '../field.js';
import AskTekai from '../Components/AskTekai.vue';

const page = usePage();
const nav = computed(() => page.props.nav ?? []);
const user = computed(() => page.props.auth?.user ?? null);
const company = computed(() => page.props.company ?? 'HWPL');
const unposted = computed(() => page.props.unposted ?? null);
const open = ref(false);
const tabs = computed(() => page.props.tabs ?? []);
const fieldStatus = computed(() =>
    [!field.online ? 'Offline' : '', needsYou.value.length ? `${needsYou.value.length} to check` : pending.value.length ? `${pending.value.length} to sync` : ''].filter(Boolean).join(' · '),
);

// the field app's offline copy (section 14): what waits to be sent shows in the top bar
if (user.value?.id) {
    useField(user.value.id);
}

/** Signing out removes the phone's copy; unsent changes would be lost, so ask first. */
async function signOut() {
    if (pending.value.length && !confirm(`${pending.value.length} ${pending.value.length === 1 ? 'change has' : 'changes have'} not been sent yet and will be lost. Sign out anyway?`)) {
        return;
    }
    await clearField();
    router.post('/logout');
}

/** The current screen's menu key, sent by the server with every page. */
const current = computed(() => page.props.menuKey ?? null);

/** Pop-up reminders: the server lists unread ones that ask to pop up; check again every minute. */
const dismissed = ref([]);
const popups = computed(() => (page.props.popups ?? []).filter((p) => !dismissed.value.includes(p.id)));
let timer = null;
onMounted(() => {
    timer = setInterval(() => {
        if (document.visibilityState === 'visible') {
            router.reload({ only: ['popups', 'unreadNotifications'] });
        }
    }, 60000);
});
onBeforeUnmount(() => clearInterval(timer));

/** A module that is not built yet has no route; its entry says so. */
function href(item) {
    return item.href ?? `/coming-soon/${item.key}`;
}
</script>

<template>
    <div class="min-h-screen bg-bg text-ink">
        <header class="sticky top-0 z-30 flex h-14 print:hidden items-center gap-3 border-b border-line bg-card px-4">
            <button
                type="button"
                class="rounded-md p-2 lg:hidden"
                :aria-expanded="open"
                aria-controls="menu"
                @click="open = !open"
            >
                <span class="sr-only">Menu</span>
                <svg width="20" height="20" viewBox="0 0 20 20" aria-hidden="true">
                    <path d="M3 5h14M3 10h14M3 15h14" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" />
                </svg>
            </button>
            <span class="font-semibold text-brand">{{ company }}</span>
            <span class="hidden text-sm text-muted sm:inline">CRM</span>
            <!-- Ask TEKAI (section 17); on a phone it has its own page under More -->
            <div v-if="user && user.role !== 'DEALER'" class="ml-4 hidden flex-1 lg:block"><AskTekai /></div>
            <div class="ml-auto flex min-w-0 items-center gap-2 text-sm sm:gap-3">
                <Link
                    v-if="unposted && Number(unposted.total) > 0"
                    href="/not-yet-posted"
                    class="rounded-full px-3 py-1 font-medium whitespace-nowrap"
                    :class="Number(unposted.failed) > 0 ? 'bg-bad text-white' : 'bg-chip'"
                >
                    {{ Number(unposted.failed) > 0 ? `${unposted.failed} failed` : `${unposted.total} not yet posted` }}
                </Link>
                <!-- the field app: offline, and what waits to be sent (one badge, to fit a phone) -->
                <a
                    v-if="fieldStatus"
                    href="/today/sync"
                    class="rounded-full px-3 py-1 font-medium whitespace-nowrap"
                    :class="[tabs.length ? 'hidden sm:inline-block' : '', needsYou.length ? 'bg-bad text-white' : !field.online ? 'bg-warn-soft text-warn' : 'bg-chip']"
                >
                    {{ fieldStatus }}
                </a>
                <span v-if="user" class="hidden text-muted sm:inline">{{ user.name }} · {{ user.roleLabel }}</span>
                <button v-if="user" type="button" class="rounded-md px-2 py-1 whitespace-nowrap text-muted underline" :class="tabs.length ? 'hidden sm:inline' : ''" @click="signOut">Sign out</button>
            </div>
        </header>

        <div class="flex">
            <nav
                id="menu"
                class="fixed inset-y-14 left-0 z-20 w-60 print:hidden overflow-y-auto border-r border-line bg-card p-3 lg:sticky lg:top-14 lg:block lg:h-[calc(100vh-3.5rem)]"
                :class="open ? 'block' : 'hidden'"
                aria-label="Main"
            >
                <ul class="space-y-0.5">
                    <li v-for="item in nav" :key="item.key">
                        <Link
                            :href="href(item)"
                            class="block rounded-md px-3 py-2 text-[15px] hover:bg-chip"
                            :class="item.key === current ? 'bg-chip font-semibold text-brand' : ''"
                            :aria-current="item.key === current ? 'page' : undefined"
                            @click="open = false"
                        >
                            {{ item.label }}
                        </Link>
                    </li>
                </ul>
                <Link v-if="user && user.role !== 'DEALER'" href="/ask" class="mt-3 block rounded-md border-t border-line px-3 pt-3 pb-2 text-[15px] text-muted hover:bg-chip lg:hidden" @click="open = false">Ask TEKAI</Link>
                <Link v-if="user" href="/my-notifications" class="mt-3 block rounded-md border-t border-line px-3 pt-3 pb-2 text-[15px] text-muted hover:bg-chip" @click="open = false">My notifications</Link>
                <!-- on a phone with tabs, signing out is under More -->
                <button v-if="user && tabs.length" type="button" class="mt-3 block w-full rounded-md border-t border-line px-3 pt-3 pb-2 text-left text-[15px] text-muted sm:hidden" @click="signOut">
                    Sign out · {{ user.name }}
                </button>
            </nav>

            <main class="min-w-0 flex-1 p-4 lg:p-6" :class="tabs.length ? (fieldStatus ? 'pb-32 sm:pb-24 lg:pb-6' : 'pb-24 lg:pb-6') : ''">
                <slot />
            </main>
        </div>

        <!-- on a phone the field app's status sits above the tabs, where the top bar has no room -->
        <a
            v-if="tabs.length && fieldStatus"
            href="/today/sync"
            class="fixed inset-x-0 bottom-[calc(3.5rem+env(safe-area-inset-bottom))] z-30 block px-4 py-1.5 text-center text-sm font-medium sm:hidden"
            :class="needsYou.length ? 'bg-bad text-white' : !field.online ? 'bg-warn-soft text-warn' : 'bg-chip text-ink'"
        >
            {{ fieldStatus }} ›
        </a>
        <!-- the field app's tabs on a phone (prototype mobile.html); More opens the menu -->
        <nav v-if="tabs.length" class="fixed inset-x-0 bottom-0 z-30 grid print:hidden border-t border-line bg-card pb-[env(safe-area-inset-bottom)] lg:hidden" :style="{ gridTemplateColumns: `repeat(${tabs.length + 1}, minmax(0, 1fr))` }" aria-label="Tabs">
            <Link
                v-for="t in tabs"
                :key="t.key"
                :href="href(t)"
                class="flex h-14 items-center justify-center px-1 text-center text-sm"
                :class="t.key === current ? 'font-semibold text-brand' : 'text-muted'"
                :aria-current="t.key === current ? 'page' : undefined"
                @click="open = false"
            >
                {{ t.label }}
            </Link>
            <button type="button" class="flex h-14 items-center justify-center text-sm" :class="open ? 'font-semibold text-brand' : 'text-muted'" :aria-expanded="open" aria-controls="menu" @click="open = !open">More</button>
        </nav>

        <div v-if="popups.length" class="fixed right-4 bottom-20 z-40 lg:bottom-4 w-80 max-w-[calc(100vw-2rem)] space-y-2" role="status" aria-live="polite">
            <div v-for="p in popups" :key="p.id" class="rounded-xl border border-brand bg-card p-4 shadow-lg">
                <p class="font-semibold">{{ p.title }}</p>
                <p class="mt-1 text-sm text-muted">{{ p.body }}</p>
                <div class="mt-3 flex gap-3 text-sm">
                    <!-- a plain link: opening marks it read on the server, then goes to the activity -->
                    <a :href="`/notifications/${p.id}`" class="font-medium text-brand underline">Open</a>
                    <button type="button" class="text-muted underline" @click="dismissed.push(p.id)">Later</button>
                </div>
            </div>
        </div>
    </div>
</template>

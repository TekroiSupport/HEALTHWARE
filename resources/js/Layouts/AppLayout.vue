<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';

const page = usePage();
const nav = computed(() => page.props.nav ?? []);
const user = computed(() => page.props.auth?.user ?? null);
const company = computed(() => page.props.company ?? 'HWPL');
const unposted = computed(() => page.props.unposted ?? null);
const open = ref(false);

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
        <header class="sticky top-0 z-30 flex h-14 items-center gap-3 border-b border-line bg-card px-4">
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
            <div class="ml-auto flex items-center gap-3 text-sm">
                <Link
                    v-if="unposted && Number(unposted.total) > 0"
                    href="/not-yet-posted"
                    class="rounded-full px-3 py-1 font-medium whitespace-nowrap"
                    :class="Number(unposted.failed) > 0 ? 'bg-bad text-white' : 'bg-chip'"
                >
                    {{ Number(unposted.failed) > 0 ? `${unposted.failed} failed` : `${unposted.total} not yet posted` }}
                </Link>
                <span v-if="user" class="hidden text-muted sm:inline">{{ user.name }} · {{ user.roleLabel }}</span>
                <Link v-if="user" href="/logout" method="post" as="button" class="rounded-md px-2 py-1 whitespace-nowrap text-muted underline">
                    Sign out
                </Link>
            </div>
        </header>

        <div class="flex">
            <nav
                id="menu"
                class="fixed inset-y-14 left-0 z-20 w-60 overflow-y-auto border-r border-line bg-card p-3 lg:sticky lg:top-14 lg:block lg:h-[calc(100vh-3.5rem)]"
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
            </nav>

            <main class="min-w-0 flex-1 p-4 lg:p-6">
                <slot />
            </main>
        </div>

        <div v-if="popups.length" class="fixed right-4 bottom-4 z-40 w-80 max-w-[calc(100vw-2rem)] space-y-2" role="status" aria-live="polite">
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

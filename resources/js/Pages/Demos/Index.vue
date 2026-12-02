<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    tab: { type: String, required: true },
    filter: { type: String, required: true },
    bookings: { type: Object, required: true },
    kpis: { type: Object, required: true },
    units: { type: Array, default: () => [] },
    isApprover: { type: Boolean, required: true },
});

const page = usePage();
const status = computed(() => page.props.flash?.status);
const filters = [
    ['all', 'All'],
    ['waiting', 'Waiting for approval'],
    ['booked', 'Booked'],
    ['out', 'Out on demo'],
    ['done', 'Done'],
];
const stateClass = { FREE: 'bg-chip', BOOKED: 'bg-warn-soft text-warn', OUT: 'bg-brand text-brand-ink', SERVICE: 'bg-bad text-white', RETIRED: 'bg-bg text-muted' };

function go(params) {
    router.get(page.url.split('?')[0], { tab: props.tab === 'units' ? 'units' : undefined, filter: props.filter === 'all' ? undefined : props.filter, ...params }, { preserveScroll: true });
}
</script>

<template>
    <Head title="Demos" />
    <h1 class="text-2xl font-semibold">Demos</h1>
    <p class="mt-1 text-muted">Request a demo from an opportunity. Units are booked by serial number and stay blocked until 7 days after the demo ends, or until they are back in the warehouse.</p>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <div class="mt-4 grid grid-cols-3 gap-3 sm:max-w-xl">
        <button type="button" class="rounded-xl border border-line bg-card p-3 text-left hover:border-brand" @click="go({ tab: undefined, filter: 'waiting' })">
            <p class="text-2xl font-semibold">{{ kpis.waiting }}</p>
            <p class="text-sm text-muted">{{ isApprover ? 'waiting for you' : 'waiting for approval' }}</p>
        </button>
        <button type="button" class="rounded-xl border border-line bg-card p-3 text-left hover:border-brand" @click="go({ tab: undefined, filter: 'booked' })">
            <p class="text-2xl font-semibold">{{ kpis.booked }}</p>
            <p class="text-sm text-muted">booked</p>
        </button>
        <button type="button" class="rounded-xl border border-line bg-card p-3 text-left hover:border-brand" @click="go({ tab: undefined, filter: 'out' })">
            <p class="text-2xl font-semibold">{{ kpis.out }}</p>
            <p class="text-sm text-muted">out on demo</p>
        </button>
    </div>

    <nav class="mt-6 flex gap-1 rounded-lg bg-chip p-1 text-sm sm:w-fit" aria-label="View">
        <button type="button" class="flex-1 rounded-md px-3 py-1.5" :class="tab === 'bookings' ? 'bg-card font-semibold shadow-sm' : ''" :aria-pressed="tab === 'bookings'" @click="go({ tab: undefined })">Bookings</button>
        <button type="button" class="flex-1 rounded-md px-3 py-1.5 whitespace-nowrap" :class="tab === 'units' ? 'bg-card font-semibold shadow-sm' : ''" :aria-pressed="tab === 'units'" @click="go({ tab: 'units', filter: undefined })">Demo units</button>
    </nav>

    <template v-if="tab === 'bookings'">
        <div class="mt-4 flex flex-wrap gap-2 text-sm">
            <button
                v-for="[key, label] in filters"
                :key="key"
                type="button"
                class="rounded-full border px-3 py-1"
                :class="filter === key ? 'border-brand bg-brand text-brand-ink' : 'border-line bg-card'"
                :aria-pressed="filter === key"
                @click="go({ filter: key === 'all' ? undefined : key })"
            >
                {{ label }}
            </button>
        </div>

        <div v-if="bookings.data.length === 0" class="mt-4 rounded-xl border border-line bg-card p-6 text-muted">No demos here.</div>
        <ul v-else class="mt-4 divide-y divide-line rounded-xl border border-line bg-card">
            <li v-for="d in bookings.data" :key="d.id">
                <Link :href="`/demos/${d.id}`" class="flex flex-wrap items-start justify-between gap-3 p-4 hover:bg-bg">
                    <div class="min-w-0">
                        <p class="font-medium">{{ d.no }} · {{ d.account }}</p>
                        <p class="text-sm text-muted">{{ d.unit }} · {{ d.dates }} ({{ d.days }} {{ d.days === 1 ? 'day' : 'days' }})</p>
                        <p class="text-sm text-muted">Requested by {{ d.requester }}<template v-if="d.engineer"> · engineer {{ d.engineer }}</template></p>
                    </div>
                    <div class="flex flex-wrap gap-1">
                        <span v-if="d.extensionPending" class="rounded-full bg-warn-soft px-2 py-0.5 text-xs text-warn">Extension asked</span>
                        <span class="rounded-full px-2 py-0.5 text-xs" :class="d.status === 'REQUESTED' ? 'bg-brand text-brand-ink' : 'bg-chip'">{{ d.statusLabel }}</span>
                    </div>
                </Link>
            </li>
        </ul>
        <nav v-if="bookings.last_page > 1" class="mt-4 flex justify-end gap-2" aria-label="Pages">
            <Link v-if="bookings.prev_page_url" :href="bookings.prev_page_url" class="rounded-lg border border-line bg-card px-3 py-1.5">‹ Previous</Link>
            <Link v-if="bookings.next_page_url" :href="bookings.next_page_url" class="rounded-lg border border-line bg-card px-3 py-1.5">Next ›</Link>
        </nav>
    </template>

    <template v-else>
        <p class="mt-4 text-sm text-muted">{{ units.filter((u) => u.state === 'FREE').length }} of {{ units.length }} {{ units.length === 1 ? 'unit' : 'units' }} available today.</p>
        <div v-if="units.length === 0" class="mt-4 rounded-xl border border-line bg-card p-6 text-muted">No demo units yet.</div>
        <ul v-else class="mt-4 grid gap-3 md:grid-cols-2 xl:grid-cols-3">
            <li v-for="u in units" :key="u.id" class="rounded-xl border border-line bg-card p-4">
                <div class="flex items-start justify-between gap-2">
                    <div>
                        <p class="font-semibold">{{ u.serial }}</p>
                        <p class="text-sm text-muted">{{ u.model }}<template v-if="u.ultrasound"> · ultrasound</template></p>
                    </div>
                    <span class="rounded-full px-2 py-0.5 text-xs whitespace-nowrap" :class="stateClass[u.state]">{{ u.stateLabel }}</span>
                </div>
                <p class="mt-2 text-sm">{{ u.location }}<template v-if="u.region"> · {{ u.region }}</template></p>
                <p v-if="u.holder" class="text-sm text-muted">
                    With {{ u.holder }}<template v-if="u.demoId"> · <Link :href="`/demos/${u.demoId}`" class="text-brand underline">open the demo</Link></template>
                </p>
                <p class="text-sm text-muted">Next free {{ u.nextFree }}<template v-if="u.bookedFrom"> · next booking from {{ u.bookedFrom }}</template></p>
                <p v-if="u.overdue" class="mt-1 text-sm font-medium text-bad">Not back after the loan period</p>
            </li>
        </ul>
    </template>
</template>

<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    leads: { type: Object, required: true },
    counts: { type: Object, required: true },
    filter: { type: String, required: true },
    q: { type: String, default: '' },
    cluster: { type: Object, default: null },
    managerView: { type: Boolean, required: true },
    canCreate: { type: Boolean, required: true },
});

const page = usePage();
const status = computed(() => page.props.flash?.status);
const search = ref(props.q);
const filters = [
    ['all', 'All'],
    ['unassigned', 'Unassigned'],
    ['service', 'From Service'],
    ['cold', 'Cold calls'],
    ['followups', 'Follow-ups due'],
    ['mine', 'Mine'],
];

let timer;
watch(search, (value) => {
    clearTimeout(timer);
    timer = setTimeout(() => go({ q: value || undefined, page: undefined }), 300);
});

function go(params) {
    router.get(
        '/leads',
        { view: 'list', cluster: props.cluster?.id, filter: props.filter === 'all' ? undefined : props.filter, q: props.q || undefined, ...params },
        { preserveState: true, replace: true },
    );
}

const statusClass = (s) =>
    ({ NEW: 'bg-bad text-white', COLD_CALL: 'bg-bg text-muted', CLOSED: 'bg-bg text-muted', QUALIFIED: 'bg-brand text-brand-ink' })[s] ?? 'bg-chip';
</script>

<template>
    <Head title="Leads" />
    <Link v-if="managerView" href="/leads" class="text-sm text-muted underline">‹ All clusters</Link>
    <div class="mt-1 flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">Leads<template v-if="cluster"> · {{ cluster.name }}</template></h1>
            <p class="mt-1 text-muted">
                {{ counts.open_leads }} open · {{ counts.total }} total · {{ counts.unassigned }} unassigned · {{ counts.from_service }} from Service
            </p>
        </div>
        <Link v-if="canCreate" href="/leads/new" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink">+ New lead</Link>
    </div>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <div class="mt-4 flex flex-wrap items-center gap-3">
        <nav class="flex flex-wrap gap-1 rounded-lg bg-chip p-1 text-sm" aria-label="Filter">
            <button
                v-for="[key, label] in filters"
                :key="key"
                type="button"
                class="rounded-md px-3 py-1.5"
                :class="filter === key ? 'bg-card font-semibold shadow-sm' : ''"
                :aria-pressed="filter === key"
                @click="go({ filter: key === 'all' ? undefined : key, page: undefined })"
            >
                {{ label }}
            </button>
        </nav>
        <label for="search" class="sr-only">Search leads</label>
        <input id="search" v-model="search" type="search" placeholder="Search name, hospital or mobile" class="min-w-0 flex-1 rounded-lg border border-line bg-card px-3 py-2 sm:max-w-xs" />
    </div>

    <div v-if="leads.data.length === 0" class="mt-6 rounded-xl border border-line bg-card p-6 text-muted">No leads match.</div>

    <div v-else class="mt-4 overflow-x-auto rounded-xl border border-line bg-card">
        <table class="w-full text-left text-sm">
            <thead class="border-b border-line text-xs tracking-wide text-muted uppercase">
                <tr>
                    <th class="px-4 py-3 font-medium">Lead</th>
                    <th class="px-4 py-3 font-medium">Hospital · City</th>
                    <th class="px-4 py-3 font-medium">Source</th>
                    <th class="px-4 py-3 font-medium">Interest</th>
                    <th class="px-4 py-3 font-medium">Region · Cluster</th>
                    <th class="px-4 py-3 font-medium">Status</th>
                    <th class="px-4 py-3 font-medium">Owner</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="l in leads.data" :key="l.id" class="border-b border-line last:border-0 hover:bg-bg">
                    <td class="px-4 py-3">
                        <Link :href="`/leads/${l.id}`" class="font-medium hover:text-brand">{{ l.name }}</Link>
                        <div class="text-muted">{{ [l.who, l.age].filter(Boolean).join(' · ') }}</div>
                    </td>
                    <td class="px-4 py-3">{{ l.hospital ?? '—' }}<span class="text-muted"> · {{ l.city }}</span></td>
                    <td class="px-4 py-3">{{ l.source }}</td>
                    <td class="px-4 py-3">{{ l.interest }}</td>
                    <td class="px-4 py-3 whitespace-nowrap">{{ l.region }} · {{ l.cluster }}</td>
                    <td class="px-4 py-3">
                        <span class="rounded-full px-2 py-0.5 text-xs whitespace-nowrap" :class="statusClass(l.status)">{{ l.statusLabel }}</span>
                        <div v-if="l.followUp" class="mt-1 text-xs" :class="l.followUpDue ? 'font-medium text-bad' : 'text-muted'">follow up {{ l.followUp }}</div>
                    </td>
                    <td class="px-4 py-3 whitespace-nowrap">{{ l.owner ?? '—' }}</td>
                </tr>
            </tbody>
        </table>
    </div>

    <nav v-if="leads.last_page > 1" class="mt-4 flex justify-end gap-2" aria-label="Pages">
        <Link v-if="leads.prev_page_url" :href="leads.prev_page_url" class="rounded-lg border border-line bg-card px-3 py-1.5" preserve-scroll>‹ Previous</Link>
        <Link v-if="leads.next_page_url" :href="leads.next_page_url" class="rounded-lg border border-line bg-card px-3 py-1.5" preserve-scroll>Next ›</Link>
    </nav>
</template>

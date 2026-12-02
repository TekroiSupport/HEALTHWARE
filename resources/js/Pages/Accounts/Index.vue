<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    accounts: { type: Object, required: true },
    filter: { type: String, required: true },
    q: { type: String, default: '' },
    labels: { type: Object, required: true },
    canCreate: { type: Boolean, required: true },
});

const page = usePage();
const status = computed(() => page.props.flash?.status);
const search = ref(props.q);
const filters = [
    ['all', 'All'],
    ['mine', 'Mine'],
    ['cluster', 'My cluster'],
    ['key', 'Key accounts'],
    ['government', 'Government'],
];

let timer;
watch(search, (value) => {
    clearTimeout(timer);
    timer = setTimeout(() => go({ q: value || undefined, page: undefined }), 300);
});

function go(params) {
    router.get('/accounts', { filter: props.filter === 'all' ? undefined : props.filter, q: props.q || undefined, ...params }, { preserveState: true, replace: true });
}

const range = computed(() => {
    const a = props.accounts;
    return a.total === 0 ? '0' : `${a.from}–${a.to} of ${a.total.toLocaleString('en-IN')}`;
});
</script>

<template>
    <Head title="Accounts" />
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">Accounts</h1>
            <p class="mt-1 text-muted">{{ accounts.total.toLocaleString('en-IN') }} accounts · financial columns arrive with the SAP connection</p>
        </div>
        <Link v-if="canCreate" href="/accounts/new" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink">+ New account</Link>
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
        <label class="sr-only" for="search">Search accounts</label>
        <input
            id="search"
            v-model="search"
            type="search"
            placeholder="Search name, city or SAP code"
            class="min-w-0 flex-1 rounded-lg border border-line bg-card px-3 py-2 sm:max-w-xs"
        />
        <span class="ml-auto text-sm text-muted">{{ range }}</span>
    </div>

    <div v-if="accounts.data.length === 0" class="mt-6 rounded-xl border border-line bg-card p-6 text-muted">
        No accounts match. {{ canCreate ? 'Check the spelling, then add it with + New account.' : '' }}
    </div>

    <div v-else class="mt-4 overflow-x-auto rounded-xl border border-line bg-card">
        <table class="w-full text-left text-sm">
            <thead class="border-b border-line text-xs tracking-wide text-muted uppercase">
                <tr>
                    <th class="px-4 py-3 font-medium">Account</th>
                    <th class="px-4 py-3 font-medium">Classification</th>
                    <th class="px-4 py-3 font-medium">Region · Cluster</th>
                    <th class="px-4 py-3 font-medium">Owner</th>
                    <th class="px-4 py-3 text-right font-medium">Open orders</th>
                    <th class="px-4 py-3 text-right font-medium">AR</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="a in accounts.data" :key="a.id" class="border-b border-line last:border-0 hover:bg-bg">
                    <td class="px-4 py-3">
                        <Link :href="`/accounts/${a.id}`" class="font-medium text-ink hover:text-brand">{{ a.name }}</Link>
                        <span v-if="a.tag" class="ml-2 rounded-full bg-chip px-2 py-0.5 text-xs">{{ labels.tag[a.tag] }}</span>
                        <div class="text-muted">{{ a.place }} · {{ a.sapCode ?? 'no SAP code yet' }}</div>
                    </td>
                    <td class="px-4 py-3">{{ labels.classification[a.classification] ?? a.classification }}</td>
                    <td class="px-4 py-3 whitespace-nowrap">{{ a.region }} · {{ a.cluster }}</td>
                    <td class="px-4 py-3 whitespace-nowrap">{{ a.owner ?? '—' }}</td>
                    <td class="px-4 py-3 text-right text-muted">—</td>
                    <td class="px-4 py-3 text-right text-muted">—</td>
                </tr>
            </tbody>
        </table>
    </div>

    <nav v-if="accounts.last_page > 1" class="mt-4 flex justify-end gap-2" aria-label="Pages">
        <Link v-if="accounts.prev_page_url" :href="accounts.prev_page_url" class="rounded-lg border border-line bg-card px-3 py-1.5" preserve-scroll>‹ Previous</Link>
        <Link v-if="accounts.next_page_url" :href="accounts.next_page_url" class="rounded-lg border border-line bg-card px-3 py-1.5" preserve-scroll>Next ›</Link>
    </nav>
</template>

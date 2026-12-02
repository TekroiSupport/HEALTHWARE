<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { money } from '../../money.js';

const props = defineProps({
    versions: { type: Object, required: true },
    filter: { type: String, required: true },
});

const filters = [
    ['all', 'All'],
    ['draft', 'Drafts'],
    ['pi', 'PIs'],
    ['budgetary', 'Budgetary'],
];
</script>

<template>
    <Head title="Quotations" />
    <h1 class="text-2xl font-semibold">Quotations</h1>
    <p class="mt-1 text-muted">{{ versions.total }} documents · click a row to open it in the builder · start a quotation from its opportunity</p>

    <nav class="mt-4 flex w-fit gap-1 rounded-lg bg-chip p-1 text-sm" aria-label="Filter">
        <button
            v-for="[key, label] in filters"
            :key="key"
            type="button"
            class="rounded-md px-3 py-1.5"
            :class="filter === key ? 'bg-card font-semibold shadow-sm' : ''"
            :aria-pressed="filter === key"
            @click="router.get('/quotations', { filter: key === 'all' ? undefined : key })"
        >
            {{ label }}
        </button>
    </nav>

    <div v-if="versions.data.length === 0" class="mt-6 rounded-xl border border-line bg-card p-6 text-muted">No quotations yet.</div>
    <div v-else class="mt-4 overflow-x-auto rounded-xl border border-line bg-card">
        <table class="w-full text-left text-sm">
            <thead class="border-b border-line text-xs tracking-wide text-muted uppercase">
                <tr>
                    <th class="px-4 py-3 font-medium">Document</th>
                    <th class="px-4 py-3 font-medium">Account</th>
                    <th class="px-4 py-3 font-medium">Category</th>
                    <th class="px-4 py-3 font-medium">Owner</th>
                    <th class="px-4 py-3 text-right font-medium">Value</th>
                    <th class="px-4 py-3 font-medium">Route</th>
                    <th class="px-4 py-3 font-medium">Status</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="v in versions.data" :key="v.id" class="cursor-pointer border-b border-line last:border-0 hover:bg-bg" @click="router.visit(`/quotations/${v.id}`)">
                    <td class="px-4 py-3 whitespace-nowrap">
                        <Link :href="`/quotations/${v.id}`" class="font-medium hover:text-brand" @click.stop>{{ v.number }}</Link> <span class="text-muted">v{{ v.version }}</span>
                    </td>
                    <td class="px-4 py-3">{{ v.account }}</td>
                    <td class="px-4 py-3">
                        {{ v.category }}
                        <div class="text-muted">{{ v.principal }}<template v-if="v.belowMsp !== null"> · {{ v.belowMsp ? `${v.belowMsp} below MSP` : '—' }}</template></div>
                    </td>
                    <td class="px-4 py-3 whitespace-nowrap">{{ v.owner ?? '—' }}</td>
                    <td class="px-4 py-3 text-right whitespace-nowrap">{{ money(v.value) }}</td>
                    <td class="px-4 py-3">{{ v.route }}</td>
                    <td class="px-4 py-3">{{ v.status }}</td>
                </tr>
            </tbody>
        </table>
    </div>
    <nav v-if="versions.last_page > 1" class="mt-4 flex justify-end gap-2" aria-label="Pages">
        <Link v-if="versions.prev_page_url" :href="versions.prev_page_url" class="rounded-lg border border-line bg-card px-3 py-1.5">‹ Previous</Link>
        <Link v-if="versions.next_page_url" :href="versions.next_page_url" class="rounded-lg border border-line bg-card px-3 py-1.5">Next ›</Link>
    </nav>
</template>

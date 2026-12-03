<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { money } from '../../money.js';

const props = defineProps({
    view: { type: String, required: true },
    mine: { type: Boolean, required: true },
    totals: { type: Object, required: true },
    columns: { type: Array, default: () => [] },
    list: { type: Object, default: null },
    stage: { type: String, default: null },
    canCreate: { type: Boolean, required: true },
    pipeline: { type: String, default: 'standard' },
});

const page = usePage();
const status = computed(() => page.props.flash?.status);

function go(params) {
    router.get(
        '/opportunities',
        { view: props.view === 'list' ? 'list' : undefined, mine: props.mine ? 1 : undefined, stage: props.stage ?? undefined, pipeline: props.pipeline === 'robotic' ? 'robotic' : undefined, ...params },
        { preserveState: false },
    );
}
</script>

<template>
    <Head title="Opportunities" />
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">Opportunities</h1>
            <p class="mt-1 text-muted">
                {{ totals.total }} {{ totals.total === 1 ? 'opportunity' : 'opportunities' }} · {{ totals.open }} open · {{ money(totals.openValue) }} · {{ money(totals.weighted) }} weighted
            </p>
        </div>
        <Link v-if="canCreate" href="/opportunities/new" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink">+ New opportunity</Link>
    </div>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <div class="mt-4 flex flex-wrap items-center gap-3 text-sm">
        <nav class="flex gap-1 rounded-lg bg-chip p-1" aria-label="Pipeline">
            <button type="button" class="rounded-md px-3 py-1.5" :class="pipeline === 'standard' ? 'bg-card font-semibold shadow-sm' : ''" :aria-pressed="pipeline === 'standard'" @click="go({ pipeline: undefined, stage: undefined })">Standard A–F</button>
            <button type="button" class="rounded-md px-3 py-1.5" :class="pipeline === 'robotic' ? 'bg-card font-semibold shadow-sm' : ''" :aria-pressed="pipeline === 'robotic'" @click="go({ pipeline: 'robotic', stage: undefined })">Robotic C1–C5</button>
        </nav>
        <nav class="flex gap-1 rounded-lg bg-chip p-1" aria-label="View">
            <button type="button" class="rounded-md px-3 py-1.5" :class="view === 'board' ? 'bg-card font-semibold shadow-sm' : ''" :aria-pressed="view === 'board'" @click="go({ view: undefined, stage: undefined })">Kanban</button>
            <button type="button" class="rounded-md px-3 py-1.5" :class="view === 'list' ? 'bg-card font-semibold shadow-sm' : ''" :aria-pressed="view === 'list'" @click="go({ view: 'list' })">List</button>
        </nav>
        <label class="flex items-center gap-2"><input type="checkbox" :checked="mine" @change="go({ mine: mine ? undefined : 1 })" /> Mine only</label>
        <span v-if="pipeline === 'robotic'" class="text-muted">Weighted = value × probability (by default C1 10% · C2 25% · C3 50% · C4 75%) · <Link href="/opportunities/robotic-report" class="text-brand underline">Robotic report (R11)</Link></span>
        <span v-else class="text-muted">Weighted = value × stage weight (A 10% · B 30% · C 50% · D 70%)</span>
    </div>

    <div v-if="view === 'board'" class="mt-4 flex gap-3 overflow-x-auto pb-2">
        <section v-for="col in columns" :key="col.stage" class="w-72 shrink-0 rounded-xl border border-line bg-card" :aria-label="`${col.stage} ${col.label}`">
            <header class="border-b border-line px-3 py-2">
                <p class="font-semibold">{{ col.stage }} <span class="font-normal">{{ col.label }}</span></p>
                <p class="text-sm text-muted">{{ money(col.value) }} · {{ col.count }}</p>
            </header>
            <ul class="space-y-2 p-2">
                <li v-for="o in col.cards" :key="o.id">
                    <Link :href="`/opportunities/${o.id}`" class="block rounded-lg border border-line p-3 hover:border-brand">
                        <p class="text-sm font-medium">{{ o.title }}</p>
                        <p class="text-xs text-muted">{{ o.account }} · {{ o.owner ?? '—' }}</p>
                        <p class="mt-1 flex justify-between text-sm"><span class="font-semibold">{{ money(o.value) }}</span><span class="text-muted">{{ o.ageDays }} d</span></p>
                        <p v-if="o.inactive" class="mt-1 text-xs font-medium text-bad">No activity 30 d</p>
                    </Link>
                </li>
                <li v-if="col.count > col.cards.length">
                    <Link :href="`/opportunities?view=list&stage=${col.stage}${pipeline === 'robotic' ? '&pipeline=robotic' : ''}`" class="block px-1 text-sm text-brand underline">+{{ col.count - col.cards.length }} more in list view</Link>
                </li>
                <li v-if="col.count === 0" class="px-1 py-2 text-sm text-muted">None</li>
            </ul>
        </section>
    </div>

    <template v-else>
        <div v-if="list.data.length === 0" class="mt-6 rounded-xl border border-line bg-card p-6 text-muted">No opportunities.</div>
        <div v-else class="mt-4 overflow-x-auto rounded-xl border border-line bg-card">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-line text-xs tracking-wide text-muted uppercase">
                    <tr>
                        <th class="px-4 py-3 font-medium">Opportunity</th>
                        <th class="px-4 py-3 font-medium">Principal</th>
                        <th class="px-4 py-3 font-medium">Stage</th>
                        <th class="px-4 py-3 text-right font-medium">Value</th>
                        <th class="px-4 py-3 font-medium">Close</th>
                        <th class="px-4 py-3 font-medium">Source</th>
                        <th class="px-4 py-3 font-medium">Owner</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="o in list.data" :key="o.id" class="border-b border-line last:border-0 hover:bg-bg">
                        <td class="px-4 py-3">
                            <Link :href="`/opportunities/${o.id}`" class="font-medium hover:text-brand">{{ o.title }}</Link>
                            <div class="text-muted">{{ o.account }}</div>
                        </td>
                        <td class="px-4 py-3">{{ o.principal }}</td>
                        <td class="px-4 py-3 whitespace-nowrap">{{ o.stage }} · {{ o.stageLabel }}</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">{{ money(o.value) }}</td>
                        <td class="px-4 py-3 whitespace-nowrap">{{ o.closeOn }}</td>
                        <td class="px-4 py-3">{{ o.source }}</td>
                        <td class="px-4 py-3 whitespace-nowrap">{{ o.owner ?? '—' }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <nav v-if="list.last_page > 1" class="mt-4 flex justify-end gap-2" aria-label="Pages">
            <Link v-if="list.prev_page_url" :href="list.prev_page_url" class="rounded-lg border border-line bg-card px-3 py-1.5">‹ Previous</Link>
            <Link v-if="list.next_page_url" :href="list.next_page_url" class="rounded-lg border border-line bg-card px-3 py-1.5">Next ›</Link>
        </nav>
    </template>
</template>

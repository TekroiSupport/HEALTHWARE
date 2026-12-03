<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import { money } from '../../money.js';

const props = defineProps({
    report: { type: Object, required: true },
    columns: { type: Array, required: true },
    rows: { type: Array, required: true },
    totals: { type: Object, default: null },
    notes: { type: Array, default: () => [] },
    filters: { type: Object, required: true },
    periodLabel: { type: String, required: true },
    options: { type: Object, required: true },
    frequencies: { type: Array, default: () => [] },
});
const f = reactive({ ...props.filters });
const has = (k) => props.report.filters.includes(k);
const clusters = computed(() => props.options.clusters.filter((c) => !f.region || c.region_id === Number(f.region)));
const query = computed(() => {
    const q = new URLSearchParams();
    for (const [k, v] of Object.entries(f)) if (v !== null && v !== '' && (k === 'period' ? has('period') : has(k))) q.set(k, v);
    return q.toString();
});
const apply = () => router.get(`/reports/${props.report.code}`, Object.fromEntries(new URLSearchParams(query.value)), { preserveState: false });
const nf = new Intl.NumberFormat('en-IN', { maximumFractionDigits: 2 });
const show = (v, type) => {
    if (v === null || v === undefined || v === '') return '—';
    if (type === 'money') return money(v);
    if (type === 'number') return nf.format(v);
    if (type === 'percent') return `${nf.format(v)}%`;
    if (type === 'date' && /^\d{4}-\d{2}-\d{2}$/.test(v)) return new Date(`${v}T00:00:00`).toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
    return v;
};
const numeric = (c) => ['money', 'number', 'percent'].includes(c.type);
// rows link to their record where the report gives one
const link = (row) =>
    row.opportunityId ? `/opportunities/${row.opportunityId}` : row.quoteId ? `/quotations/${row.quoteId}` : row.leadId ? `/leads/${row.leadId}`
        : row.eventId ? `/events/${row.eventId}` : row.demoId ? `/demos/${row.demoId}` : row.accountId ? `/accounts/${row.accountId}` : null;
// the cell that names the record carries the link
const linkKey = computed(() => ['quote', 'opportunity', 'document', 'contact', 'event', 'demo', 'customer'].find((k) => props.columns.some((c) => c.key === k)));
const sapDown = computed(() => props.notes.find((n) => n.startsWith('SAP could not be read')) ?? null);
const frequency = ref('weekly');
const subscribe = () => router.post(`/reports/${props.report.code}/subscribe?${query.value}`, { frequency: frequency.value }, { preserveScroll: true });
const page = usePage();
const status = computed(() => page.props.flash?.status);
const select = 'rounded-lg border border-line bg-card px-2 py-1.5 text-sm';
</script>

<template>
    <Head :title="`${report.code} ${report.title}`" />
    <Link href="/reports" class="text-sm text-muted underline">‹ Reports</Link>
    <div class="mt-2 flex flex-wrap items-end justify-between gap-3">
        <div class="min-w-0">
            <h1 class="text-2xl font-semibold">{{ report.code }} · {{ report.title }}</h1>
            <p class="mt-1 max-w-3xl text-muted">{{ report.description }}<span v-if="has('period')"> · {{ periodLabel }}</span></p>
        </div>
        <div class="flex gap-2 text-sm">
            <a :href="`/reports/${report.code}/excel?${query}`" class="rounded-lg border border-line bg-card px-3 py-2">Excel</a>
            <a :href="`/reports/${report.code}/print?${query}`" target="_blank" rel="noopener" class="rounded-lg border border-line bg-card px-3 py-2">Print / PDF</a>
        </div>
    </div>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>
    <form class="mt-4 flex flex-wrap items-end gap-2" @submit.prevent="apply">
        <label v-if="has('period')" class="grid gap-1 text-xs text-muted">Period
            <select v-model="f.period" :class="select"><option v-for="p in options.periods" :key="p.value" :value="p.value">{{ p.label }}</option></select></label>
        <label v-if="has('region')" class="grid gap-1 text-xs text-muted">Region
            <select v-model="f.region" :class="select" @change="f.cluster = null"><option :value="null">All</option><option v-for="r in options.regions" :key="r.id" :value="r.id">{{ r.name }}</option></select></label>
        <label v-if="has('cluster')" class="grid gap-1 text-xs text-muted">Cluster
            <select v-model="f.cluster" :class="select"><option :value="null">All</option><option v-for="c in clusters" :key="c.id" :value="c.id">{{ c.name }}</option></select></label>
        <label v-if="has('principal')" class="grid gap-1 text-xs text-muted">Principal
            <select v-model="f.principal" :class="select"><option :value="null">All</option><option v-for="p in options.principals" :key="p.id" :value="p.id">{{ p.name }}</option></select></label>
        <label v-if="has('owner') && options.owners.length > 1" class="grid gap-1 text-xs text-muted">Person
            <select v-model="f.owner" :class="select"><option :value="null">Everyone</option><option v-for="o in options.owners" :key="o.id" :value="o.id">{{ o.name }}</option></select></label>
        <button type="submit" class="rounded-lg bg-brand px-3 py-1.5 text-sm font-semibold text-brand-ink">Show</button>
        <span class="ml-auto flex items-end gap-2 text-sm">
            <label class="grid gap-1 text-xs text-muted">Send me this
                <select v-model="frequency" :class="select"><option v-for="fr in frequencies" :key="fr.value" :value="fr.value">{{ fr.label }}</option></select></label>
            <button type="button" class="rounded-lg border border-line bg-card px-3 py-1.5" @click="subscribe">Subscribe</button>
        </span>
    </form>

    <div class="mt-4 overflow-x-auto rounded-xl border border-line bg-card">
        <table class="w-full text-left text-sm" :style="{ minWidth: `${Math.max(40, columns.length * 8)}rem` }">
            <thead class="border-b border-line text-xs text-muted">
                <tr><th v-for="c in columns" :key="c.key" class="px-3 py-2 font-medium" :class="numeric(c) ? 'text-right' : ''">{{ c.label }}</th></tr>
            </thead>
            <tbody class="divide-y divide-line">
                <tr v-for="(row, i) in rows" :key="i">
                    <td v-for="c in columns" :key="c.key" class="px-3 py-2" :class="numeric(c) ? 'text-right whitespace-nowrap' : ''">
                        <Link v-if="c.key === linkKey && link(row)" :href="link(row)" class="hover:text-brand">{{ show(row[c.key], c.type) }}</Link>
                        <template v-else>{{ show(row[c.key], c.type) }}</template>
                    </td>
                </tr>
                <tr v-if="!rows.length"><td :colspan="columns.length" class="px-3 py-4" :class="sapDown ? 'text-bad' : 'text-muted'">{{ sapDown ?? 'Nothing for this period and these filters.' }}</td></tr>
            </tbody>
            <tfoot v-if="totals && rows.length" class="border-t-2 border-ink font-semibold">
                <tr><td v-for="c in columns" :key="c.key" class="px-3 py-2" :class="numeric(c) ? 'text-right whitespace-nowrap' : ''">{{ c.key in totals ? show(totals[c.key], c.type) : '' }}</td></tr>
            </tfoot>
        </table>
    </div>
    <p v-for="n in notes.filter((x) => x !== sapDown)" :key="n" class="mt-2 text-sm text-muted">{{ n }}</p>
</template>

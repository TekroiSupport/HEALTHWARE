<script setup>
/**
 * The role dashboard on Home (docs/SPEC.md section 16): Sales Exec, RM or NSM, as in the prototype.
 * SAP figures arrive after the page (deferred) and show "Reading SAP…" until then.
 */
import { Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { money } from '../money.js';

const props = defineProps({
    kind: { type: String, required: true },
    crm: { type: Object, required: true },
    sap: { type: Object, default: null },
    period: { type: String, required: true },
    periods: { type: Array, required: true },
});
const periodLabel = computed(() => props.periods.find((p) => p.value === props.period)?.label ?? props.period);
const pct = (v) => (v === null || v === undefined ? '—' : `${v}%`);
const loading = computed(() => props.sap === null || props.sap === undefined);
const s = computed(() => props.sap ?? {});

const kpis = computed(() => {
    const t = s.value.totals ?? {};
    const sapV = (v) => (loading.value ? '…' : s.value.sapError ? '—' : money(v ?? 0));
    const ofTarget = (v) => (loading.value || s.value.sapError || !t.target ? '' : `${Math.round(((v ?? 0) / t.target) * 100)}% of target`);
    const target = { label: `${props.kind === 'nsm' ? 'National target' : props.kind === 'rm' ? 'Team target' : 'Target'} · ${periodLabel.value}`, value: loading.value ? '…' : money(t.target ?? 0), sub: ofTarget(t.billed) };
    const booked = { label: 'Booked', value: sapV(t.booked), sub: ofTarget(t.booked) };
    const billed = { label: 'Billed', value: sapV(t.billed), sub: props.kind === 'nsm' ? (s.value.gmPercent != null ? `GM ${s.value.gmPercent}% · NSM only` : '') : ofTarget(t.billed), sap: true };
    if (props.kind === 'exec') {
        return [target, booked, billed,
            { label: 'My open quotes', value: String(props.crm.quotes.count), sub: `${props.crm.approvals.pending} pending approval` },
            { label: 'Demos → orders', value: pct(props.crm.demos.rate), sub: `${props.crm.demos.ordered} of ${props.crm.demos.held} · 90 days` }];
    }
    if (props.kind === 'rm') {
        return [target, booked, { ...billed, sub: loading.value || s.value.ar?.error ? '' : `AR due ${money(s.value.ar?.outstanding ?? 0)}` },
            { label: 'Approvals pending', value: String(props.crm.approvals.pending), sub: props.crm.approvals.medianHours != null ? `median ${props.crm.approvals.medianHours} h to decide` : '' },
            { label: 'Open PIs', value: money(props.crm.openPi), sub: `${props.crm.quotes.count} open quotations` }];
    }
    return [target, booked, billed,
        { label: 'MSP deviation', value: `${props.crm.msp.lines} lines`, sub: props.crm.msp.lines && props.crm.msp.below !== null ? `${money(props.crm.msp.below)} below MSP` : '', bad: props.crm.msp.lines > 0 },
        { label: 'Open PIs', value: money(props.crm.openPi), sub: props.crm.quotes.gmPercent != null ? `open quotations GM ${props.crm.quotes.gmPercent}%` : `${props.crm.quotes.count} open quotations` }];
});

const open = ref({});
const drillTitle = computed(() => ({ exec: 'By principal', rm: 'By Sales Exec', nsm: 'By team' })[props.kind]);
const maxStage = computed(() => Math.max(1, ...props.crm.pipeline.standard.map((x) => x.value), ...props.crm.pipeline.robotic.map((x) => x.value)));
// with SAP down, achievement is unknown: never a misleading zero
const sapMoney = (v) => (s.value.sapError ? '—' : money(v));
const sapPct = (v) => (s.value.sapError ? '—' : pct(v));
const choose = (e) => router.get('/', { period: e.target.value }, { preserveScroll: true });
</script>

<template>
    <section aria-label="Dashboard">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-lg font-semibold">{{ kind === 'nsm' ? 'National' : kind === 'rm' ? 'My team' : 'My numbers' }}</h2>
            <label class="flex items-center gap-2 text-sm text-muted">Period
                <select :value="period" class="rounded-lg border border-line bg-card px-2 py-1" @change="choose"><option v-for="p in periods" :key="p.value" :value="p.value">{{ p.label }}</option></select>
            </label>
        </div>

        <div class="mt-3 grid grid-cols-2 gap-3 md:grid-cols-5">
            <div v-for="k in kpis" :key="k.label" class="min-w-0 rounded-xl border border-line bg-card p-3">
                <p class="flex items-center gap-1 text-xs text-muted">{{ k.label }}<span v-if="k.sap" class="rounded bg-warn-soft px-1 text-[10px]">SAP</span></p>
                <p class="mt-1 truncate text-xl font-semibold" :class="k.bad ? 'text-bad' : ''">{{ k.value }}</p>
                <p class="truncate text-xs text-muted">{{ k.sub }}</p>
            </div>
        </div>
        <p v-if="!loading && s.sapError" class="mt-2 text-sm text-bad" role="alert">{{ s.sapError }}</p>
        <p v-if="!loading && s.unlinked?.length" class="mt-2 text-sm text-muted">No SAP sales employee set for {{ s.unlinked.join(', ') }}.</p>

        <div class="mt-4 grid gap-4 lg:grid-cols-2">
            <section class="min-w-0 rounded-xl border border-line bg-card">
                <div class="flex items-center justify-between border-b border-line px-4 py-3">
                    <h3 class="font-semibold">Target vs achievement · {{ drillTitle }}</h3>
                    <Link href="/targets" class="text-sm text-brand underline">Targets</Link>
                </div>
                <p v-if="loading" class="p-4 text-sm text-muted">Reading SAP…</p>
                <p v-else-if="!s.drill?.length" class="p-4 text-sm text-muted">No targets or sales for this period.</p>
                <div v-else class="overflow-x-auto">
                    <table class="w-full min-w-[28rem] text-sm">
                        <thead class="text-xs text-muted"><tr><th class="px-4 py-2 text-left font-medium">Name</th><th class="px-2 py-2 text-right font-medium">Target</th><th class="px-2 py-2 text-right font-medium">Booked</th><th class="px-2 py-2 text-right font-medium">Billed</th><th class="px-4 py-2 text-right font-medium">%</th></tr></thead>
                        <tbody class="divide-y divide-line">
                            <template v-for="(r, i) in s.drill" :key="i">
                                <tr :class="r.children.length ? 'cursor-pointer hover:bg-bg' : ''" @click="r.children.length && (open[i] = !open[i])">
                                    <td class="px-4 py-2 font-medium"><span v-if="r.children.length" class="mr-1 inline-block w-3 text-muted" aria-hidden="true">{{ open[i] ? '▾' : '▸' }}</span>{{ r.name }}</td>
                                    <td class="px-2 py-2 text-right whitespace-nowrap">{{ money(r.target) }}</td><td class="px-2 py-2 text-right whitespace-nowrap">{{ sapMoney(r.booked) }}</td>
                                    <td class="px-2 py-2 text-right whitespace-nowrap">{{ sapMoney(r.billed) }}</td><td class="px-4 py-2 text-right">{{ sapPct(r.percent) }}</td>
                                </tr>
                                <tr v-for="(c, j) in open[i] ? r.children : []" :key="`${i}-${j}`" class="bg-bg text-muted">
                                    <td class="px-4 py-1.5 pl-9">{{ c.name }}</td><td class="px-2 py-1.5 text-right whitespace-nowrap">{{ money(c.target) }}</td>
                                    <td class="px-2 py-1.5 text-right whitespace-nowrap">{{ sapMoney(c.booked) }}</td><td class="px-2 py-1.5 text-right whitespace-nowrap">{{ sapMoney(c.billed) }}</td><td class="px-4 py-1.5 text-right">{{ sapPct(c.percent) }}</td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="min-w-0 rounded-xl border border-line bg-card p-4">
                <div class="flex items-center justify-between"><h3 class="font-semibold">Pipeline by stage</h3><span class="text-sm text-muted">{{ money(crm.pipeline.weighted) }} weighted</span></div>
                <ul class="mt-3 space-y-1.5 text-sm">
                    <li v-for="b in [...crm.pipeline.standard, ...crm.pipeline.robotic.filter((x) => x.count)]" :key="b.stage" class="grid grid-cols-[7.5rem_1fr_auto] items-center gap-2">
                        <Link :href="`/opportunities?view=list&stage=${b.stage}${b.stage.startsWith('C') && b.stage.length === 2 ? '&pipeline=robotic' : ''}`" class="truncate hover:text-brand">{{ b.stage }} {{ b.label }}</Link>
                        <span class="h-2.5 rounded-full bg-chip"><span class="block h-2.5 rounded-full bg-brand" :style="{ width: `${Math.round((b.value / maxStage) * 100)}%` }" /></span>
                        <span class="text-right whitespace-nowrap text-muted">{{ b.count }} · {{ money(b.value) }}</span>
                    </li>
                </ul>
            </section>

            <section class="min-w-0 rounded-xl border border-line bg-card">
                <div class="flex items-center justify-between border-b border-line px-4 py-3">
                    <h3 class="font-semibold">Open quotations</h3>
                    <Link v-if="kind !== 'exec'" href="/reports/R07" class="text-sm text-brand underline">R07</Link>
                </div>
                <p v-if="!crm.quotes.rows.length" class="p-4 text-sm text-muted">None open.</p>
                <ul v-else class="divide-y divide-line text-sm">
                    <li v-for="q in crm.quotes.rows" :key="q.quoteId" class="flex flex-wrap justify-between gap-2 px-4 py-2">
                        <Link :href="`/quotations/${q.quoteId}`" class="min-w-0 truncate hover:text-brand">{{ q.quote }} · {{ q.account }}</Link>
                        <span class="ml-auto whitespace-nowrap">{{ money(q.value) }}<span v-if="q.gmPercent != null" class="text-muted"> · GM {{ q.gmPercent }}%</span></span>
                    </li>
                </ul>
            </section>

            <section class="min-w-0 rounded-xl border border-line bg-card">
                <div class="flex items-center justify-between border-b border-line px-4 py-3">
                    <h3 class="font-semibold">MSP deviation · {{ periodLabel }}</h3>
                    <Link href="/reports/R08" class="text-sm text-brand underline">R08</Link>
                </div>
                <p v-if="!crm.msp.rows.length" class="p-4 text-sm text-muted">No line approved below MSP.</p>
                <ul v-else class="divide-y divide-line text-sm">
                    <li v-for="(m, i) in crm.msp.rows" :key="i" class="flex flex-wrap justify-between gap-2 px-4 py-2">
                        <Link :href="`/quotations/${m.quoteId}`" class="min-w-0 truncate hover:text-brand">{{ m.quote }} · {{ m.item }} · {{ m.account }}</Link>
                        <span class="ml-auto whitespace-nowrap text-bad">{{ m.below }}% below</span>
                    </li>
                </ul>
            </section>

            <section class="min-w-0 rounded-xl border border-line bg-card">
                <div class="flex items-center justify-between border-b border-line px-4 py-3">
                    <h3 class="font-semibold">Lead funnel · {{ periodLabel }}</h3>
                    <Link href="/reports/R15" class="text-sm text-brand underline">R15</Link>
                </div>
                <p v-if="!crm.funnel.length" class="p-4 text-sm text-muted">No leads in this period.</p>
                <ul v-else class="divide-y divide-line text-sm">
                    <li v-for="f in crm.funnel" :key="f.source" class="flex justify-between gap-2 px-4 py-2"><span>{{ f.source }}</span><span class="text-muted">{{ f.total }} {{ f.total === 1 ? 'lead' : 'leads' }} · {{ f.converted }} converted · {{ pct(f.conversion) }}</span></li>
                </ul>
            </section>

            <section v-if="crm.visits" class="min-w-0 rounded-xl border border-line bg-card p-4 text-sm">
                <h3 class="font-semibold">Plan vs actual visits · {{ periodLabel }}</h3>
                <p v-if="!crm.visits.planned && !crm.visits.unplanned" class="mt-2 text-muted">No visit planned or logged.</p>
                <template v-else>
                    <p class="mt-2"><span class="text-xl font-semibold">{{ crm.visits.visited }}</span> of {{ crm.visits.planned }} planned visited · {{ pct(crm.visits.compliance) }} of those due</p>
                    <p class="text-muted"><span :class="crm.visits.missed ? 'text-bad' : ''">{{ crm.visits.missed }} missed</span> · {{ crm.visits.unplanned }} unplanned · {{ crm.visits.km.toLocaleString('en-IN') }} km between check-ins</p>
                </template>
                <Link href="/reports/R23" class="mt-1 inline-block text-brand underline">Travel and visits (R23)</Link>
            </section>

            <section class="min-w-0 rounded-xl border border-line bg-card p-4 text-sm">
                <h3 class="font-semibold">Receivables</h3>
                <p v-if="loading" class="mt-2 text-muted">Reading SAP…</p>
                <p v-else-if="s.ar?.error" class="mt-2 text-bad">SAP could not be read just now.</p>
                <p v-else class="mt-2"><span class="text-xl font-semibold">{{ money(s.ar?.outstanding ?? 0) }}</span> outstanding · <span :class="s.ar?.overdue ? 'text-bad' : 'text-muted'">{{ money(s.ar?.overdue ?? 0) }} overdue</span></p>
                <Link href="/reports/R24" class="mt-1 inline-block text-brand underline">AR ageing (R24)</Link>
            </section>
        </div>
    </section>
</template>

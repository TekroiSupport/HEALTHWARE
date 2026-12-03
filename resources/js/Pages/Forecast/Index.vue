<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import ForecastStatusPicker from '../../Components/ForecastStatusPicker.vue';
import { money } from '../../money.js';

const props = defineProps({
    tab: { type: String, required: true },
    who: { type: String, required: true },
    whoChoices: { type: Array, required: true },
    months: { type: Array, required: true },
    month: { type: String, default: null },
    status: { type: String, default: null },
    summary: { type: Array, required: true },
    totals: { type: Object, required: true },
    opportunities: { type: Number, required: true },
    statuses: { type: Array, required: true },
    lines: { type: Array, default: () => [] },
    moreLines: { type: Number, default: 0 },
    principals: { type: Array, default: () => [] },
});

const page = usePage();
const flash = computed(() => page.props.flash?.status);
const whoLabel = { mine: 'Mine', team: 'Team', all: 'National' };
const columns = computed(() => [...props.statuses.map((s) => ({ code: s.code, label: s.label })), { code: 'NONE', label: 'No status' }]);
const monthLabel = (m) => props.months.find((x) => x.value === m)?.label ?? m;
const qty = (n) => (Number.isInteger(n) ? n : n.toFixed(2));

function go(params) {
    router.get('/forecast', {
        tab: props.tab === 'principal' ? 'principal' : undefined,
        who: props.who === props.whoChoices[0] ? undefined : props.who,
        month: props.month ?? undefined,
        status: props.status ?? undefined,
        ...params,
    }, { preserveScroll: true });
}
const cell = (row, code) => (code === 'NONE' ? row.none : row.byStatus[code]);
</script>

<template>
    <Head title="Forecast" />
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">Forecast</h1>
            <p class="mt-1 text-muted">
                {{ opportunities }} {{ opportunities === 1 ? 'opportunity' : 'opportunities' }} · commit {{ money(totals.commit) }} · best case {{ money(totals.bestCase) }}
            </p>
            <p class="mt-1 text-sm text-muted">The month comes from the latest document: Proforma Invoice this month, Discounted Quote next month, Budgetary only the month after.</p>
        </div>
        <nav v-if="whoChoices.length > 1" class="flex gap-1 rounded-lg bg-chip p-1 text-sm" aria-label="Whose">
            <button v-for="w in whoChoices" :key="w" type="button" class="rounded-md px-3 py-1.5" :class="who === w ? 'bg-card font-semibold shadow-sm' : ''" :aria-pressed="who === w" @click="go({ who: w === whoChoices[0] ? undefined : w })">{{ whoLabel[w] }}</button>
        </nav>
    </div>

    <p v-if="flash" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ flash }}</p>

    <!-- phones: a card per month, commit and best case first -->
    <ul class="mt-6 space-y-3 sm:hidden">
        <li v-for="row in summary" :key="row.month" class="rounded-xl border bg-card p-4 text-sm" :class="month === row.month ? 'border-brand' : 'border-line'">
            <button type="button" class="flex w-full items-baseline justify-between gap-3 text-left" @click="go({ tab: undefined, month: month === row.month ? undefined : row.month })">
                <span class="font-semibold">{{ row.label }}</span>
                <span>commit <span class="font-semibold">{{ money(row.commit) }}</span> · best {{ money(row.bestCase) }}</span>
            </button>
            <p class="mt-2 flex flex-wrap gap-x-3 gap-y-1 text-muted">
                <template v-for="c in columns" :key="c.code">
                    <button v-if="cell(row, c.code) > 0" type="button" class="underline decoration-dotted" :class="c.code === 'NONE' ? 'text-warn' : ''" @click="go({ tab: undefined, month: row.month, status: c.code })">{{ c.label }} {{ money(cell(row, c.code)) }}</button>
                </template>
                <span v-if="row.commit === 0 && row.bestCase === 0 && row.none === 0 && Object.values(row.byStatus).every((v) => v === 0)">Nothing forecast</span>
            </p>
        </li>
    </ul>

    <div class="mt-6 hidden overflow-x-auto rounded-xl border border-line bg-card sm:block">
        <table class="w-full text-right text-sm">
            <thead class="text-xs tracking-wide text-muted uppercase">
                <tr>
                    <th class="px-3 py-2 text-left font-medium">Month</th>
                    <th v-for="c in columns" :key="c.code" class="px-3 py-2 font-medium whitespace-nowrap">{{ c.label }}</th>
                    <th class="px-3 py-2 font-medium">Commit</th>
                    <th class="px-3 py-2 font-medium whitespace-nowrap">Best case</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="row in summary" :key="row.month" class="border-t border-line">
                    <th class="px-3 py-2 text-left font-medium whitespace-nowrap">
                        <button type="button" class="underline decoration-dotted" :class="month === row.month ? 'text-brand' : ''" @click="go({ tab: undefined, month: month === row.month ? undefined : row.month })">{{ row.label }}</button>
                    </th>
                    <td v-for="c in columns" :key="c.code" class="px-3 py-2 whitespace-nowrap">
                        <button v-if="cell(row, c.code) > 0" type="button" class="hover:text-brand" :class="c.code === 'NONE' ? 'text-warn' : ''" @click="go({ tab: undefined, month: row.month, status: c.code })">{{ money(cell(row, c.code)) }}</button>
                        <span v-else class="text-muted">—</span>
                    </td>
                    <td class="px-3 py-2 font-semibold whitespace-nowrap">{{ money(row.commit) }}</td>
                    <td class="px-3 py-2 whitespace-nowrap">{{ money(row.bestCase) }}</td>
                </tr>
            </tbody>
        </table>
    </div>
    <p class="mt-2 text-xs text-muted">Commit = Expected + Likely. Best case = Commit + Not expected. Deferred and Cancelled are left out.</p>

    <nav class="mt-6 flex gap-1 rounded-lg bg-chip p-1 text-sm sm:w-fit" aria-label="View">
        <button type="button" class="flex-1 rounded-md px-3 py-1.5 whitespace-nowrap" :class="tab === 'lines' ? 'bg-card font-semibold shadow-sm' : ''" :aria-pressed="tab === 'lines'" @click="go({ tab: undefined })">Lines</button>
        <button type="button" class="flex-1 rounded-md px-3 py-1.5 whitespace-nowrap" :class="tab === 'principal' ? 'bg-card font-semibold shadow-sm' : ''" :aria-pressed="tab === 'principal'" @click="go({ tab: 'principal', month: undefined, status: undefined })">Principal order forecast</button>
    </nav>

    <template v-if="tab === 'lines'">
        <p v-if="month || status" class="mt-4 text-sm">
            Showing {{ month ? monthLabel(month) : 'all months' }}<template v-if="status"> · {{ status === 'NONE' ? 'no status' : columns.find((c) => c.code === status)?.label }}</template>
            · <button type="button" class="text-brand underline" @click="go({ month: undefined, status: undefined })">show all</button>
        </p>
        <p v-if="lines.length === 0" class="mt-4 rounded-xl border border-line bg-card p-6 text-muted">No forecast lines. An opportunity enters the forecast when a quotation is issued or a Proforma Invoice approved.</p>
        <ul v-else class="mt-4 divide-y divide-line rounded-xl border border-line bg-card">
            <li v-for="l in lines" :key="`${l.opportunityId}-${l.itemCode}-${l.document}`" class="grid gap-3 p-4 sm:grid-cols-[1fr_auto_auto] sm:items-start">
                <div class="min-w-0">
                    <p class="font-medium">{{ l.item }} <span class="font-normal text-muted">· {{ l.itemCode }}</span></p>
                    <p class="text-sm text-muted">
                        <Link :href="`/opportunities/${l.opportunityId}`" class="hover:text-brand">{{ l.opportunity }}</Link> · {{ l.account }}<template v-if="who !== 'mine'"> · {{ l.owner }}</template>
                    </p>
                    <p class="text-sm text-muted">{{ monthLabel(l.month) }} · {{ l.document }} · stage {{ l.stage }}</p>
                </div>
                <div class="text-sm sm:text-right">
                    <p class="font-semibold">{{ money(l.value) }}</p>
                    <p class="text-muted">× {{ qty(l.quantity) }}</p>
                </div>
                <ForecastStatusPicker :line="l" :statuses="statuses" />
            </li>
        </ul>
        <p v-if="moreLines" class="mt-2 text-sm text-muted">{{ moreLines }} more lines: choose a month or status above.</p>
    </template>

    <template v-else>
        <p v-if="principals.length === 0" class="mt-4 rounded-xl border border-line bg-card p-6 text-muted">No forecast lines.</p>
        <section v-for="p in principals" :key="p.principal" class="mt-4 rounded-xl border border-line bg-card">
            <div class="flex flex-wrap items-baseline justify-between gap-2 border-b border-line px-4 py-3">
                <h2 class="font-semibold">{{ p.principal }}</h2>
                <p class="text-sm text-muted">commit {{ money(p.commit) }} · best case {{ money(p.bestCase) }}</p>
            </div>
            <p v-if="p.stockError" class="px-4 pt-3 text-sm text-bad" role="alert">{{ p.stockError }}</p>
            <div class="overflow-x-auto">
                <table class="w-full text-right text-sm">
                    <thead class="text-xs tracking-wide text-muted uppercase">
                        <tr>
                            <th class="px-4 py-2 text-left font-medium">Item</th>
                            <th v-for="m in months" :key="m.value" class="px-3 py-2 font-medium whitespace-nowrap">{{ m.label }}</th>
                            <th class="px-3 py-2 font-medium">Commit</th>
                            <th class="px-3 py-2 font-medium whitespace-nowrap">Best case</th>
                            <template v-if="p.netting">
                                <th class="px-3 py-2 font-medium whitespace-nowrap">Free stock</th>
                                <th class="px-3 py-2 font-medium whitespace-nowrap">On order</th>
                                <th class="px-3 py-2 font-medium whitespace-nowrap">To order</th>
                            </template>
                            <th class="px-4 py-2 font-medium">Value</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="i in p.items" :key="i.itemCode" class="border-t border-line">
                            <td class="px-4 py-2 text-left">{{ i.item }}<span class="block text-xs text-muted">{{ i.itemCode }}<template v-if="i.partNumber && i.partNumber !== i.itemCode"> · {{ i.partNumber }}</template></span></td>
                            <td v-for="(m, n) in i.months" :key="n" class="px-3 py-2">{{ m.commitQty ? qty(m.commitQty) : '—' }}</td>
                            <td class="px-3 py-2 font-semibold">{{ qty(i.commitQty) }}</td>
                            <td class="px-3 py-2">{{ qty(i.bestCaseQty) }}</td>
                            <template v-if="p.netting">
                                <td class="px-3 py-2">{{ qty(i.available) }}</td>
                                <td class="px-3 py-2">{{ qty(i.onOrder) }}</td>
                                <td class="px-3 py-2 font-semibold" :class="i.toOrder > 0 ? 'text-brand' : 'text-muted'">{{ qty(i.toOrder) }}</td>
                            </template>
                            <td class="px-4 py-2 whitespace-nowrap">{{ money(i.commit) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
        <p class="mt-2 text-xs text-muted">Quantities are commit (Expected + Likely) by forecast month. Free stock is on hand less committed in the sales warehouses (below 0 when orders taken exceed stock); on order is open principal purchase orders; to order = commit less both.</p>
    </template>
</template>

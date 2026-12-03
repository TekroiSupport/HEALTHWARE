<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { money } from '../../money.js';

const props = defineProps({
    period: { type: String, required: true },
    periodLabel: { type: String, required: true },
    periods: { type: Array, required: true },
    board: { type: Object, required: true },
    canSet: { type: Boolean, required: true },
    canLock: { type: Boolean, required: true },
    locked: { type: Boolean, required: true },
    lockable: { type: Boolean, required: true },
    month: { type: String, required: true },
});
const page = usePage();
const status = computed(() => page.props.flash?.status);
const errors = computed(() => page.props.errors ?? {});
const open = ref({});
const single = computed(() => /^\d{4}-\d{2}$/.test(props.period));
const editMonth = computed(() => (single.value ? props.period : props.month));
// without SAP the CRM does not know what was billed: show a dash, not a misleading 0
const sapOk = computed(() => !props.board.sapError);
const amount = (v) => (sapOk.value ? money(v) : '—');
const pct = (p) => (p === null || !sapOk.value ? '—' : `${p}%`);
const bar = (p) => `width: ${Math.min(100, p ?? 0)}%`;
</script>

<template>
    <Head title="Targets" />
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">Targets</h1>
            <p class="mt-1 text-muted">
                {{ periodLabel }} · target {{ money(board.totals.target) }} · billed {{ amount(board.totals.billed) }}
                <template v-if="board.totals.percent !== null && sapOk"> ({{ pct(board.totals.percent) }})</template> · booked {{ amount(board.totals.booked) }}
            </p>
            <p class="mt-1 text-sm text-muted">Billed is invoices less credit notes, net of GST; booked is sales orders. Both come from SAP by sales employee.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <label for="period" class="sr-only">Period</label>
            <select id="period" :value="period" class="rounded-lg border border-line bg-card px-3 py-2" @change="router.get('/targets', { period: $event.target.value })">
                <option v-for="p in periods" :key="p.value" :value="p.value">{{ p.label }}</option>
            </select>
            <button v-if="canLock && lockable && !locked" type="button" class="rounded-lg border border-line bg-card px-3 py-2 text-sm" @click="router.post('/targets/lock', { month: period })">Lock {{ periodLabel }}</button>
            <span v-if="locked" class="rounded-full bg-chip px-3 py-1 text-sm">Locked</span>
        </div>
    </div>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>
    <p v-for="(e, k) in errors" :key="k" class="mt-2 text-sm text-bad" role="alert">{{ e }}</p>
    <p v-if="board.sapError" class="mt-4 rounded-lg bg-warn-soft px-3 py-2 text-sm text-warn" role="status">{{ board.sapError }}</p>
    <p v-if="board.unlinked.length" class="mt-2 text-sm text-warn">No SAP sales employee set for {{ board.unlinked.join(', ') }}: their achievement cannot be read. The CRM Admin sets it.</p>

    <p v-if="board.rows.length === 0" class="mt-6 rounded-xl border border-line bg-card p-6 text-muted">No Sales Execs here.</p>
    <ul v-else class="mt-6 divide-y divide-line rounded-xl border border-line bg-card">
        <li v-for="r in board.rows" :key="r.userId" class="p-4">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <button type="button" class="text-left" :aria-expanded="!!open[r.userId]" @click="open[r.userId] = !open[r.userId]">
                    <span class="font-medium">{{ r.name }}</span>
                    <span class="block text-sm text-muted">target {{ money(r.target) }} · billed {{ amount(r.billed) }} · booked {{ amount(r.booked) }}</span>
                </button>
                <div class="flex items-center gap-3">
                    <span class="font-semibold" :class="r.percent !== null && r.percent >= 100 ? 'text-brand' : ''">{{ pct(r.percent) }}</span>
                    <Link v-if="canSet" :href="`/targets/${r.userId}/${editMonth}`" class="text-sm text-brand underline">Set {{ single ? '' : 'monthly ' }}target</Link>
                </div>
            </div>
            <div class="mt-2 h-2 overflow-hidden rounded-full bg-chip" aria-hidden="true"><div class="h-full rounded-full bg-brand" :style="bar(r.percent)"></div></div>
            <div v-if="open[r.userId]" class="mt-3 overflow-x-auto">
                <p v-if="r.principals.length === 0" class="text-sm text-muted">No principal targets or sales in this period.</p>
                <table v-else class="w-full text-right text-sm">
                    <thead class="text-xs tracking-wide text-muted uppercase">
                        <tr>
                            <th class="py-1 pr-3 text-left font-medium">Principal</th>
                            <th class="py-1 pr-3 font-medium">Target</th>
                            <th class="py-1 pr-3 font-medium">Qty</th>
                            <th class="py-1 pr-3 font-medium">Booked</th>
                            <th class="py-1 pr-3 font-medium">Billed</th>
                            <th class="py-1 font-medium">Billed qty</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="p in r.principals" :key="p.principal" class="border-t border-line">
                            <td class="py-1 pr-3 text-left">{{ p.principal }}</td>
                            <td class="py-1 pr-3 whitespace-nowrap">{{ p.targetValue ? money(p.targetValue) : '—' }}</td>
                            <td class="py-1 pr-3">{{ p.targetQty || '—' }}</td>
                            <td class="py-1 pr-3 whitespace-nowrap">{{ amount(p.booked) }}</td>
                            <td class="py-1 pr-3 whitespace-nowrap">{{ amount(p.billed) }}</td>
                            <td class="py-1">{{ sapOk ? p.billedQty : '—' }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </li>
    </ul>
    <p class="mt-2 text-xs text-muted">The Sales Exec sees their own targets; only the Regional Manager or the NSM sets them. Finance locks a month once it has ended.</p>
</template>

<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import ActivityPanel from '../../Components/ActivityPanel.vue';
import Field from '../../Components/Field.vue';
import ForecastStatusPicker from '../../Components/ForecastStatusPicker.vue';
import RoboticPanel from '../../Components/RoboticPanel.vue';
import { money } from '../../money.js';

const props = defineProps({
    opportunity: { type: Object, required: true },
    moves: { type: Array, required: true },
    options: { type: Object, required: true },
    canEdit: { type: Boolean, required: true },
    quotes: { type: Array, default: () => [] },
    newQuoteCategories: { type: Array, default: () => [] },
    activities: { type: Object, required: true },
    demos: { type: Array, default: () => [] },
    canRequestDemo: { type: Boolean, default: false },
    forecast: { type: Object, default: null },
    order: { type: Object, default: () => ({ current: null, canRecord: false, dealer: false }) },
    dealer: { type: Object, default: null },
    robotic: { type: Object, default: null },
});

const page = usePage();
const status = computed(() => page.props.flash?.status);
const stageErrors = computed(() => {
    const e = page.props.errors?.stage;
    return e ? (Array.isArray(e) ? e : [e]) : [];
});
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
const o = computed(() => props.opportunity);
const steps = computed(() => (props.opportunity.pipeline === 'robotic' ? ['C1', 'C2', 'C3', 'C4', 'C5'] : ['A', 'B', 'C', 'D', 'F']));
const labels = {
    A: 'Prospect', B: 'Demo', C: 'Quotation', D: 'Negotiation', F: 'Order',
    C1: 'Lead', C2: 'Prospect', C3: 'Mentally convinced', C4: 'Stakeholder negotiations', C5: 'Close',
};

const move = useForm({ stage: '', loss_reason: '', competitor: '', remarks: '', reopen_reason: '' });
const chosen = computed(() => props.moves.find((m) => m.stage === move.stage));
function pick(m) {
    move.reset();
    move.clearErrors();
    move.stage = m.stage;
}
function submit() {
    move.transform((d) => Object.fromEntries(Object.entries(d).map(([k, v]) => [k, v === '' ? null : v]))).post(`/opportunities/${o.value.id}/move`, {
        preserveScroll: true,
        onSuccess: () => move.reset(),
    });
}
</script>

<template>
    <Head :title="o.title" />
    <Link href="/opportunities" class="text-sm text-muted underline">‹ Opportunities</Link>
    <div class="mt-2 flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">{{ o.title }}</h1>
            <p class="mt-1 text-muted">
                <Link :href="`/accounts/${o.account.id}`" class="underline">{{ o.account.name }}</Link> · {{ o.account.place }}
            </p>
            <p class="mt-1 text-sm text-muted">
                {{ o.principal }} · {{ o.channel === 'dealer' ? 'through a dealer' : 'direct' }} · owner {{ o.owner ?? '—' }} · source {{ o.source }}
                <template v-if="o.lead"> · from lead <Link :href="`/leads/${o.lead.id}`" class="underline">{{ o.lead.name }}</Link></template>
            </p>
        </div>
        <Link v-if="canEdit" :href="`/opportunities/${o.id}/edit`" class="rounded-lg border border-line bg-card px-4 py-2 font-medium">Edit</Link>
    </div>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <ol class="mt-5 flex flex-wrap gap-2" aria-label="Stages">
        <li
            v-for="s in steps"
            :key="s"
            class="rounded-full px-3 py-1 text-sm"
            :class="o.stage === s ? 'bg-brand font-semibold text-brand-ink' : 'bg-chip text-muted'"
            :aria-current="o.stage === s ? 'step' : undefined"
        >
            {{ s }} {{ labels[s] }}
        </li>
        <li v-if="o.stage === 'E'" class="rounded-full bg-bad px-3 py-1 text-sm font-semibold text-white" aria-current="step">E Lost / Cancelled</li>
    </ol>
    <p v-if="o.stage === 'E'" class="mt-2 text-sm">Lost: {{ o.lossReason }}<template v-if="o.competitor"> · to {{ o.competitor }}</template></p>

    <div class="mt-6 grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <div class="grid grid-cols-3 gap-3">
                <div class="rounded-xl border border-line bg-card p-4"><p class="text-xl font-semibold">{{ money(o.value) }}</p><p class="text-sm text-muted">Expected value</p></div>
                <div class="rounded-xl border border-line bg-card p-4"><p class="text-xl font-semibold">{{ money(o.weighted) }}</p><p class="text-sm text-muted">Weighted</p></div>
                <div class="rounded-xl border border-line bg-card p-4"><p class="text-xl font-semibold">{{ o.closeOn }}</p><p class="text-sm text-muted">Expected close</p></div>
            </div>

            <section v-if="moves.length" class="rounded-xl border border-line bg-card p-4">
                <h2 class="font-semibold">{{ moves[0].reopen ? 'Reopen' : 'Move to' }}</h2>
                <div class="mt-3 flex flex-wrap gap-2">
                    <button
                        v-for="m in moves"
                        :key="m.stage"
                        type="button"
                        class="rounded-lg border px-3 py-1.5 text-sm"
                        :class="move.stage === m.stage ? 'border-brand bg-brand text-brand-ink' : m.stage === 'E' ? 'border-bad text-bad' : 'border-line'"
                        :aria-pressed="move.stage === m.stage"
                        @click="pick(m)"
                    >
                        {{ m.stage }} {{ m.label }}
                    </button>
                </div>

                <div v-if="chosen && chosen.missing.length" class="mt-4 rounded-lg bg-bg p-3 text-sm" role="status">
                    <p class="font-medium">Before {{ chosen.stage }} {{ chosen.label }}:</p>
                    <ul class="mt-1 list-disc pl-5">
                        <li v-for="m in chosen.missing" :key="m">{{ m }}</li>
                    </ul>
                </div>

                <form v-if="chosen && (chosen.missing.length === 0 || chosen.stage === 'E')" class="mt-4 grid gap-3 sm:grid-cols-2" novalidate @submit.prevent="submit">
                    <template v-if="chosen.stage === 'E'">
                        <Field id="loss_reason" label="Loss reason" required>
                            <select id="loss_reason" v-model="move.loss_reason" :class="input">
                                <option value="" disabled>Choose</option>
                                <option v-for="r in options.lossReasons" :key="r.code" :value="r.code">{{ r.label }}</option>
                            </select>
                        </Field>
                        <Field v-if="move.loss_reason === 'COMPETITOR'" id="competitor" label="Competitor" required>
                            <select id="competitor" v-model="move.competitor" :class="input">
                                <option value="" disabled>Choose</option>
                                <option v-for="c in options.competitors" :key="c.code" :value="c.code">{{ c.label }}</option>
                            </select>
                        </Field>
                        <Field id="move-remarks" label="Remarks" :required="move.loss_reason === 'OTHER'" class="sm:col-span-2">
                            <textarea id="move-remarks" v-model="move.remarks" :class="input" rows="2" maxlength="2000" />
                        </Field>
                    </template>
                    <Field v-if="chosen.reopen" id="reopen_reason" label="Why reopen" required class="sm:col-span-2">
                        <input id="reopen_reason" v-model="move.reopen_reason" :class="input" maxlength="500" />
                    </Field>
                    <ul v-if="stageErrors.length" class="list-disc pl-5 text-sm text-bad sm:col-span-2" role="alert">
                        <li v-for="e in stageErrors" :key="e">{{ e }}</li>
                    </ul>
                    <div class="flex gap-3 sm:col-span-2">
                        <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="move.processing">
                            Move to {{ chosen.stage }}
                        </button>
                        <button type="button" class="px-3 py-2 text-muted underline" @click="move.reset()">Cancel</button>
                    </div>
                </form>
            </section>

            <RoboticPanel v-if="robotic" :opportunity-id="o.id" :panel="robotic" />

            <section class="rounded-xl border border-line bg-card">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3">
                    <h2 class="font-semibold">Quotations</h2>
                    <div v-if="newQuoteCategories.length" class="flex flex-wrap gap-2">
                        <button
                            v-for="c in newQuoteCategories"
                            :key="c.value"
                            type="button"
                            class="rounded-lg border border-line px-3 py-1 text-sm"
                            @click="router.post(`/opportunities/${o.id}/quotations`, { category: c.value })"
                        >
                            + {{ c.label }}
                        </button>
                    </div>
                </div>
                <p v-if="page.props.errors?.category" class="px-4 pt-3 text-sm text-bad">{{ page.props.errors.category }}</p>
                <p v-if="quotes.length === 0" class="p-4 text-muted">No quotations yet.</p>
                <ul v-else class="divide-y divide-line">
                    <li v-for="q in quotes" :key="q.id" class="flex flex-wrap items-start justify-between gap-2 p-4 text-sm">
                        <div>
                            <Link :href="`/quotations/${q.id}`" class="font-medium hover:text-brand">{{ q.label }} · {{ q.category }}</Link>
                            <p class="text-muted">{{ q.route }}</p>
                        </div>
                        <div class="text-right"><p class="font-medium">{{ money(q.value) }}</p><p class="text-muted">{{ q.status }}</p></div>
                    </li>
                </ul>
            </section>

            <section class="rounded-xl border border-line bg-card">
                <div class="flex flex-wrap items-baseline justify-between gap-2 border-b border-line px-4 py-3">
                    <h2 class="font-semibold">Forecast</h2>
                    <p v-if="forecast" class="text-sm text-muted">{{ forecast.month }} · {{ forecast.document }} · commit {{ money(forecast.totals.commit) }}</p>
                </div>
                <p v-if="!forecast" class="p-4 text-sm text-muted">Not in the forecast yet: it enters when a quotation is issued or a Proforma Invoice approved.</p>
                <ul v-else class="divide-y divide-line">
                    <li v-for="l in forecast.lines" :key="l.itemCode" class="flex flex-wrap items-start justify-between gap-3 p-4 text-sm">
                        <div class="min-w-0">
                            <p class="font-medium">{{ l.item }}</p>
                            <p class="text-muted">{{ l.itemCode }} · × {{ l.quantity }} · {{ money(l.value) }}</p>
                        </div>
                        <ForecastStatusPicker :line="l" :statuses="forecast.statuses" />
                    </li>
                </ul>
            </section>

            <section class="rounded-xl border border-line bg-card">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3">
                    <h2 class="font-semibold">{{ dealer ? 'End-user PO and dealer order' : 'Customer PO and order' }}</h2>
                    <Link v-if="order.canRecord" :href="`/opportunities/${o.id}/order/new`" class="text-sm font-medium text-brand underline">+ Record customer PO</Link>
                </div>
                <div v-if="order.current" class="flex flex-wrap items-start justify-between gap-2 p-4 text-sm">
                    <div>
                        <Link :href="`/orders/${order.current.id}`" class="font-medium hover:text-brand">PO {{ order.current.poNumber }}</Link>
                        <p class="text-muted">{{ order.current.orderNumber ? `Sales order ${order.current.orderNumber}` : order.current.statusLabel }}</p>
                    </div>
                    <p class="font-medium">{{ money(order.current.poValue) }}</p>
                </div>
                <p v-else-if="!dealer" class="p-4 text-muted">No customer PO yet. It is recorded against an issued Proforma Invoice.</p>
                <template v-if="dealer">
                    <div v-if="dealer.canRaise" class="flex flex-wrap gap-3 px-4 pt-3 text-sm">
                        <Link :href="`/end-user-pos/new?opportunity=${o.id}`" class="font-medium text-brand underline">+ End-user PO</Link>
                        <Link :href="`/dealer-orders/new?opportunity=${o.id}`" class="font-medium text-brand underline">+ Dealer order</Link>
                    </div>
                    <p v-if="!dealer.endUserPos.length && !dealer.orders.length" class="p-4 text-muted">No end-user PO or dealer order yet.</p>
                    <ul class="divide-y divide-line text-sm">
                        <li v-for="p in dealer.endUserPos" :key="`p${p.id}`" class="flex flex-wrap justify-between gap-2 p-4">
                            <Link :href="`/end-user-pos/${p.id}`" class="font-medium hover:text-brand">End-user PO {{ p.poNumber }} · via {{ p.dealer }}</Link>
                            <span class="font-medium">{{ money(p.total) }}</span>
                        </li>
                        <li v-for="d in dealer.orders" :key="`d${d.id}`" class="flex flex-wrap justify-between gap-2 p-4">
                            <div>
                                <Link :href="`/dealer-orders/${d.id}`" class="font-medium hover:text-brand">Dealer order {{ d.ref }} · {{ d.dealer }}</Link>
                                <p class="text-muted">{{ d.orderNumber ? `Sales order ${d.orderNumber}` : d.status }}</p>
                            </div>
                            <span class="font-medium">{{ money(d.total) }}</span>
                        </li>
                    </ul>
                </template>
            </section>

            <section class="rounded-xl border border-line bg-card">
                <div class="flex items-center justify-between border-b border-line px-4 py-3">
                    <h2 class="font-semibold">Demos</h2>
                    <Link v-if="canRequestDemo" :href="`/opportunities/${o.id}/demos/new`" class="text-sm font-medium text-brand underline">+ Request demo</Link>
                </div>
                <p v-if="demos.length === 0" class="p-4 text-muted">No demos yet. An approved demo lets the opportunity enter stage B.</p>
                <ul v-else class="divide-y divide-line">
                    <li v-for="d in demos" :key="d.id">
                        <Link :href="`/demos/${d.id}`" class="flex flex-wrap items-start justify-between gap-2 p-4 text-sm hover:bg-bg">
                            <div>
                                <p class="font-medium">{{ d.no }} · {{ d.unit }}</p>
                                <p class="text-muted">{{ d.dates }}<template v-if="d.engineer"> · engineer {{ d.engineer }}</template></p>
                            </div>
                            <span class="rounded-full bg-chip px-2 py-0.5 text-xs">{{ d.statusLabel }}</span>
                        </Link>
                    </li>
                </ul>
            </section>

            <section class="rounded-xl border border-line bg-card">
                <h2 class="border-b border-line px-4 py-3 font-semibold">BOM lines</h2>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs tracking-wide text-muted uppercase">
                            <tr>
                                <th class="px-4 py-2 font-medium">Product</th>
                                <th class="px-4 py-2 font-medium">Item / description</th>
                                <th class="px-4 py-2 text-right font-medium">Qty</th>
                                <th class="px-4 py-2 text-right font-medium">Unit value</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(l, i) in o.lines" :key="i" class="border-t border-line">
                                <td class="px-4 py-2">{{ l.product }}</td>
                                <td class="px-4 py-2">{{ l.description }}</td>
                                <td class="px-4 py-2 text-right">{{ l.quantity }}</td>
                                <td class="px-4 py-2 text-right">{{ l.unitValue === null ? '—' : money(l.unitValue) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <aside class="space-y-6">
            <section class="rounded-xl border border-line bg-card p-4 text-sm">
                <h2 class="mb-2 font-semibold">Contact</h2>
                <Link v-if="o.doctorId" :href="`/doctors/${o.doctorId}`" class="text-brand underline">{{ o.contact }}</Link>
                <p v-else>{{ o.contact }}</p>
                <p v-if="o.remarks" class="mt-3 border-t border-line pt-3 text-muted">{{ o.remarks }}</p>
            </section>
            <ActivityPanel :panel="activities" :can-plan="activities.canPlan" default-subject="Follow up" />

            <section class="rounded-xl border border-line bg-card">
                <h2 class="border-b border-line px-4 py-3 font-semibold">History</h2>
                <ol class="divide-y divide-line">
                    <li v-for="(h, i) in o.history" :key="i" class="p-4 text-sm">
                        <p class="font-medium">{{ h.text }}</p>
                        <p class="text-muted">{{ h.at }} · {{ h.by }}</p>
                        <p v-if="h.remarks" class="mt-1">{{ h.remarks }}</p>
                    </li>
                </ol>
            </section>
        </aside>
    </div>
</template>

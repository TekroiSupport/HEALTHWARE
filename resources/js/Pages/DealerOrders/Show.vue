<script setup>
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import Field from '../../Components/Field.vue';
import SerialsPanel from '../../Components/SerialsPanel.vue';
import { money } from '../../money.js';

const props = defineProps({
    order: { type: Object, required: true },
    canDecide: { type: Boolean, required: true },
    canRelease: { type: Boolean, required: true },
    canEdit: { type: Boolean, required: true },
    missingRates: { type: Array, default: () => [] },
    serials: { type: Object, required: true },
});
const page = usePage();
const status = computed(() => page.props.flash?.status);
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
const decision = useForm({ action: '', remarks: '' });
const act = (url, action) => {
    decision.action = action;
    decision.post(url, { preserveScroll: true });
};
const chip = { ORDERED: 'bg-brand text-brand-ink', QUEUED: 'bg-chip', PENDING: 'bg-warn-soft', CREDIT_HOLD: 'bg-warn-soft', RETURNED: 'bg-warn-soft', REJECTED: 'bg-bad text-white' };
</script>

<template>
    <Head :title="order.ref" />
    <Link :href="order.opportunity ? `/opportunities/${order.opportunity.id}` : '/dealer-orders'" class="text-sm text-muted underline">‹ {{ order.opportunity?.title ?? 'Dealer orders' }}</Link>
    <div class="mt-2 flex flex-wrap items-center gap-3">
        <h1 class="text-2xl font-semibold">Dealer order {{ order.ref }}</h1>
        <span class="rounded-full px-2 py-0.5 text-sm" :class="chip[order.status]">{{ order.statusLabel }}</span>
    </div>
    <p class="mt-1 text-muted">{{ order.dealer }}</p>
    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <div class="mt-6 grid max-w-6xl gap-6 lg:grid-cols-[1fr_22rem]">
        <div class="min-w-0 space-y-6">
            <section class="rounded-xl border border-line bg-card p-4 text-sm">
                <dl class="grid gap-3 sm:grid-cols-3">
                    <div><dt class="text-muted">Dealer PO</dt><dd class="font-medium">{{ order.poNumber }} · {{ order.poDate }}</dd></div>
                    <div><dt class="text-muted">Delivery date</dt><dd>{{ order.deliverBy }}</dd></div>
                    <div><dt class="text-muted">Total before GST</dt><dd class="font-medium">{{ money(order.total) }}</dd></div>
                    <div><dt class="text-muted">Approver</dt><dd>{{ order.approver }}</dd></div>
                    <div><dt class="text-muted">Sales order</dt><dd class="font-medium">{{ order.orderNumber ?? (order.status === 'QUEUED' ? 'Not yet posted' : '—') }}</dd></div>
                    <div><dt class="text-muted">Raised</dt><dd>{{ order.by }} · {{ order.at }}</dd></div>
                    <div class="sm:col-span-3"><dt class="text-muted">Dealer PO file</dt><dd><a :href="`/dealer-orders/${order.id}/po-file`" class="break-all text-brand underline">{{ order.fileName }}</a></dd></div>
                    <div v-if="order.endUserPos" class="sm:col-span-3"><dt class="text-muted">End-user POs sent with the sales order</dt><dd>{{ order.endUserPos }}</dd></div>
                </dl>
                <p v-if="order.postingError" class="mt-3 rounded-lg bg-warn-soft px-3 py-2" role="alert">SAP refused the sales order: {{ order.postingError }} See "Not yet posted".</p>
                <p v-if="order.remarks" class="mt-3 rounded-lg bg-chip px-3 py-2">Remarks: {{ order.remarks }}</p>
                <Link v-if="canEdit" :href="`/dealer-orders/${order.id}/edit`" class="mt-3 inline-block rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink">Correct and send again</Link>
            </section>

            <section class="rounded-xl border border-line bg-card">
                <h2 class="border-b border-line px-4 py-3 font-semibold">Items</h2>
                <ul class="divide-y divide-line text-sm">
                    <li v-for="l in order.lines" :key="l.id" class="px-4 py-3">
                        <div class="flex flex-wrap justify-between gap-2">
                            <div class="min-w-0">
                                <p class="font-medium">{{ l.quantity }} × {{ l.name }}</p>
                                <p class="text-muted">{{ l.partNumber ?? l.itemCode }} · MRP {{ money(l.mrp) }}<span v-if="l.msp !== null"> · MSP {{ money(l.msp) }}</span></p>
                            </div>
                            <div class="text-right">
                                <p class="font-medium">Dealer {{ money(l.price) }}</p>
                                <p class="text-muted">End user {{ l.endUserPrice === null ? '—' : money(l.endUserPrice) }}</p>
                                <p v-if="l.belowMsp" class="text-bad">Below MSP</p>
                            </div>
                        </div>
                        <p class="mt-1 text-muted">
                            End-user POs: {{ l.linked }} of {{ l.quantity }} linked<template v-for="k in l.links" :key="k.id"> · <Link :href="`/end-user-pos/${k.po.id}`" class="text-brand underline">{{ k.po.organisation }} ({{ k.quantity }})</Link></template>
                        </p>
                    </li>
                </ul>
            </section>

            <SerialsPanel :panel="serials" dealer />

            <section v-if="order.overdue.length" class="rounded-xl border border-line bg-card">
                <h2 class="border-b border-line px-4 py-3 font-semibold">Dealer invoices overdue more than {{ order.overdueDays }} days</h2>
                <ul class="divide-y divide-line text-sm">
                    <li v-for="i in order.overdue" :key="i.docNum" class="flex justify-between gap-2 px-4 py-2"><span>Invoice {{ i.docNum }} · {{ i.days }} days</span><span class="font-medium">{{ money(i.balance) }}</span></li>
                </ul>
            </section>
        </div>

        <aside class="min-w-0 space-y-4">
            <section v-if="canDecide || canRelease" class="rounded-xl border border-line bg-card p-4">
                <h2 class="font-semibold">{{ canRelease ? 'Credit hold' : 'Your decision' }}</h2>
                <p v-if="missingRates.length" class="mt-2 text-sm text-bad">Sales Support must set the GST rate of {{ missingRates.join(', ') }} before approval.</p>
                <form class="mt-3 space-y-3" @submit.prevent>
                    <Field id="remarks" label="Remarks" :error="decision.errors.remarks" :hint="canRelease ? 'Needed either way' : 'Needed to return or reject'">
                        <textarea id="remarks" v-model="decision.remarks" rows="3" maxlength="500" :class="input" />
                    </Field>
                    <div v-if="canDecide" class="flex flex-wrap gap-2">
                        <button type="button" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="decision.processing" @click="act(`/dealer-orders/${order.id}/decide`, 'approve')">Approve</button>
                        <button type="button" class="rounded-lg border border-line px-4 py-2 disabled:opacity-60" :disabled="decision.processing" @click="act(`/dealer-orders/${order.id}/decide`, 'return')">Return</button>
                        <button type="button" class="rounded-lg border border-line px-4 py-2 disabled:opacity-60" :disabled="decision.processing" @click="act(`/dealer-orders/${order.id}/decide`, 'reject')">Reject</button>
                    </div>
                    <div v-else class="flex flex-wrap gap-2">
                        <button type="button" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="decision.processing" @click="act(`/dealer-orders/${order.id}/hold`, 'release')">Release the hold</button>
                        <button type="button" class="rounded-lg border border-line px-4 py-2 disabled:opacity-60" :disabled="decision.processing" @click="act(`/dealer-orders/${order.id}/hold`, 'reject')">Reject the order</button>
                    </div>
                </form>
            </section>
            <section class="rounded-xl border border-line bg-card">
                <h2 class="border-b border-line px-4 py-3 font-semibold">History</h2>
                <ul class="divide-y divide-line text-sm">
                    <li v-for="(h, i) in order.history" :key="i" class="px-4 py-2">{{ h.action }} <span class="text-muted">· {{ h.by }} · {{ h.at }}</span><p v-if="h.remarks" class="text-muted">{{ h.remarks }}</p></li>
                </ul>
            </section>
        </aside>
    </div>
</template>

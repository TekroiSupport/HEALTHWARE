<script setup>
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import CustomerDetails from '../../Components/CustomerDetails.vue';
import Field from '../../Components/Field.vue';
import SerialsPanel from '../../Components/SerialsPanel.vue';
import { customerFields } from '../../customerForm.js';
import { money } from '../../money.js';

const props = defineProps({
    order: { type: Object, required: true },
    customerRequests: { type: Array, required: true },
    canDecide: { type: Boolean, required: true },
    canResend: { type: Boolean, required: true },
    customerDefaults: { type: Object, default: null },
    options: { type: Object, required: true },
    serials: { type: Object, required: true },
});

const page = usePage();
const status = computed(() => page.props.flash?.status);
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
const pending = computed(() => props.customerRequests.find((c) => c.status === 'PENDING'));

const decision = useForm({ action: '', remarks: '' });
const decideCustomer = (action) => {
    decision.action = action;
    decision.post(`/customer-requests/${pending.value.id}/decide`, { preserveScroll: true });
};
const decideHold = (action) => {
    decision.action = action;
    decision.post(`/orders/${props.order.id}/hold`, { preserveScroll: true });
};

const resend = useForm({ customer: customerFields(props.customerDefaults ?? {}) });
const sendAgain = () => resend.post(`/orders/${props.order.id}/customer`, { forceFormData: true, preserveScroll: true });
const chip = {
    ORDERED: 'bg-brand text-brand-ink',
    QUEUED: 'bg-chip',
    CUSTOMER_PENDING: 'bg-warn-soft',
    CREDIT_HOLD: 'bg-warn-soft',
    REJECTED: 'bg-bad text-white',
};
</script>

<template>
    <Head :title="`PO ${order.poNumber}`" />
    <Link :href="`/opportunities/${order.opportunity.id}`" class="text-sm text-muted underline">‹ {{ order.opportunity.title }}</Link>
    <div class="mt-2 flex flex-wrap items-center gap-3">
        <h1 class="text-2xl font-semibold">Customer PO {{ order.poNumber }}</h1>
        <span class="rounded-full px-2 py-0.5 text-sm" :class="chip[order.status]">{{ order.statusLabel }}</span>
    </div>
    <p class="mt-1 text-muted">{{ order.account }}</p>
    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <div class="mt-6 grid max-w-5xl gap-6 lg:grid-cols-[1fr_22rem]">
        <div class="min-w-0 space-y-6">
            <section class="rounded-xl border border-line bg-card p-4 text-sm">
                <dl class="grid gap-3 sm:grid-cols-2">
                    <div><dt class="text-muted">PO value before GST</dt><dd class="font-medium">{{ money(order.poValue) }}</dd></div>
                    <div><dt class="text-muted">Proforma Invoice</dt><dd class="font-medium">{{ order.proforma }} · {{ money(order.piValue) }}</dd></div>
                    <div><dt class="text-muted">PO date</dt><dd>{{ order.poDate }}</dd></div>
                    <div><dt class="text-muted">Delivery date</dt><dd>{{ order.deliverBy }}</dd></div>
                    <div><dt class="text-muted">Sales order</dt><dd class="font-medium">{{ order.orderNumber ?? (order.status === 'QUEUED' ? 'Not yet posted' : '—') }}</dd></div>
                    <div><dt class="text-muted">Recorded</dt><dd>{{ order.by }} · {{ order.at }}</dd></div>
                    <div class="sm:col-span-2">
                        <dt class="text-muted">PO file</dt>
                        <dd><a :href="`/orders/${order.id}/po-file`" class="break-all text-brand underline">{{ order.fileName }}</a></dd>
                    </div>
                </dl>
                <p v-if="order.postingError" class="mt-3 rounded-lg bg-warn-soft px-3 py-2" role="alert">SAP refused the sales order: {{ order.postingError }} See "Not yet posted".</p>
                <p v-if="order.remarks" class="mt-3 rounded-lg bg-chip px-3 py-2">Finance: {{ order.remarks }} <span class="text-muted">· {{ order.decidedBy }} · {{ order.decidedAt }}</span></p>
            </section>

            <SerialsPanel :panel="serials" :default-location="order.account" />

            <section v-if="order.overdue.length" class="rounded-xl border border-line bg-card">
                <h2 class="border-b border-line px-4 py-3 font-semibold">Invoices overdue more than {{ order.overdueDays }} days</h2>
                <ul class="divide-y divide-line text-sm">
                    <li v-for="i in order.overdue" :key="i.docNum" class="flex justify-between gap-2 px-4 py-2">
                        <span>Invoice {{ i.docNum }} · {{ i.days }} days</span><span class="font-medium">{{ money(i.balance) }}</span>
                    </li>
                </ul>
                <form v-if="canDecide && order.status === 'CREDIT_HOLD'" class="space-y-3 border-t border-line p-4" @submit.prevent>
                    <Field id="hold-remarks" label="Remarks" :error="decision.errors.remarks" required>
                        <textarea id="hold-remarks" v-model="decision.remarks" rows="2" maxlength="500" :class="input" />
                    </Field>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="decision.processing" @click="decideHold('release')">Release the hold</button>
                        <button type="button" class="rounded-lg border border-line px-4 py-2 disabled:opacity-60" :disabled="decision.processing" @click="decideHold('reject')">Reject the order</button>
                    </div>
                </form>
            </section>

            <section v-if="canResend" class="rounded-xl border border-line bg-card p-4">
                <h2 class="font-semibold">Send the customer details again</h2>
                <p class="mb-4 text-sm text-muted">Finance rejected the last details. Correct them and send them again.</p>
                <form novalidate @submit.prevent="sendAgain">
                    <CustomerDetails :form="resend" :options="options" />
                    <p v-if="resend.errors.customer" class="mt-3 text-sm text-bad">{{ resend.errors.customer }}</p>
                    <button type="submit" class="mt-4 rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="resend.processing">Send to Finance</button>
                </form>
            </section>
        </div>

        <aside class="min-w-0 space-y-4">
            <section v-for="c in customerRequests" :key="c.id" class="rounded-xl border border-line bg-card p-4 text-sm">
                <div class="flex items-center justify-between gap-2">
                    <h2 class="font-semibold">Customer details</h2>
                    <span class="rounded-full px-2 py-0.5" :class="c.status === 'PENDING' ? 'bg-warn-soft' : 'bg-chip'">{{ c.statusLabel }}</span>
                </div>
                <dl class="mt-3 space-y-2">
                    <div><dt class="text-muted">GSTIN</dt><dd class="break-all">{{ c.gstin }}</dd></div>
                    <div><dt class="text-muted">PAN</dt><dd>{{ c.pan }}</dd></div>
                    <div><dt class="text-muted">Payment terms</dt><dd>{{ c.payTerms }}</dd></div>
                    <div><dt class="text-muted">Billing</dt><dd>{{ c.bill }}</dd></div>
                    <div><dt class="text-muted">Shipping</dt><dd>{{ c.ship }}</dd></div>
                    <div>
                        <dt class="text-muted">Documents</dt>
                        <dd class="flex flex-col">
                            <a v-if="c.gstFile" :href="`/customer-requests/${c.id}/gst-file`" class="break-all text-brand underline">GST: {{ c.gstFile }}</a>
                            <a :href="`/customer-requests/${c.id}/pan-file`" class="break-all text-brand underline">PAN: {{ c.panFile }}</a>
                        </dd>
                    </div>
                    <div><dt class="text-muted">Sent</dt><dd>{{ c.by }} · {{ c.at }}</dd></div>
                    <div v-if="c.remarks"><dt class="text-muted">Finance</dt><dd>{{ c.remarks }} · {{ c.decidedBy }}</dd></div>
                    <div v-if="c.status === 'APPROVED'"><dt class="text-muted">In SAP</dt><dd>{{ c.posted ? 'Customer created' : 'Not yet posted' }}</dd></div>
                </dl>
                <form v-if="canDecide && c.status === 'PENDING'" class="mt-4 space-y-3 border-t border-line pt-4" @submit.prevent>
                    <Field id="customer-remarks" label="Remarks" :error="decision.errors.remarks" hint="Needed to reject">
                        <textarea id="customer-remarks" v-model="decision.remarks" rows="2" maxlength="500" :class="input" />
                    </Field>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="decision.processing" @click="decideCustomer('approve')">Approve</button>
                        <button type="button" class="rounded-lg border border-line px-4 py-2 disabled:opacity-60" :disabled="decision.processing" @click="decideCustomer('reject')">Reject</button>
                    </div>
                </form>
            </section>
        </aside>
    </div>
</template>

<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import CustomerDetails from '../../Components/CustomerDetails.vue';
import Field from '../../Components/Field.vue';
import { customerFields } from '../../customerForm.js';
import { localDate } from '../../dates.js';
import { money } from '../../money.js';

const props = defineProps({
    opportunity: { type: Object, required: true },
    existing: { type: Number, default: null },
    proformas: { type: Array, required: true },
    tolerance: { type: Number, required: true },
    needsCustomer: { type: Boolean, required: true },
    customerPending: { type: Boolean, required: true },
    sapError: { type: String, default: null },
    customerDefaults: { type: Object, required: true },
    options: { type: Object, required: true },
});

const form = useForm({
    quote_version_id: props.proformas[0]?.id ?? null,
    po_number: '',
    po_date: localDate(),
    po_value: '',
    deliver_by: '',
    po_file: null,
    customer: customerFields(props.customerDefaults),
});
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
const pi = computed(() => props.proformas.find((p) => p.id === form.quote_version_id));
const diff = computed(() => {
    const v = parseFloat(form.po_value);
    if (!pi.value || !v) return null;
    return ((v - pi.value.value) / pi.value.value) * 100;
});
const submit = () =>
    form
        .transform((d) => {
            const out = { ...d };
            if (!props.needsCustomer) delete out.customer;
            return out;
        })
        .post(`/opportunities/${props.opportunity.id}/orders`, { forceFormData: true });
</script>

<template>
    <Head title="Record customer PO" />
    <Link :href="`/opportunities/${opportunity.id}`" class="text-sm text-muted underline">‹ {{ opportunity.title }}</Link>
    <h1 class="mt-2 text-2xl font-semibold">Record customer PO</h1>
    <p class="mt-1 text-muted">{{ opportunity.account }}</p>

    <p v-if="existing" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">
        This opportunity has a customer PO already. <Link :href="`/orders/${existing}`" class="underline">Open it</Link>
    </p>
    <p v-if="sapError" class="mt-4 rounded-lg bg-warn-soft px-3 py-2 text-sm" role="alert">{{ sapError }}</p>

    <form v-if="!existing" class="mt-6 max-w-3xl space-y-6" novalidate @submit.prevent="submit">
        <section class="space-y-4 rounded-xl border border-line bg-card p-4">
            <Field id="quote_version_id" label="Proforma Invoice" :error="form.errors.quote_version_id" required>
                <select id="quote_version_id" v-model="form.quote_version_id" :class="input">
                    <option v-for="p in proformas" :key="p.id" :value="p.id">{{ p.label }} · {{ money(p.value) }}{{ p.posted ? '' : ' · not yet posted' }}</option>
                </select>
            </Field>
            <div class="grid gap-4 sm:grid-cols-2">
                <Field id="po_number" label="Customer PO number" :error="form.errors.po_number" required>
                    <input id="po_number" v-model="form.po_number" maxlength="60" :class="input" />
                </Field>
                <Field id="po_date" label="PO date" :error="form.errors.po_date" required>
                    <input id="po_date" v-model="form.po_date" type="date" :max="localDate()" :class="input" />
                </Field>
                <Field
                    id="po_value"
                    label="PO value before GST (₹)"
                    :error="form.errors.po_value"
                    required
                    :hint="pi ? `Proforma Invoice: ${money(pi.value)}. At most ${tolerance}% apart.` : null"
                >
                    <input id="po_value" v-model="form.po_value" type="number" min="0" step="0.01" :class="input" />
                </Field>
                <Field id="deliver_by" label="Delivery date" :error="form.errors.deliver_by" required>
                    <input id="deliver_by" v-model="form.deliver_by" type="date" :min="localDate()" :class="input" />
                </Field>
            </div>
            <p v-if="diff !== null && Math.abs(diff) > tolerance" class="text-sm text-bad" role="status">
                The PO is {{ Math.abs(diff).toFixed(1) }}% {{ diff > 0 ? 'above' : 'below' }} the Proforma Invoice.
            </p>
            <Field id="po_file" label="Customer PO file" :error="form.errors.po_file" required hint="PDF or photo, up to 10 MB">
                <input id="po_file" type="file" accept=".pdf,.jpg,.jpeg,.png" class="w-full text-sm" @change="form.po_file = $event.target.files[0] ?? null" />
            </Field>
        </section>

        <section v-if="needsCustomer" class="rounded-xl border border-line bg-card p-4">
            <h2 class="font-semibold">Customer details for Finance</h2>
            <p class="mb-4 text-sm text-muted">{{ opportunity.account }} is not a customer in SAP yet. Finance approves these details before the order goes ahead.</p>
            <p v-if="form.errors.customer" class="mb-3 text-sm text-bad">{{ form.errors.customer }}</p>
            <CustomerDetails :form="form" :options="options" />
        </section>
        <p v-else-if="customerPending" class="rounded-lg bg-chip px-3 py-2 text-sm">Finance is reviewing this customer's details. The order goes ahead once they approve.</p>

        <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="form.processing || !!sapError">Record PO</button>
    </form>
</template>

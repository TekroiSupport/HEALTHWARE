<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import Field from '../../Components/Field.vue';
import ItemSearch from '../../Components/ItemSearch.vue';
import { localDate } from '../../dates.js';
import { money } from '../../money.js';

const props = defineProps({
    order: { type: Object, default: null },
    opportunity: { type: Object, default: null },
    dealers: { type: Array, required: true },
    seesMsp: { type: Boolean, required: true },
    ownPrices: { type: Boolean, default: false },
});

const form = useForm({
    dealer_card_code: props.order?.dealer ?? (props.dealers.length === 1 ? props.dealers[0].code : ''),
    opportunity_id: props.opportunity?.id ?? null,
    po_number: props.order?.poNumber ?? '',
    po_date: props.order?.poDate ?? localDate(),
    deliver_by: props.order?.deliverBy ?? '',
    po_file: null,
    lines: (props.order?.lines ?? []).map((l) => ({ ...l, item_code: l.itemCode, unit_price: l.price, end_user_price: l.endUserPrice ?? '' })),
});
const input = 'w-full rounded-lg border border-line bg-card px-2 py-1.5';
const total = computed(() => form.lines.reduce((t, l) => t + (parseFloat(l.quantity) || 0) * (parseFloat(l.unit_price) || 0), 0));
const lineError = (i, f) => form.errors[`lines.${i}.${f}`];
function add(item) {
    if (form.lines.some((l) => l.item_code === item.itemCode)) return;
    form.lines.push({ ...item, item_code: item.itemCode, quantity: 1, unit_price: props.ownPrices ? (item.dealerPrice ?? '') : '', end_user_price: '' });
}
function submit() {
    const url = props.order ? `/dealer-orders/${props.order.id}` : '/dealer-orders';
    form.transform((d) => ({
        ...(props.order ? {} : { dealer_card_code: d.dealer_card_code, opportunity_id: d.opportunity_id }),
        po_number: d.po_number,
        po_date: d.po_date,
        deliver_by: d.deliver_by,
        po_file: d.po_file,
        lines: d.lines.map((l) => ({ item_code: l.item_code, quantity: l.quantity, unit_price: l.unit_price, end_user_price: l.end_user_price === '' ? null : l.end_user_price })),
    })).post(url, { forceFormData: true });
}
</script>

<template>
    <Head :title="order ? `Correct ${order.ref}` : 'New dealer order'" />
    <Link :href="opportunity ? `/opportunities/${opportunity.id}` : '/dealer-orders'" class="text-sm text-muted underline">‹ {{ opportunity?.title ?? 'Dealer orders' }}</Link>
    <h1 class="mt-2 text-2xl font-semibold">{{ order ? `Correct ${order.ref}` : 'New dealer order' }}</h1>
    <p v-if="order?.remarks" class="mt-3 max-w-3xl rounded-lg bg-warn-soft px-3 py-2 text-sm" role="status">Returned: {{ order.remarks }}</p>

    <form class="mt-6 max-w-5xl space-y-6" novalidate @submit.prevent="submit">
        <section class="grid gap-4 rounded-xl border border-line bg-card p-4 sm:grid-cols-2">
            <Field v-if="!order && !ownPrices" id="dealer_card_code" label="Dealer" :error="form.errors.dealer_card_code" required class="sm:col-span-2">
                <select id="dealer_card_code" v-model="form.dealer_card_code" :class="input">
                    <option value="" disabled>Choose…</option>
                    <option v-for="d in dealers" :key="d.code" :value="d.code">{{ d.label }}</option>
                </select>
            </Field>
            <p v-else-if="order" class="sm:col-span-2"><span class="text-muted">Dealer:</span> {{ order.dealerName }}</p>
            <p v-if="!order && !ownPrices && !dealers.length" class="text-sm text-bad sm:col-span-2">No dealers yet: the list comes from SAP with the hourly customer sync.</p>
            <Field id="po_number" label="Dealer PO number" :error="form.errors.po_number" required>
                <input id="po_number" v-model="form.po_number" maxlength="60" :class="input" />
            </Field>
            <Field id="po_date" label="PO date" :error="form.errors.po_date" required>
                <input id="po_date" v-model="form.po_date" type="date" :max="localDate()" :class="input" />
            </Field>
            <Field id="deliver_by" label="Delivery date" :error="form.errors.deliver_by" required>
                <input id="deliver_by" v-model="form.deliver_by" type="date" :min="localDate()" :class="input" />
            </Field>
            <Field id="po_file" label="Dealer PO file" :error="form.errors.po_file" :required="!order" :hint="order ? `Leave empty to keep ${order.fileName}` : 'PDF or photo, up to 10 MB'">
                <input id="po_file" type="file" accept=".pdf,.jpg,.jpeg,.png" class="w-full text-sm" @change="form.po_file = $event.target.files[0] ?? null" />
            </Field>
        </section>

        <section class="rounded-xl border border-line bg-card">
            <h2 class="border-b border-line px-4 py-3 font-semibold">Items</h2>
            <p v-if="form.errors.lines" class="px-4 pt-3 text-sm text-bad">{{ form.errors.lines }}</p>
            <div class="divide-y divide-line">
                <div v-for="(l, i) in form.lines" :key="l.item_code" class="grid gap-3 px-4 py-3 sm:grid-cols-[1fr_6rem_9rem_9rem_auto] sm:items-start">
                    <div class="min-w-0 text-sm">
                        <p class="font-medium">{{ l.name }}</p>
                        <p class="text-muted">{{ l.partNumber ?? l.itemCode }} · MRP {{ money(l.mrp) }}<span v-if="seesMsp && l.msp"> · MSP {{ money(l.msp) }}</span></p>
                        <p v-if="lineError(i, 'item_code')" class="text-bad">{{ lineError(i, 'item_code') }}</p>
                    </div>
                    <div>
                        <label :for="`q-${i}`" class="text-xs text-muted">Quantity</label>
                        <input :id="`q-${i}`" v-model="l.quantity" type="number" min="1" step="1" :class="input" />
                        <p v-if="lineError(i, 'quantity')" class="text-sm text-bad">{{ lineError(i, 'quantity') }}</p>
                    </div>
                    <div>
                        <label :for="`p-${i}`" class="text-xs text-muted">{{ ownPrices ? 'Your price (₹)' : 'Dealer price (₹)' }}</label>
                        <input v-if="!ownPrices" :id="`p-${i}`" v-model="l.unit_price" type="number" min="0" step="0.01" :class="input" />
                        <p v-else :id="`p-${i}`" class="py-1.5 font-medium">{{ l.unit_price === '' || l.unit_price === null ? 'Not set: ask Healthware' : money(l.unit_price) }}</p>
                        <p v-if="seesMsp && l.msp && parseFloat(l.unit_price) < l.msp" class="text-xs text-bad">Below MSP: the NSM approves</p>
                        <p v-if="lineError(i, 'unit_price')" class="text-sm text-bad">{{ lineError(i, 'unit_price') }}</p>
                    </div>
                    <div>
                        <label :for="`e-${i}`" class="text-xs text-muted">End-user price (₹)</label>
                        <input :id="`e-${i}`" v-model="l.end_user_price" type="number" min="0" step="0.01" :class="input" />
                    </div>
                    <button type="button" class="self-center text-sm text-muted underline" @click="form.lines.splice(i, 1)">Remove</button>
                </div>
                <p v-if="!form.lines.length" class="px-4 py-3 text-muted">No items yet.</p>
            </div>
            <div class="flex flex-wrap items-start justify-between gap-4 border-t border-line p-4">
                <ItemSearch url="/dealer-orders/items" @pick="add" />
                <p class="font-semibold">Total before GST {{ money(total) }}</p>
            </div>
        </section>

        <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="form.processing">{{ order ? 'Send again for approval' : 'Send for approval' }}</button>
    </form>
</template>

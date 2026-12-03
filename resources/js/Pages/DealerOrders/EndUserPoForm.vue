<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import Field from '../../Components/Field.vue';
import ItemSearch from '../../Components/ItemSearch.vue';
import { localDate } from '../../dates.js';
import { money } from '../../money.js';

const props = defineProps({
    opportunity: { type: Object, default: null },
    dealers: { type: Array, required: true },
});
const form = useForm({
    dealer_card_code: props.dealers.length === 1 ? props.dealers[0].code : '',
    opportunity_id: props.opportunity?.id ?? null,
    end_user: props.opportunity?.contact ?? '',
    organisation: props.opportunity?.organisation ?? '',
    address: props.opportunity?.address ?? '',
    po_number: '',
    po_date: localDate(),
    po_file: null,
    lines: [],
});
const input = 'w-full rounded-lg border border-line bg-card px-2 py-1.5';
const lineError = (i, f) => form.errors[`lines.${i}.${f}`];
function add(item) {
    if (form.lines.some((l) => l.item_code === item.itemCode)) return;
    form.lines.push({ ...item, item_code: item.itemCode, quantity: 1, unit_price: '' });
}
const submit = () =>
    form.transform((d) => ({ ...d, lines: d.lines.map((l) => ({ item_code: l.item_code, quantity: l.quantity, unit_price: l.unit_price })) })).post('/end-user-pos', { forceFormData: true });
</script>

<template>
    <Head title="New end-user PO" />
    <Link :href="opportunity ? `/opportunities/${opportunity.id}` : '/dealer-orders'" class="text-sm text-muted underline">‹ {{ opportunity?.title ?? 'Dealer orders' }}</Link>
    <h1 class="mt-2 text-2xl font-semibold">New end-user PO</h1>
    <p class="mt-1 text-muted">The end user's PO to the dealer. Link it to dealer orders once recorded.</p>

    <form class="mt-6 max-w-4xl space-y-6" novalidate @submit.prevent="submit">
        <section class="grid gap-4 rounded-xl border border-line bg-card p-4 sm:grid-cols-2">
            <Field v-if="dealers.length !== 1" id="dealer_card_code" label="Dealer" :error="form.errors.dealer_card_code" required class="sm:col-span-2">
                <select id="dealer_card_code" v-model="form.dealer_card_code" :class="input">
                    <option value="" disabled>Choose…</option>
                    <option v-for="d in dealers" :key="d.code" :value="d.code">{{ d.label }}</option>
                </select>
            </Field>
            <Field id="end_user" label="End user" :error="form.errors.end_user" required hint="Dr. / Mr. …">
                <input id="end_user" v-model="form.end_user" maxlength="120" :class="input" />
            </Field>
            <Field id="organisation" label="Organisation" :error="form.errors.organisation" required>
                <input id="organisation" v-model="form.organisation" maxlength="150" :class="input" />
            </Field>
            <Field id="address" label="Address" :error="form.errors.address" class="sm:col-span-2">
                <input id="address" v-model="form.address" maxlength="250" :class="input" />
            </Field>
            <Field id="po_number" label="End-user PO number" :error="form.errors.po_number" required>
                <input id="po_number" v-model="form.po_number" maxlength="60" :class="input" />
            </Field>
            <Field id="po_date" label="PO date" :error="form.errors.po_date" required>
                <input id="po_date" v-model="form.po_date" type="date" :max="localDate()" :class="input" />
            </Field>
            <Field id="po_file" label="End-user PO file" :error="form.errors.po_file" required hint="PDF or photo, up to 10 MB" class="sm:col-span-2">
                <input id="po_file" type="file" accept=".pdf,.jpg,.jpeg,.png" class="w-full text-sm" @change="form.po_file = $event.target.files[0] ?? null" />
            </Field>
        </section>

        <section class="rounded-xl border border-line bg-card">
            <h2 class="border-b border-line px-4 py-3 font-semibold">Items</h2>
            <p v-if="form.errors.lines" class="px-4 pt-3 text-sm text-bad">{{ form.errors.lines }}</p>
            <div class="divide-y divide-line">
                <div v-for="(l, i) in form.lines" :key="l.item_code" class="grid gap-3 px-4 py-3 sm:grid-cols-[1fr_6rem_10rem_auto] sm:items-start">
                    <div class="min-w-0 text-sm">
                        <p class="font-medium">{{ l.name }}</p>
                        <p class="text-muted">{{ l.partNumber ?? l.itemCode }} · MRP {{ money(l.mrp) }}</p>
                        <p v-if="lineError(i, 'item_code')" class="text-bad">{{ lineError(i, 'item_code') }}</p>
                    </div>
                    <div>
                        <label :for="`q-${i}`" class="text-xs text-muted">Quantity</label>
                        <input :id="`q-${i}`" v-model="l.quantity" type="number" min="1" step="1" :class="input" />
                        <p v-if="lineError(i, 'quantity')" class="text-sm text-bad">{{ lineError(i, 'quantity') }}</p>
                    </div>
                    <div>
                        <label :for="`p-${i}`" class="text-xs text-muted">End-user price (₹)</label>
                        <input :id="`p-${i}`" v-model="l.unit_price" type="number" min="0" step="0.01" :class="input" />
                        <p v-if="lineError(i, 'unit_price')" class="text-sm text-bad">{{ lineError(i, 'unit_price') }}</p>
                    </div>
                    <button type="button" class="self-center text-sm text-muted underline" @click="form.lines.splice(i, 1)">Remove</button>
                </div>
                <p v-if="!form.lines.length" class="px-4 py-3 text-muted">No items yet.</p>
            </div>
            <div class="border-t border-line p-4"><ItemSearch url="/dealer-orders/items" @pick="add" /></div>
        </section>
        <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="form.processing">Record end-user PO</button>
    </form>
</template>

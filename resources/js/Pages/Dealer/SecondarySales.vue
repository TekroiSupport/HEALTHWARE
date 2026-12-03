<script setup>
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import Field from '../../Components/Field.vue';
import ItemSearch from '../../Components/ItemSearch.vue';
import { localDate } from '../../dates.js';
import { money } from '../../money.js';

const props = defineProps({
    sales: { type: Array, required: true },
    isDealer: { type: Boolean, required: true },
});
const page = usePage();
const status = computed(() => page.props.flash?.status);
const form = useForm({ hospital: '', city: '', item_code: '', quantity: 1, value: '', sold_on: localDate(), serial: '' });
const picked = reactive({ name: '' });
const pick = (it) => {
    form.item_code = it.itemCode;
    picked.name = `${it.name} · ${it.partNumber ?? it.itemCode}`;
};
const submit = () => form.post('/secondary-sales', { preserveScroll: true, onSuccess: () => { form.reset(); picked.name = ''; } });
const decision = useForm({ action: '', remarks: '' });
const decide = (s, action) => {
    decision.action = action;
    decision.post(`/secondary-sales/${s.id}/decide`, { preserveScroll: true, onSuccess: () => decision.reset() });
};
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
</script>

<template>
    <Head title="Secondary sales" />
    <h1 class="text-2xl font-semibold">Secondary sales</h1>
    <p class="mt-1 text-muted">{{ isDealer ? 'What you sold to hospitals. Healthware verifies each entry.' : 'What dealers report selling to hospitals. Verify or reject each.' }}</p>
    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <div class="mt-6 grid gap-6" :class="isDealer ? 'lg:grid-cols-[1fr_24rem]' : ''">
        <section class="min-w-0 rounded-xl border border-line bg-card">
            <p v-if="!sales.length" class="p-4 text-muted">No secondary sales yet.</p>
            <ul v-else class="divide-y divide-line text-sm">
                <li v-for="s in sales" :key="s.id" class="space-y-2 px-4 py-3">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div class="min-w-0">
                            <p class="font-medium">{{ s.ref }} · {{ s.hospital }}, {{ s.city }}</p>
                            <p class="text-muted">{{ s.quantity }} × {{ s.item }}<span v-if="s.serial"> · serial {{ s.serial }}</span> · {{ s.soldOn }}<span v-if="!isDealer"> · {{ s.dealer }}</span></p>
                            <p v-if="s.remarks" class="text-muted">Healthware: {{ s.remarks }}</p>
                        </div>
                        <div class="ml-auto text-right"><p class="font-medium">{{ money(s.value) }}</p><p :class="s.status === 'REJECTED' ? 'text-bad' : 'text-muted'">{{ s.statusLabel }}</p></div>
                    </div>
                    <div v-if="s.canDecide" class="flex flex-wrap items-end gap-2">
                        <label class="grid min-w-0 flex-1 gap-1"><span class="text-xs text-muted">Remarks (needed to reject)</span><input v-model="decision.remarks" maxlength="500" :class="input" /></label>
                        <button type="button" class="rounded-lg bg-brand px-3 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="decision.processing" @click="decide(s, 'verify')">Verify</button>
                        <button type="button" class="rounded-lg border border-line px-3 py-2 disabled:opacity-60" :disabled="decision.processing" @click="decide(s, 'reject')">Reject</button>
                    </div>
                </li>
            </ul>
            <p v-if="decision.errors.remarks" class="px-4 pb-3 text-sm text-bad">{{ decision.errors.remarks }}</p>
        </section>

        <form v-if="isDealer" class="min-w-0 space-y-3 rounded-xl border border-line bg-card p-4" novalidate @submit.prevent="submit">
            <h2 class="font-semibold">Report a sale</h2>
            <Field id="hospital" label="Hospital" :error="form.errors.hospital" required><input id="hospital" v-model="form.hospital" maxlength="150" :class="input" /></Field>
            <Field id="city" label="City" :error="form.errors.city" required><input id="city" v-model="form.city" maxlength="80" :class="input" /></Field>
            <div>
                <ItemSearch url="/dealer-orders/items" label="Item" @pick="pick" />
                <p v-if="picked.name" class="mt-1 text-sm font-medium">{{ picked.name }}</p>
                <p v-if="form.errors.item_code" class="mt-1 text-sm text-bad">{{ form.errors.item_code }}</p>
            </div>
            <Field id="serial" label="Serial" :error="form.errors.serial" hint="Needed for serial-tracked items"><input id="serial" v-model="form.serial" maxlength="36" :class="input" /></Field>
            <div class="grid grid-cols-2 gap-3">
                <Field id="quantity" label="Quantity" :error="form.errors.quantity" required><input id="quantity" v-model="form.quantity" type="number" min="1" step="1" :class="input" /></Field>
                <Field id="sold_on" label="Sold on" :error="form.errors.sold_on" required><input id="sold_on" v-model="form.sold_on" type="date" :max="localDate()" :class="input" /></Field>
            </div>
            <Field id="value" label="Value before GST (₹)" :error="form.errors.value" required><input id="value" v-model="form.value" type="number" min="0" step="0.01" :class="input" /></Field>
            <button type="submit" class="w-full rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="form.processing">Send for verification</button>
        </form>
    </div>
</template>

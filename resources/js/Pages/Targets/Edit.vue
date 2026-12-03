<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import Field from '../../Components/Field.vue';
import { money } from '../../money.js';

const props = defineProps({
    exec: { type: Object, required: true },
    month: { type: String, required: true },
    monthLabel: { type: String, required: true },
    value: { type: Number, required: true },
    principals: { type: Array, required: true },
    locked: { type: Boolean, required: true },
    history: { type: Array, required: true },
});
const form = useForm({ value: props.value, principals: props.principals.map((p) => ({ ...p })), copy_to_year_end: false });
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
const submit = () => form.put(`/targets/${props.exec.id}/${props.month}`);
</script>

<template>
    <Head :title="`Targets · ${exec.name}`" />
    <Link :href="`/targets?period=${month}`" class="text-sm text-muted underline">‹ Targets</Link>
    <h1 class="mt-2 text-2xl font-semibold">{{ exec.name }} · {{ monthLabel }}</h1>
    <p v-if="locked" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">Finance has locked this month: its targets cannot change.</p>

    <form class="mt-6 max-w-3xl space-y-6" novalidate @submit.prevent="submit">
        <section class="rounded-xl border border-line bg-card p-4">
            <Field id="value" label="Target value for the month (₹)" :error="form.errors.value || form.errors.month" required hint="Billed, net of GST">
                <input id="value" v-model="form.value" type="number" min="0" step="1000" :class="input" :disabled="locked" />
            </Field>
        </section>

        <section class="rounded-xl border border-line bg-card">
            <h2 class="border-b border-line px-4 py-3 font-semibold">By principal</h2>
            <div class="divide-y divide-line">
                <div v-for="(p, i) in form.principals" :key="p.principal_id" class="grid gap-3 px-4 py-3 sm:grid-cols-[1fr_12rem_8rem] sm:items-center">
                    <span class="font-medium">{{ p.name }}</span>
                    <div>
                        <label :for="`pv-${i}`" class="text-xs text-muted">Value (₹)</label>
                        <input :id="`pv-${i}`" v-model="p.value" type="number" min="0" step="1000" :class="input" :disabled="locked" />
                    </div>
                    <div>
                        <label :for="`pq-${i}`" class="text-xs text-muted">Quantity</label>
                        <input :id="`pq-${i}`" v-model="p.quantity" type="number" min="0" step="1" :class="input" :disabled="locked" />
                    </div>
                </div>
            </div>
        </section>

        <label class="flex items-center gap-2 text-sm"><input v-model="form.copy_to_year_end" type="checkbox" :disabled="locked" /> Use the same targets for every month to March</label>
        <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="form.processing || locked">Save</button>
    </form>

    <section v-if="history.length" class="mt-6 max-w-3xl rounded-xl border border-line bg-card">
        <h2 class="border-b border-line px-4 py-3 font-semibold">Changes</h2>
        <ul class="divide-y divide-line text-sm">
            <li v-for="(h, i) in history" :key="i" class="px-4 py-2">{{ h.principal }}: {{ h.from === null ? 'set' : money(h.from) + ' →' }} {{ money(h.to) }} <span class="text-muted">· {{ h.by }} · {{ h.at }}</span></li>
        </ul>
    </section>
</template>

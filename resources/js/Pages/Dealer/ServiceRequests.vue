<script setup>
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import Field from '../../Components/Field.vue';
import ItemSearch from '../../Components/ItemSearch.vue';

const props = defineProps({
    requests: { type: Array, required: true },
    isDealer: { type: Boolean, required: true },
    units: { type: Array, default: () => [] },
    sapError: { type: String, default: null },
});
const page = usePage();
const status = computed(() => page.props.flash?.status);
const form = useForm({ card: props.units[0]?.card ?? null, item_code: null, hospital: '', issue: '' });
const picked = reactive({ name: '' });
const pick = (it) => {
    form.item_code = it.itemCode;
    form.card = null;
    picked.name = `${it.name} · ${it.partNumber ?? it.itemCode}`;
};
const submit = () => form.post('/service-requests');
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
const chip = { OPEN: 'bg-warn-soft', IN_PROGRESS: 'bg-chip', RESOLVED: 'bg-brand text-brand-ink', CLOSED: 'bg-chip' };
</script>

<template>
    <Head title="Service requests" />
    <h1 class="text-2xl font-semibold">Service requests</h1>
    <p class="mt-1 text-muted">{{ isDealer ? 'Raise a request on a unit; Healthware assigns someone and keeps you posted.' : 'Requests from dealers. Assign someone and move each to resolved.' }}</p>
    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <div class="mt-6 grid gap-6" :class="isDealer ? 'lg:grid-cols-[1fr_24rem]' : ''">
        <section class="min-w-0 rounded-xl border border-line bg-card">
            <p v-if="!requests.length" class="p-4 text-muted">No service requests yet.</p>
            <ul v-else class="divide-y divide-line text-sm">
                <li v-for="r in requests" :key="r.id" class="flex flex-wrap items-start justify-between gap-2 px-4 py-3">
                    <div class="min-w-0">
                        <Link :href="`/service-requests/${r.id}`" class="font-medium hover:text-brand">{{ r.ref }} · {{ r.hospital }}</Link>
                        <p class="text-muted">{{ r.item }}<span v-if="r.serial"> · serial {{ r.serial }}</span><span v-if="!isDealer"> · {{ r.dealer }}</span></p>
                        <p class="line-clamp-2 text-muted">{{ r.issue }}</p>
                    </div>
                    <div class="ml-auto text-right">
                        <span class="rounded-full px-2 py-0.5" :class="chip[r.status]">{{ r.statusLabel }}</span>
                        <p class="mt-1 text-muted">{{ r.engineer ?? 'Not assigned' }}</p>
                        <p v-if="r.overdue" class="text-bad">Response overdue</p>
                    </div>
                </li>
            </ul>
        </section>

        <form v-if="isDealer" class="min-w-0 space-y-3 rounded-xl border border-line bg-card p-4" novalidate @submit.prevent="submit">
            <h2 class="font-semibold">Raise a request</h2>
            <p v-if="sapError" class="rounded-lg bg-warn-soft px-3 py-2 text-sm" role="alert">{{ sapError }}</p>
            <Field v-if="units.length" id="card" label="Unit" :error="form.errors.card">
                <select id="card" v-model="form.card" :class="input" @change="picked.name = ''; form.item_code = null">
                    <option :value="null">Another item (no serial)</option>
                    <option v-for="u in units" :key="u.card" :value="u.card">{{ u.label }}</option>
                </select>
            </Field>
            <div v-if="!form.card">
                <ItemSearch url="/dealer-orders/items" label="Item" @pick="pick" />
                <p v-if="picked.name" class="mt-1 text-sm font-medium">{{ picked.name }}</p>
                <p v-if="!units.length && form.errors.card" class="mt-1 text-sm text-bad">{{ form.errors.card }}</p>
            </div>
            <Field id="hospital" label="Hospital" :error="form.errors.hospital" required><input id="hospital" v-model="form.hospital" maxlength="150" :class="input" /></Field>
            <Field id="issue" label="Issue" :error="form.errors.issue" required><textarea id="issue" v-model="form.issue" rows="3" maxlength="2000" :class="input" /></Field>
            <button type="submit" class="w-full rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="form.processing">Raise request</button>
        </form>
    </div>
</template>

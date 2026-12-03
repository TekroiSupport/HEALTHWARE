<script setup>
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import Field from '../../Components/Field.vue';

const props = defineProps({
    leads: { type: Array, required: true },
    options: { type: Object, required: true },
});
const page = usePage();
const status = computed(() => page.props.flash?.status);
const form = useForm({ contact_name: '', mobile: '', specialty: '', hospital_name: '', city: '', pin: '', product_interest: '', requirement: '' });
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
const submit = () =>
    form.transform((d) => ({ ...d, specialty: d.specialty || null, mobile: d.mobile || null, pin: d.pin || null })).post('/dealer/leads', { preserveScroll: true, onSuccess: () => form.reset() });
</script>

<template>
    <Head title="Leads to Healthware" />
    <h1 class="text-2xl font-semibold">Leads to Healthware</h1>
    <p class="mt-1 text-muted">Capital-equipment leads you pass on go to the Healthware team for the hospital's area.</p>
    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <div class="mt-6 grid gap-6 lg:grid-cols-[1fr_24rem]">
        <section class="min-w-0 rounded-xl border border-line bg-card">
            <p v-if="!leads.length" class="p-4 text-muted">No leads yet.</p>
            <ul v-else class="divide-y divide-line text-sm">
                <li v-for="l in leads" :key="l.id" class="flex flex-wrap items-start justify-between gap-2 px-4 py-3">
                    <div class="min-w-0">
                        <p class="font-medium">{{ l.name }} · {{ l.hospital }}</p>
                        <p class="text-muted">{{ l.city }} · {{ l.product }} · {{ l.at }}</p>
                    </div>
                    <div class="ml-auto text-right"><p>{{ l.status }}</p><p class="text-muted">{{ l.owner ?? 'Being assigned' }}</p></div>
                </li>
            </ul>
        </section>

        <form class="min-w-0 space-y-3 rounded-xl border border-line bg-card p-4" novalidate @submit.prevent="submit">
            <h2 class="font-semibold">Pass on a lead</h2>
            <Field id="contact_name" label="Doctor" :error="form.errors.contact_name" required><input id="contact_name" v-model="form.contact_name" maxlength="120" :class="input" /></Field>
            <Field id="mobile" label="Mobile" :error="form.errors.mobile"><input id="mobile" v-model="form.mobile" type="tel" inputmode="numeric" :class="input" /></Field>
            <Field id="specialty" label="Specialty" :error="form.errors.specialty">
                <select id="specialty" v-model="form.specialty" :class="input"><option value="">—</option><option v-for="o in options.specialties" :key="o.code" :value="o.code">{{ o.label }}</option></select>
            </Field>
            <Field id="hospital_name" label="Hospital" :error="form.errors.hospital_name" required><input id="hospital_name" v-model="form.hospital_name" maxlength="150" :class="input" /></Field>
            <div class="grid grid-cols-[1fr_7rem] gap-3">
                <Field id="city" label="City" :error="form.errors.city" required><input id="city" v-model="form.city" maxlength="80" :class="input" /></Field>
                <Field id="pin" label="PIN" :error="form.errors.pin"><input id="pin" v-model="form.pin" inputmode="numeric" maxlength="6" :class="input" /></Field>
            </div>
            <Field id="product_interest" label="Product interest" :error="form.errors.product_interest" required>
                <select id="product_interest" v-model="form.product_interest" :class="input"><option value="" disabled>Choose…</option><option v-for="o in options.products" :key="o.code" :value="o.code">{{ o.label }}</option></select>
            </Field>
            <Field id="requirement" label="Requirement" :error="form.errors.requirement"><textarea id="requirement" v-model="form.requirement" rows="2" maxlength="2000" :class="input" /></Field>
            <button type="submit" class="w-full rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="form.processing">Send to Healthware</button>
        </form>
    </div>
</template>

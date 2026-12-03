<script setup>
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import Field from '../../Components/Field.vue';
import { money } from '../../money.js';

const props = defineProps({
    opportunity: { type: Object, default: null },
    lead: { type: Object, default: null },
    defaults: { type: Object, required: true },
    options: { type: Object, required: true },
});

const page = usePage();
const d = props.defaults;
const form = useForm({
    lead_id: props.lead?.id ?? null,
    title: d.title ?? '',
    account_id: d.account_id ?? '',
    doctor_id: d.doctor_id ?? '',
    contact_name: d.contact_name ?? '',
    principal_id: d.principal_id ?? '',
    channel: d.channel ?? 'direct',
    pipeline: 'standard',
    robotic: { country: 'India', city_type: '', hotspot: null, leader_id: '' },
    expected_value: d.expected_value ?? '',
    expected_close_on: d.expected_close_on ?? '',
    source: '',
    remarks: d.remarks ?? '',
    lines: d.lines?.length ? d.lines.map((l) => ({ ...l, unit_value: l.unit_value ?? '' })) : [{ product: '', description: '', quantity: 1, unit_value: '' }],
});

const input = 'w-full rounded-lg border border-line bg-card px-3 py-2 disabled:bg-bg disabled:text-muted';
const account = computed(() => props.options.accounts.find((a) => a.id === Number(form.account_id)));
const linesTotal = computed(() => form.lines.reduce((t, l) => t + (Number(l.quantity) || 0) * (Number(l.unit_value) || 0), 0));
const lineError = (i, field) => form.errors[`lines.${i}.${field}`];

function addLine() {
    form.lines.push({ product: form.lines[form.lines.length - 1]?.product ?? '', description: '', quantity: 1, unit_value: '' });
}
function removeLine(i) {
    form.lines.splice(i, 1);
}
function useLinesTotal() {
    form.expected_value = Math.round(linesTotal.value);
}

function submit() {
    const send = form.transform((f) => ({
        ...f,
        doctor_id: f.doctor_id || null,
        contact_name: f.doctor_id ? null : f.contact_name || null,
        source: f.source || null,
        pipeline: props.opportunity ? undefined : f.pipeline,
        robotic: f.pipeline === 'robotic' && !props.opportunity ? f.robotic : undefined,
        lines: f.lines.map((l) => ({ ...l, unit_value: l.unit_value === '' ? null : l.unit_value })),
    }));
    if (props.opportunity) {
        send.put(`/opportunities/${props.opportunity.id}`);
    } else {
        send.post('/opportunities');
    }
}
</script>

<template>
    <Head :title="opportunity ? 'Edit opportunity' : lead ? 'Convert lead' : 'New opportunity'" />
    <Link :href="opportunity ? `/opportunities/${opportunity.id}` : lead ? `/leads/${lead.id}` : '/opportunities'" class="text-sm text-muted underline">‹ Back</Link>
    <h1 class="mt-2 text-2xl font-semibold">{{ opportunity ? 'Edit opportunity' : lead ? `Convert ${lead.name} to an opportunity` : 'New opportunity' }}</h1>
    <p class="mt-1 text-muted">
        {{ opportunity ? `Stage ${opportunity.stage}: everything stage A needs must stay filled in.` : 'It starts at stage A Prospect, so everything stage A needs is asked for here.' }}
    </p>

    <form class="mt-6 max-w-4xl space-y-6" novalidate @submit.prevent="submit">
        <p v-if="form.errors.stage" class="rounded-lg border border-bad bg-card p-3 text-sm text-bad" role="alert">{{ form.errors.stage }}</p>

        <section v-if="lead && !lead.hasAccount" class="rounded-xl border border-line bg-card p-4 text-sm">
            <p class="font-medium">{{ lead.hospital }} ({{ lead.city }}) is not an account yet.</p>
            <p class="mt-1 text-muted">
                An opportunity belongs to an account. Pick it below if it exists, or
                <Link :href="`/accounts/new?name=${encodeURIComponent(lead.hospital ?? '')}&city=${encodeURIComponent(lead.city)}&pin=${lead.pin ?? ''}`" class="text-brand underline">create the account</Link>
                first, then come back to this lead.
            </p>
        </section>

        <section class="grid gap-4 rounded-xl border border-line bg-card p-4 sm:grid-cols-2">
            <Field id="title" label="Title" :error="form.errors.title" required class="sm:col-span-2" hint="For example: Dornier Delta III Pro · ESWL replacement">
                <input id="title" v-model="form.title" :class="input" maxlength="150" />
            </Field>
            <Field id="account_id" label="Account" :error="form.errors.account_id" required>
                <select id="account_id" v-model="form.account_id" :class="input" :disabled="!!opportunity">
                    <option value="" disabled>Choose</option>
                    <option v-for="a in options.accounts" :key="a.id" :value="a.id">{{ a.label }}</option>
                </select>
            </Field>
            <Field id="principal_id" label="Principal" :error="form.errors.principal_id" required>
                <select id="principal_id" v-model="form.principal_id" :class="input">
                    <option value="" disabled>Choose</option>
                    <option v-for="p in options.principals" :key="p.id" :value="p.id">{{ p.name }}</option>
                </select>
            </Field>
            <Field id="doctor_id" label="Contact (doctor at the account)" :error="form.errors.doctor_id">
                <select id="doctor_id" v-model="form.doctor_id" :class="input" :disabled="!account">
                    <option value="">{{ account?.doctors.length ? 'Someone else' : 'No doctors on this account yet' }}</option>
                    <option v-for="doc in account?.doctors ?? []" :key="doc.id" :value="doc.id">{{ doc.name }}</option>
                </select>
            </Field>
            <Field v-if="!form.doctor_id" id="contact_name" label="Contact name" :error="form.errors.contact_name" required>
                <input id="contact_name" v-model="form.contact_name" :class="input" maxlength="120" />
            </Field>
            <Field v-if="!opportunity" id="pipeline" label="Pipeline" :error="form.errors.pipeline" required>
                <select id="pipeline" v-model="form.pipeline" :class="input">
                    <option value="standard">Standard · stages A to F</option>
                    <option value="robotic">Robotic system · stages C1 to C5</option>
                </select>
            </Field>
            <template v-if="!opportunity && form.pipeline === 'robotic'">
                <Field id="r-country" label="Country" :error="form.errors['robotic.country']" required>
                    <input id="r-country" v-model="form.robotic.country" maxlength="60" :class="input" />
                </Field>
                <Field id="r-city-type" label="City type" :error="form.errors['robotic.city_type']" required>
                    <select id="r-city-type" v-model="form.robotic.city_type" :class="input">
                        <option value="" disabled>Choose</option>
                        <option v-for="c in options.cityTypes" :key="c.code" :value="c.code">{{ c.label }}</option>
                    </select>
                </Field>
                <Field id="r-hotspot" label="Hotspot" :error="form.errors['robotic.hotspot']" required>
                    <select id="r-hotspot" v-model="form.robotic.hotspot" :class="input">
                        <option :value="null" disabled>Choose</option>
                        <option :value="true">Yes</option>
                        <option :value="false">No</option>
                    </select>
                </Field>
                <Field id="r-leader" label="Leader" :error="form.errors['robotic.leader_id']" required>
                    <select id="r-leader" v-model="form.robotic.leader_id" :class="input">
                        <option value="" disabled>Choose</option>
                        <option v-for="u in options.leaders" :key="u.id" :value="u.id">{{ u.name }}</option>
                    </select>
                </Field>
            </template>
            <Field id="channel" label="Channel" :error="form.errors.channel" required>
                <select id="channel" v-model="form.channel" :class="input">
                    <option value="direct">Direct to the hospital</option>
                    <option value="dealer">Through a dealer</option>
                </select>
            </Field>
            <Field v-if="!lead && !opportunity" id="source" label="Lead source" :error="form.errors.source" required>
                <select id="source" v-model="form.source" :class="input">
                    <option value="" disabled>Choose</option>
                    <option v-for="s in options.sources" :key="s.code" :value="s.code">{{ s.label }}</option>
                </select>
            </Field>
            <p v-else-if="lead" class="self-end text-sm text-muted">Lead source carried from the lead: {{ lead.source }}</p>
        </section>

        <section class="rounded-xl border border-line bg-card">
            <div class="flex items-center justify-between border-b border-line px-4 py-3">
                <h2 class="font-semibold">BOM lines <span class="text-bad" aria-hidden="true">*</span></h2>
                <button type="button" class="text-sm font-medium text-brand underline" @click="addLine">+ Add line</button>
            </div>
            <p v-if="form.errors.lines" class="px-4 pt-3 text-sm text-bad">{{ form.errors.lines }}</p>
            <div v-for="(l, i) in form.lines" :key="i" class="grid gap-3 border-b border-line p-4 last:border-0 sm:grid-cols-12">
                <Field :id="`product-${i}`" label="Product" :error="lineError(i, 'product')" required class="sm:col-span-3">
                    <select :id="`product-${i}`" v-model="l.product" :class="input">
                        <option value="" disabled>Choose</option>
                        <option v-for="p in options.products" :key="p.code" :value="p.code">{{ p.label }}</option>
                    </select>
                </Field>
                <Field :id="`description-${i}`" label="Item / description" :error="lineError(i, 'description')" required class="sm:col-span-4">
                    <input :id="`description-${i}`" v-model="l.description" :class="input" maxlength="200" />
                </Field>
                <Field :id="`quantity-${i}`" label="Qty" :error="lineError(i, 'quantity')" required class="sm:col-span-2">
                    <input :id="`quantity-${i}`" v-model="l.quantity" type="number" min="0" step="any" :class="input" />
                </Field>
                <Field :id="`unit-${i}`" label="Unit value ₹" :error="lineError(i, 'unit_value')" class="sm:col-span-2">
                    <input :id="`unit-${i}`" v-model="l.unit_value" type="number" min="0" step="any" :class="input" />
                </Field>
                <div class="flex items-end sm:col-span-1">
                    <button v-if="form.lines.length > 1" type="button" class="py-2 text-sm text-muted underline" :aria-label="`Remove line ${i + 1}`" @click="removeLine(i)">Remove</button>
                </div>
            </div>
            <p class="px-4 py-3 text-sm text-muted">Lines total {{ money(linesTotal) }}. SAP item codes and prices arrive with the SAP connection.</p>
        </section>

        <section class="grid gap-4 rounded-xl border border-line bg-card p-4 sm:grid-cols-2">
            <Field id="expected_value" label="Expected value ₹" :error="form.errors.expected_value" required>
                <input id="expected_value" v-model="form.expected_value" type="number" min="0" step="any" :class="input" />
                <button v-if="linesTotal > 0" type="button" class="mt-1 text-xs text-brand underline" @click="useLinesTotal">Use lines total ({{ money(linesTotal) }})</button>
            </Field>
            <Field id="expected_close_on" label="Expected close date" :error="form.errors.expected_close_on" required>
                <input id="expected_close_on" v-model="form.expected_close_on" type="date" :class="input" />
            </Field>
            <Field id="remarks" label="Remarks" :error="form.errors.remarks" class="sm:col-span-2">
                <textarea id="remarks" v-model="form.remarks" :class="input" rows="2" maxlength="2000" />
            </Field>
        </section>

        <div class="flex gap-3">
            <button type="submit" class="rounded-lg bg-brand px-5 py-2.5 font-semibold text-brand-ink disabled:opacity-60" :disabled="form.processing">
                {{ opportunity ? 'Save' : lead ? 'Convert' : 'Create opportunity' }}
            </button>
            <Link :href="opportunity ? `/opportunities/${opportunity.id}` : '/opportunities'" class="rounded-lg px-4 py-2.5 text-muted underline">Cancel</Link>
        </div>
    </form>
</template>

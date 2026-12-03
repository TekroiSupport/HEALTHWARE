<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import Field from '../../Components/Field.vue';

const props = defineProps({
    options: { type: Object, required: true },
    duplicates: { type: Array, default: () => [] },
    accountId: { type: Number, default: null }, // "+ Lead" from the Universe
});

const form = useForm({
    contact_name: '',
    mobile: '',
    email: '',
    who: 'clinician', // clinician | other
    specialty: '',
    contact_role: '',
    account_id: '',
    hospital_name: '',
    city: '',
    pin: '',
    cluster_id: '',
    product_interest: '',
    source: '',
    event_id: '',
    requirement: '',
    remarks: '',
    duplicate_reason: '',
});

const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
const account = computed(() => props.options.accounts.find((a) => a.id === Number(form.account_id)));
if (props.accountId) {
    form.account_id = props.accountId;
}

// an event suggests its own kind as the source (Conference, Workshop...), when that is a source
watch(() => form.event_id, (id) => {
    const ev = props.options.events.find((e) => e.id === Number(id));
    if (ev && props.options.sources.some((s) => s.code === ev.type)) {
        form.source = ev.type;
    }
});

// an existing hospital brings its city, PIN and cluster with it
watch(account, (a) => {
    if (a) {
        form.city = a.city;
        form.pin = a.pin ?? '';
        form.cluster_id = a.clusterId;
        form.hospital_name = '';
    }
}, { immediate: true });

function submit() {
    form
        .transform((d) => ({
            ...d,
            specialty: d.who === 'clinician' ? d.specialty || null : null,
            contact_role: d.who === 'other' ? d.contact_role || null : null,
            account_id: d.account_id || null,
            cluster_id: d.cluster_id || null,
        }))
        .post('/leads');
}

function chips(list, field) {
    return list.map((o) => ({ ...o, on: form[field] === o.code }));
}
</script>

<template>
    <Head title="New lead" />
    <Link href="/leads" class="text-sm text-muted underline">‹ Leads</Link>
    <h1 class="mt-2 text-2xl font-semibold">New lead</h1>
    <p class="mt-1 text-muted">Pickers over typing · duplicate check on save</p>

    <form class="mt-6 max-w-3xl space-y-6" novalidate @submit.prevent="submit">
        <section v-if="duplicates.length" class="rounded-xl border border-bad bg-card p-4" role="alert">
            <h2 class="font-semibold">Possible duplicate</h2>
            <ul class="mt-2 space-y-1 text-sm">
                <li v-for="(d, i) in duplicates" :key="i">
                    {{ d.kind === 'account' ? 'Same hospital as' : 'Same mobile or email as' }}
                    <a v-if="d.url" :href="d.url" class="font-medium text-brand underline">{{ d.name }}</a><span v-else class="font-medium">{{ d.name }}</span>
                    <span class="text-muted"> · {{ d.detail }}</span>
                </li>
            </ul>
            <Field id="duplicate_reason" label="Not the same? Say why, then save again" class="mt-3" required>
                <input id="duplicate_reason" v-model="form.duplicate_reason" :class="input" maxlength="250" />
            </Field>
        </section>

        <section class="grid gap-4 rounded-xl border border-line bg-card p-4 sm:grid-cols-2">
            <Field id="contact_name" label="Name" :error="form.errors.contact_name" required class="sm:col-span-2">
                <input id="contact_name" v-model="form.contact_name" :class="input" maxlength="120" autocomplete="name" />
            </Field>
            <Field id="mobile" label="Mobile" :error="form.errors.mobile" hint="Mobile or email required">
                <input id="mobile" v-model="form.mobile" :class="input" type="tel" maxlength="16" autocomplete="tel" />
            </Field>
            <Field id="email" label="Email" :error="form.errors.email">
                <input id="email" v-model="form.email" :class="input" type="email" maxlength="120" autocomplete="email" />
            </Field>
        </section>

        <section class="grid gap-4 rounded-xl border border-line bg-card p-4 sm:grid-cols-2">
            <Field id="account_id" label="Hospital" :error="form.errors.account_id" hint="Pick an existing account, or type a new hospital below." class="sm:col-span-2">
                <select id="account_id" v-model="form.account_id" :class="input">
                    <option value="">Not an account yet</option>
                    <option v-for="a in options.accounts" :key="a.id" :value="a.id">{{ a.label }}</option>
                </select>
            </Field>
            <Field v-if="!form.account_id" id="hospital_name" label="New hospital name" :error="form.errors.hospital_name" required class="sm:col-span-2">
                <input id="hospital_name" v-model="form.hospital_name" :class="input" maxlength="150" />
            </Field>
            <Field id="city" label="City" :error="form.errors.city" required>
                <input id="city" v-model="form.city" :class="input" maxlength="80" :disabled="!!form.account_id" />
            </Field>
            <Field id="pin" label="PIN code" :error="form.errors.pin" hint="Sets the Region and Cluster.">
                <input id="pin" v-model="form.pin" :class="input" inputmode="numeric" maxlength="7" :disabled="!!form.account_id" />
            </Field>
            <Field id="cluster_id" label="Region · Cluster" :error="form.errors.cluster_id" hint="Leave empty to take it from the PIN code." class="sm:col-span-2">
                <select id="cluster_id" v-model="form.cluster_id" :class="input" :disabled="!!form.account_id">
                    <option value="">From the PIN code</option>
                    <option v-for="c in options.clusters" :key="c.id" :value="c.id">{{ c.label }}</option>
                </select>
            </Field>
        </section>

        <section class="space-y-4 rounded-xl border border-line bg-card p-4">
            <fieldset>
                <legend class="text-sm font-medium">Who is it <span class="text-bad" aria-hidden="true">*</span></legend>
                <div class="mt-1 flex gap-4 text-sm">
                    <label class="flex items-center gap-2"><input v-model="form.who" type="radio" value="clinician" /> A clinician</label>
                    <label class="flex items-center gap-2"><input v-model="form.who" type="radio" value="other" /> Not a clinician</label>
                </div>
                <div class="mt-2 flex flex-wrap gap-2" role="group" :aria-label="form.who === 'clinician' ? 'Specialty' : 'Role'">
                    <button
                        v-for="o in form.who === 'clinician' ? chips(options.specialties, 'specialty') : chips(options.roles, 'contact_role')"
                        :key="o.code"
                        type="button"
                        class="rounded-full border px-3 py-1 text-sm"
                        :class="o.on ? 'border-brand bg-brand text-brand-ink' : 'border-line bg-card'"
                        :aria-pressed="o.on"
                        @click="form[form.who === 'clinician' ? 'specialty' : 'contact_role'] = o.code"
                    >
                        {{ o.label }}
                    </button>
                </div>
                <p v-if="form.errors.specialty || form.errors.contact_role" class="mt-1 text-sm text-bad">{{ form.errors.specialty || form.errors.contact_role }}</p>
            </fieldset>

            <fieldset>
                <legend class="text-sm font-medium">Product interest <span class="text-bad" aria-hidden="true">*</span></legend>
                <div class="mt-2 flex flex-wrap gap-2">
                    <button
                        v-for="o in chips(options.products, 'product_interest')"
                        :key="o.code"
                        type="button"
                        class="rounded-full border px-3 py-1 text-sm"
                        :class="o.on ? 'border-brand bg-brand text-brand-ink' : 'border-line bg-card'"
                        :aria-pressed="o.on"
                        @click="form.product_interest = o.code"
                    >
                        {{ o.label }}
                    </button>
                </div>
                <p v-if="form.errors.product_interest" class="mt-1 text-sm text-bad">{{ form.errors.product_interest }}</p>
            </fieldset>

            <fieldset>
                <legend class="text-sm font-medium">Lead source <span class="text-bad" aria-hidden="true">*</span></legend>
                <div class="mt-2 flex flex-wrap gap-2">
                    <button
                        v-for="o in chips(options.sources, 'source')"
                        :key="o.code"
                        type="button"
                        class="rounded-full border px-3 py-1 text-sm"
                        :class="o.on ? 'border-brand bg-brand text-brand-ink' : 'border-line bg-card'"
                        :aria-pressed="o.on"
                        @click="form.source = o.code"
                    >
                        {{ o.label }}
                    </button>
                </div>
                <p v-if="form.errors.source" class="mt-1 text-sm text-bad">{{ form.errors.source }}</p>
            </fieldset>

            <Field id="event_id" label="Event" :error="form.errors.event_id" hint="Met at an event? Choose it, so the event shows what it brought.">
                <select id="event_id" v-model="form.event_id" :class="input">
                    <option value="">None</option>
                    <option v-for="e in options.events" :key="e.id" :value="e.id">{{ e.label }}</option>
                </select>
            </Field>

            <Field id="requirement" label="Current requirement, if any" :error="form.errors.requirement">
                <textarea id="requirement" v-model="form.requirement" :class="input" rows="2" maxlength="2000" />
            </Field>
            <Field id="remarks" label="Remarks" :error="form.errors.remarks" :required="form.source === 'OTHER'">
                <textarea id="remarks" v-model="form.remarks" :class="input" rows="2" maxlength="2000" />
            </Field>
        </section>

        <div class="flex gap-3">
            <button type="submit" class="rounded-lg bg-brand px-5 py-2.5 font-semibold text-brand-ink disabled:opacity-60" :disabled="form.processing">
                {{ duplicates.length ? 'Save anyway' : 'Save lead' }}
            </button>
            <Link href="/leads" class="rounded-lg px-4 py-2.5 text-muted underline">Cancel</Link>
        </div>
    </form>
</template>

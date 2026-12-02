<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import Field from '../../Components/Field.vue';

const props = defineProps({
    account: { type: Object, default: null },
    prefill: { type: Object, default: () => ({}) },
    options: { type: Object, required: true },
    canChangeCluster: { type: Boolean, required: true },
    duplicates: { type: Array, default: () => [] },
});

const a = props.account ?? props.prefill ?? {};
const form = useForm({
    name: a.name ?? '',
    classification: a.classification ?? '',
    tag: a.tag ?? '',
    address: a.address ?? '',
    area: a.area ?? '',
    city: a.city ?? '',
    state: a.state ?? '',
    pin: a.pin ?? '',
    cluster_id: a.cluster_id ?? '',
    phone: a.phone ?? '',
    email: a.email ?? '',
    website: a.website ?? '',
    gstin: a.gstin ?? '',
    beds: a.beds ?? '',
    ots: a.ots ?? '',
    remarks: a.remarks ?? '',
    duplicate_reason: '',
});

const input = 'w-full rounded-lg border border-line bg-card px-3 py-2 disabled:bg-bg disabled:text-muted';

function submit() {
    const data = (d) => ({ ...d, tag: d.tag || null, cluster_id: d.cluster_id || null, beds: d.beds === '' ? null : d.beds, ots: d.ots === '' ? null : d.ots });
    if (props.account) {
        form.transform(data).put(`/accounts/${props.account.id}`);
    } else {
        form.transform(data).post('/accounts');
    }
}
</script>

<template>
    <Head :title="account ? `Edit ${account.name}` : 'New account'" />
    <Link :href="account ? `/accounts/${account.id}` : '/accounts'" class="text-sm text-muted underline">‹ {{ account ? account.name : 'Accounts' }}</Link>
    <h1 class="mt-2 text-2xl font-semibold">{{ account ? 'Edit account' : 'New account' }}</h1>
    <p v-if="!account" class="mt-1 text-muted">Existing accounts are checked by name and city, GSTIN and phone before a new one is saved.</p>

    <form class="mt-6 max-w-3xl space-y-6" novalidate @submit.prevent="submit">
        <section v-if="duplicates.length" class="rounded-xl border border-bad bg-card p-4" role="alert">
            <h2 class="font-semibold">This may already be an account</h2>
            <ul class="mt-2 space-y-2 text-sm">
                <li v-for="d in duplicates" :key="d.id">
                    <span class="font-medium">{{ d.name }}</span> · {{ d.city }} · <template v-if="d.sap">{{ d.sap }}</template><template v-else>owner {{ d.owner ?? 'none' }}</template>
                    <span class="text-muted">— {{ d.reasons.join(', ') }}</span>
                </li>
            </ul>
            <p class="mt-3 text-sm">If it is one of these accounts, don't create it: ask its owner or your Regional Manager. If it is only in SAP, create it and ask Sales Support to link it to that SAP customer. If it really is different, say why and save again.</p>
            <Field id="duplicate_reason" label="Why this is a different account" class="mt-3" required>
                <input id="duplicate_reason" v-model="form.duplicate_reason" :class="input" maxlength="250" />
            </Field>
        </section>

        <section class="grid gap-4 rounded-xl border border-line bg-card p-4 sm:grid-cols-2">
            <Field id="name" label="Name" :error="form.errors.name" required class="sm:col-span-2">
                <input id="name" v-model="form.name" :class="input" maxlength="150" autocomplete="organization" />
            </Field>
            <Field id="classification" label="Classification" :error="form.errors.classification" required>
                <select id="classification" v-model="form.classification" :class="input">
                    <option value="" disabled>Choose</option>
                    <option v-for="o in options.classifications" :key="o.code" :value="o.code">{{ o.label }}</option>
                </select>
            </Field>
            <Field id="tag" label="Tag" :error="form.errors.tag">
                <select id="tag" v-model="form.tag" :class="input">
                    <option value="">None</option>
                    <option v-for="o in options.tags" :key="o.code" :value="o.code">{{ o.label }}</option>
                </select>
            </Field>
        </section>

        <section class="grid gap-4 rounded-xl border border-line bg-card p-4 sm:grid-cols-2">
            <Field id="address" label="Address" :error="form.errors.address" required class="sm:col-span-2">
                <input id="address" v-model="form.address" :class="input" maxlength="250" autocomplete="street-address" />
            </Field>
            <Field id="area" label="Area" :error="form.errors.area">
                <input id="area" v-model="form.area" :class="input" maxlength="80" />
            </Field>
            <Field id="city" label="City" :error="form.errors.city" required>
                <input id="city" v-model="form.city" :class="input" maxlength="80" autocomplete="address-level2" />
            </Field>
            <Field id="state" label="State" :error="form.errors.state" hint="Needed before the first quotation is issued: it decides the GST.">
                <select id="state" v-model="form.state" :class="input" autocomplete="address-level1">
                    <option value="">Choose</option>
                    <option v-for="st in options.states" :key="st.code" :value="st.code">{{ st.label }}</option>
                </select>
            </Field>
            <Field id="pin" label="PIN code" :error="form.errors.pin" hint="Sets the cluster when the PIN is in the territory list.">
                <input id="pin" v-model="form.pin" :class="input" inputmode="numeric" maxlength="7" autocomplete="postal-code" />
            </Field>
            <Field
                id="cluster_id"
                label="Region · Cluster"
                :error="form.errors.cluster_id"
                :hint="account && !canChangeCluster ? 'Only your Regional Manager can move an account to another cluster.' : (account ? null : 'Leave empty to take it from the PIN code.')"
                class="sm:col-span-2"
            >
                <select id="cluster_id" v-model="form.cluster_id" :class="input" :disabled="!!account && !canChangeCluster">
                    <option value="">{{ account ? 'Choose' : 'From the PIN code' }}</option>
                    <option v-for="c in options.clusters" :key="c.id" :value="c.id">{{ c.label }}</option>
                </select>
            </Field>
        </section>

        <section class="grid gap-4 rounded-xl border border-line bg-card p-4 sm:grid-cols-2">
            <Field id="phone" label="Phone" :error="form.errors.phone">
                <input id="phone" v-model="form.phone" :class="input" type="tel" maxlength="20" autocomplete="tel" />
            </Field>
            <Field id="email" label="Email" :error="form.errors.email">
                <input id="email" v-model="form.email" :class="input" type="email" maxlength="120" autocomplete="email" />
            </Field>
            <Field id="website" label="Website" :error="form.errors.website">
                <input id="website" v-model="form.website" :class="input" maxlength="150" autocomplete="url" />
            </Field>
            <Field id="gstin" label="GSTIN" :error="form.errors.gstin">
                <input id="gstin" v-model="form.gstin" :class="input" maxlength="15" class="uppercase" />
            </Field>
            <Field id="beds" label="Beds" :error="form.errors.beds">
                <input id="beds" v-model="form.beds" :class="input" type="number" min="0" inputmode="numeric" />
            </Field>
            <Field id="ots" label="Operation theatres" :error="form.errors.ots">
                <input id="ots" v-model="form.ots" :class="input" type="number" min="0" inputmode="numeric" />
            </Field>
            <Field id="remarks" label="Remarks" :error="form.errors.remarks" class="sm:col-span-2">
                <textarea id="remarks" v-model="form.remarks" :class="input" rows="3" maxlength="2000" />
            </Field>
        </section>

        <div class="flex gap-3">
            <button type="submit" class="rounded-lg bg-brand px-5 py-2.5 font-semibold text-brand-ink disabled:opacity-60" :disabled="form.processing">
                {{ account ? 'Save' : duplicates.length ? 'Create anyway' : 'Create account' }}
            </button>
            <Link :href="account ? `/accounts/${account.id}` : '/accounts'" class="rounded-lg px-4 py-2.5 text-muted underline">Cancel</Link>
        </div>
    </form>
</template>

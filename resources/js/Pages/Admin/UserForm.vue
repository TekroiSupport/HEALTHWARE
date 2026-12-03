<script setup>
/**
 * A user's details and territory, for a new user or an existing one (docs/SPEC.md section 23.8).
 * Regions for an RM; clusters for a Sales Exec or Clinical Apps; none for national roles.
 */
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import Field from '../../Components/Field.vue';

const props = defineProps({ user: { type: Object, default: null }, options: { type: Object, required: true } });
const emit = defineEmits(['done']);
const u = props.user;
const form = useForm({
    name: u?.name ?? '', email: u?.email ?? '', mobile: u?.mobile ?? '', role: u?.role ?? 'EXEC', manager_id: u?.managerId ?? '',
    sap_slp_code: u?.slp ?? '', dealer_card_code: u?.dealer ?? '', regions: u?.regions ?? [], clusters: u?.clusters ?? [], active: u?.active ?? true,
});
const covers = computed(() => (form.role === 'RM' ? 'regions' : ['EXEC', 'CAE'].includes(form.role) ? 'clusters' : null));
const id = (k) => `${u?.id ?? 'new'}-${k}`;
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
const chip = (on) => (on ? 'border-brand bg-brand text-brand-ink' : 'border-line bg-card');
function toggle(key, v) {
    form[key] = form[key].includes(v) ? form[key].filter((x) => x !== v) : [...form[key], v];
}
function save() {
    const data = (d) => ({ ...d, manager_id: d.manager_id || null, sap_slp_code: d.sap_slp_code || null, dealer_card_code: d.dealer_card_code || null,
        regions: covers.value === 'regions' ? d.regions : [], clusters: covers.value === 'clusters' ? d.clusters : [] });
    const opts = { preserveScroll: true, onSuccess: () => emit('done') };
    u ? form.transform(data).put(`/admin/users/${u.id}`, opts) : form.transform(data).post('/admin/users', opts);
}
</script>

<template>
    <form class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3" novalidate @submit.prevent="save">
        <Field :id="id('name')" label="Name" :error="form.errors.name" required><input :id="id('name')" v-model="form.name" :class="input" maxlength="100" /></Field>
        <Field :id="id('email')" label="Work email" :error="form.errors.email" required><input :id="id('email')" v-model="form.email" type="email" :class="input" /></Field>
        <Field :id="id('mobile')" label="Mobile (sign-in codes)" :error="form.errors.mobile" required><input :id="id('mobile')" v-model="form.mobile" :class="input" inputmode="tel" /></Field>
        <Field :id="id('role')" label="Role" :error="form.errors.role" required>
            <select :id="id('role')" v-model="form.role" :class="input" :disabled="u?.self"><option v-for="r in options.roles" :key="r.value" :value="r.value">{{ r.label }}</option></select>
        </Field>
        <Field :id="id('manager')" label="Reports to" :error="form.errors.manager_id">
            <select :id="id('manager')" v-model="form.manager_id" :class="input"><option value="">Nobody</option><option v-for="m in options.managers.filter((m) => m.id !== u?.id)" :key="m.id" :value="m.id">{{ m.label }}</option></select>
        </Field>
        <Field v-if="form.role === 'DEALER'" :id="id('dealer')" label="Dealer's SAP code" :error="form.errors.dealer_card_code" required><input :id="id('dealer')" v-model="form.dealer_card_code" :class="input" maxlength="15" /></Field>
        <Field v-else :id="id('slp')" label="SAP sales employee code" :error="form.errors.sap_slp_code" hint="Needed for their sales and targets from SAP."><input :id="id('slp')" v-model="form.sap_slp_code" type="number" min="1" :class="input" /></Field>
        <fieldset v-if="covers" class="sm:col-span-2 lg:col-span-3">
            <legend class="text-sm font-medium">Covers {{ covers }} <span class="text-bad" aria-hidden="true">*</span></legend>
            <div class="mt-1 flex flex-wrap gap-1.5">
                <template v-if="covers === 'regions'">
                    <button v-for="r in options.regions" :key="r.id" type="button" class="rounded-full border px-2.5 py-0.5 text-xs" :class="chip(form.regions.includes(r.id))" :aria-pressed="form.regions.includes(r.id)" @click="toggle('regions', r.id)">{{ r.name }}</button>
                </template>
                <template v-else>
                    <button v-for="c in options.clusters" :key="c.id" type="button" class="rounded-full border px-2.5 py-0.5 text-xs" :class="chip(form.clusters.includes(c.id))" :aria-pressed="form.clusters.includes(c.id)" @click="toggle('clusters', c.id)">{{ c.name }} <span class="opacity-70">· {{ c.region }}</span></button>
                </template>
            </div>
            <p v-if="form.errors.regions || form.errors.clusters" class="mt-1 text-sm text-bad">{{ form.errors.regions ?? form.errors.clusters }}</p>
        </fieldset>
        <label v-if="u" class="flex items-center gap-2 text-sm"><input v-model="form.active" type="checkbox" :disabled="u.self" /> Active (can sign in)</label>
        <p v-if="form.errors.active" class="text-sm text-bad sm:col-span-2">{{ form.errors.active }}</p>
        <div class="flex gap-2 sm:col-span-2 lg:col-span-3">
            <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" :disabled="form.processing">{{ u ? 'Save' : 'Create user' }}</button>
            <button type="button" class="rounded-lg border border-line px-4 py-2" @click="emit('done')">Cancel</button>
        </div>
    </form>
</template>

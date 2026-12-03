<script setup>
/**
 * The tender's own fields, for capturing and for editing (docs/SPEC.md section 23.4).
 * The form object is the caller's useForm().
 */
import AccountPicker from './AccountPicker.vue';
import Field from './Field.vue';

const props = defineProps({ form: { type: Object, required: true }, options: { type: Object, required: true }, buyer: { type: Object, default: null } });
const emit = defineEmits(['update:buyer']);
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
const DATES = { published_on: 'Published', pre_bid_on: 'Pre-bid meeting', query_close_on: 'Queries close', bid_due_on: 'Bid due', technical_opening_on: 'Technical opening', financial_opening_on: 'Financial opening' };
</script>

<template>
    <div class="grid gap-3 sm:grid-cols-2">
        <Field id="t-portal" label="Portal" :error="form.errors.portal" required>
            <select id="t-portal" v-model="form.portal" :class="input"><option value="" disabled>Choose</option><option v-for="o in options.portals" :key="o.code" :value="o.code">{{ o.label }}</option></select>
        </Field>
        <Field id="t-ref" label="Portal reference" :error="form.errors.reference" required hint="e.g. GEM/2026/B/5412345">
            <input id="t-ref" v-model="form.reference" :class="input" maxlength="100" />
        </Field>
        <Field id="t-title" label="Title" :error="form.errors.title" required class="sm:col-span-2">
            <input id="t-title" v-model="form.title" :class="input" maxlength="200" />
        </Field>
        <Field id="t-buyer" label="Buyer (hospital)" :error="form.errors.account_id" required class="sm:col-span-2">
            <AccountPicker id="t-buyer" :model-value="buyer" @update:model-value="(a) => { emit('update:buyer', a); form.account_id = a?.id ?? null; }" />
        </Field>
        <Field id="t-item" label="Item" :error="form.errors.item" required>
            <input id="t-item" v-model="form.item" :class="input" maxlength="200" />
        </Field>
        <Field id="t-qty" label="Quantity" :error="form.errors.quantity" required>
            <input id="t-qty" v-model="form.quantity" type="number" min="1" :class="input" />
        </Field>
        <Field id="t-value" label="Estimated value (₹)" :error="form.errors.estimated_value" required>
            <input id="t-value" v-model="form.estimated_value" type="number" min="1" :class="input" />
        </Field>
        <Field id="t-principal" label="Principal" :error="form.errors.principal_id">
            <select id="t-principal" v-model="form.principal_id" :class="input"><option value="">—</option><option v-for="p in options.principals" :key="p.id" :value="p.id">{{ p.name }}</option></select>
        </Field>
        <Field id="t-product" label="Product offered" :error="form.errors.product">
            <select id="t-product" v-model="form.product" :class="input"><option value="">—</option><option v-for="p in options.products" :key="p.code" :value="p.code">{{ p.label }}</option></select>
        </Field>
        <Field id="t-owner" label="Owner" :error="form.errors.owner_id">
            <select id="t-owner" v-model="form.owner_id" :class="input"><option value="">Me</option><option v-for="u in options.owners" :key="u.id" :value="u.id">{{ u.name }}</option></select>
        </Field>
        <fieldset class="grid gap-3 sm:col-span-2 sm:grid-cols-3">
            <legend class="mb-1 text-sm font-medium">Key dates</legend>
            <Field v-for="(label, f) in DATES" :id="`t-${f}`" :key="f" :label="label" :error="form.errors[f]">
                <input :id="`t-${f}`" v-model="form[f]" type="date" :class="input" />
            </Field>
        </fieldset>
    </div>
</template>

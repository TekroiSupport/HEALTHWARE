<script setup>
/**
 * The customer creation request (docs/SPEC.md section 8.2): GSTIN, PAN, payment terms,
 * addresses and documents. Binds to form.customer; errors come as "customer.<field>".
 */
import Field from './Field.vue';

const props = defineProps({
    form: { type: Object, required: true },
    options: { type: Object, required: true },
});
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
const err = (f) => props.form.errors[`customer.${f}`] || null;
</script>

<template>
    <div class="space-y-4">
        <div class="grid gap-4 sm:grid-cols-2">
            <Field id="gstin" label="GSTIN" :error="err('gstin')" hint="Leave empty if the customer is not registered for GST">
                <input id="gstin" v-model="form.customer.gstin" maxlength="15" autocapitalize="characters" :class="[input, 'uppercase']" />
            </Field>
            <Field id="pan" label="PAN" :error="err('pan')" required>
                <input id="pan" v-model="form.customer.pan" maxlength="10" autocapitalize="characters" :class="[input, 'uppercase']" />
            </Field>
        </div>
        <Field id="pay_terms_code" label="Payment terms" :error="err('pay_terms_code')" required>
            <select id="pay_terms_code" v-model="form.customer.pay_terms_code" :class="input">
                <option :value="null" disabled>Choose…</option>
                <option v-for="t in options.terms" :key="t.code" :value="t.code">{{ t.name }}</option>
            </select>
        </Field>
        <p v-if="!options.terms.length" class="text-sm text-bad">The payment terms could not be read from SAP just now. Try again in a few minutes.</p>

        <fieldset class="space-y-3">
            <legend class="font-medium">Billing address</legend>
            <Field id="bill_street" label="Address" :error="err('bill_street')" required>
                <input id="bill_street" v-model="form.customer.bill_street" maxlength="100" :class="input" />
            </Field>
            <div class="grid gap-3 sm:grid-cols-3">
                <Field id="bill_city" label="City" :error="err('bill_city')" required><input id="bill_city" v-model="form.customer.bill_city" :class="input" /></Field>
                <Field id="bill_pin" label="PIN" :error="err('bill_pin')" required><input id="bill_pin" v-model="form.customer.bill_pin" inputmode="numeric" maxlength="6" :class="input" /></Field>
                <Field id="bill_state" label="State" :error="err('bill_state')" required>
                    <select id="bill_state" v-model="form.customer.bill_state" :class="input">
                        <option value="" disabled>Choose…</option>
                        <option v-for="s in options.states" :key="s.code" :value="s.code">{{ s.label }}</option>
                    </select>
                </Field>
            </div>
        </fieldset>

        <label class="flex items-center gap-2 text-sm"><input v-model="form.customer.ship_same" type="checkbox" /> Ship to the billing address</label>
        <fieldset v-if="!form.customer.ship_same" class="space-y-3">
            <legend class="font-medium">Shipping address</legend>
            <Field id="ship_street" label="Address" :error="err('ship_street')" required>
                <input id="ship_street" v-model="form.customer.ship_street" maxlength="100" :class="input" />
            </Field>
            <div class="grid gap-3 sm:grid-cols-3">
                <Field id="ship_city" label="City" :error="err('ship_city')" required><input id="ship_city" v-model="form.customer.ship_city" :class="input" /></Field>
                <Field id="ship_pin" label="PIN" :error="err('ship_pin')" required><input id="ship_pin" v-model="form.customer.ship_pin" inputmode="numeric" maxlength="6" :class="input" /></Field>
                <Field id="ship_state" label="State" :error="err('ship_state')" required>
                    <select id="ship_state" v-model="form.customer.ship_state" :class="input">
                        <option value="" disabled>Choose…</option>
                        <option v-for="s in options.states" :key="s.code" :value="s.code">{{ s.label }}</option>
                    </select>
                </Field>
            </div>
        </fieldset>

        <div class="grid gap-4 sm:grid-cols-2">
            <Field id="gst_file" label="GST registration certificate" :error="err('gst_file')" :required="!!form.customer.gstin" hint="PDF or photo, up to 10 MB">
                <input id="gst_file" type="file" accept=".pdf,.jpg,.jpeg,.png" class="w-full text-sm" @change="form.customer.gst_file = $event.target.files[0] ?? null" />
            </Field>
            <Field id="pan_file" label="PAN card" :error="err('pan_file')" required hint="PDF or photo, up to 10 MB">
                <input id="pan_file" type="file" accept=".pdf,.jpg,.jpeg,.png" class="w-full text-sm" @change="form.customer.pan_file = $event.target.files[0] ?? null" />
            </Field>
        </div>
    </div>
</template>

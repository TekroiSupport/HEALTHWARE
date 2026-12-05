<script setup>
/**
 * A new lead on the phone, with or without signal (docs/SPEC.md section 7.1; prototype "New lead").
 * It waits in Sync; the duplicate check runs when it reaches the server.
 */
import { computed, reactive, ref } from 'vue';

const props = defineProps({ options: { type: Object, required: true }, accounts: { type: Array, default: () => [] } });
const emit = defineEmits(['save', 'cancel']);
const f = reactive({ contact_name: '', mobile: '', email: '', who: 'clinician', specialty: '', contact_role: '', account: null, hospital_name: '', city: '', pin: '', product_interest: '', source: '', requirement: '' });
const search = ref('');
const tried = ref(false);
const matches = computed(() => {
    const q = search.value.trim().toLowerCase();
    return q.length < 2 ? [] : props.accounts.filter((a) => a.name.toLowerCase().includes(q)).slice(0, 6);
});
const mobileOk = computed(() => !f.mobile.trim() || /^(\+?91[\s-]?)?0?[6-9]\d{4}[\s-]?\d{5}$/.test(f.mobile.trim()));
const problems = computed(() => {
    const p = {};
    if (!f.contact_name.trim()) p.contact_name = 'Write the name.';
    if (!f.mobile.trim() && !f.email.trim()) p.mobile = 'Give a mobile number or an email.';
    else if (!mobileOk.value) p.mobile = 'Ten digits starting 6 to 9.';
    if (f.who === 'clinician' ? !f.specialty : !f.contact_role) p.who = 'Choose one.';
    if (!f.account && !f.hospital_name.trim()) p.hospital = 'Choose the hospital or type its name.';
    if (!f.account && !f.city.trim()) p.city = 'Write the city.';
    if (!f.product_interest) p.product_interest = 'Choose one.';
    if (!f.source) p.source = 'Choose one.';
    return p;
});
const chip = (on) => (on ? 'border-brand bg-brand text-brand-ink' : 'border-line bg-card');
function save() {
    tried.value = true;
    if (Object.keys(problems.value).length) return;
    emit('save', {
        contact_name: f.contact_name.trim(), mobile: f.mobile.trim() || null, email: f.email.trim() || null,
        specialty: f.who === 'clinician' ? f.specialty : null, contact_role: f.who === 'clinician' ? null : f.contact_role,
        account_id: f.account?.id ?? null, hospital_name: f.account ? null : f.hospital_name.trim(), city: f.account ? null : f.city.trim(), pin: f.pin.trim() || null,
        product_interest: f.product_interest, source: f.source, requirement: f.requirement.trim() || null,
    });
}
const err = (k) => (tried.value ? problems.value[k] : null);
</script>

<template>
    <form class="grid gap-3 text-sm" novalidate @submit.prevent="save">
        <label class="grid gap-1">Name <input v-model="f.contact_name" maxlength="120" class="rounded-lg border border-line bg-card px-3 py-2" autocomplete="off" /><span v-if="err('contact_name')" class="text-bad">{{ err('contact_name') }}</span></label>
        <div class="grid grid-cols-2 gap-2">
            <label class="grid gap-1">Mobile <input v-model="f.mobile" type="tel" inputmode="tel" class="rounded-lg border border-line bg-card px-3 py-2" /></label>
            <label class="grid gap-1">Email <input v-model="f.email" type="email" class="rounded-lg border border-line bg-card px-3 py-2" /></label>
        </div>
        <span v-if="err('mobile')" class="-mt-2 text-bad">{{ err('mobile') }}</span>
        <fieldset>
            <legend class="font-medium">Who</legend>
            <div class="mt-1 flex gap-2">
                <button type="button" class="rounded-full border px-3 py-1" :class="chip(f.who === 'clinician')" @click="f.who = 'clinician'">Clinician</button>
                <button type="button" class="rounded-full border px-3 py-1" :class="chip(f.who === 'other')" @click="f.who = 'other'">Other role</button>
            </div>
            <select v-if="f.who === 'clinician'" v-model="f.specialty" class="mt-2 w-full rounded-lg border border-line bg-card px-3 py-2" aria-label="Specialty"><option value="">Specialty…</option><option v-for="o in options.specialties" :key="o.code" :value="o.code">{{ o.label }}</option></select>
            <select v-else v-model="f.contact_role" class="mt-2 w-full rounded-lg border border-line bg-card px-3 py-2" aria-label="Role"><option value="">Role…</option><option v-for="o in options.roles" :key="o.code" :value="o.code">{{ o.label }}</option></select>
            <span v-if="err('who')" class="text-bad">{{ err('who') }}</span>
        </fieldset>
        <div>
            <span class="font-medium">Hospital</span>
            <div v-if="f.account" class="mt-1 flex items-center justify-between gap-2 rounded-lg border border-brand bg-card px-3 py-2">
                <span>{{ f.account.name }} <span class="text-muted">· {{ f.account.city }}</span></span>
                <button type="button" class="text-muted underline" @click="f.account = null">Change</button>
            </div>
            <template v-else>
                <input v-model="search" type="search" class="mt-1 w-full rounded-lg border border-line bg-card px-3 py-2" placeholder="One of your accounts, or a new hospital below" autocomplete="off" aria-label="Search your accounts" />
                <ul v-if="matches.length" class="mt-1 divide-y divide-line rounded-lg border border-line bg-card">
                    <li v-for="m in matches" :key="m.id"><button type="button" class="w-full px-3 py-2 text-left" @click="f.account = m; search = ''">{{ m.name }} <span class="text-muted">· {{ m.city }}</span></button></li>
                </ul>
                <div class="mt-2 grid grid-cols-2 gap-2">
                    <input v-model="f.hospital_name" maxlength="150" class="col-span-2 rounded-lg border border-line bg-card px-3 py-2" placeholder="New hospital's name" aria-label="New hospital's name" />
                    <input v-model="f.city" maxlength="80" class="rounded-lg border border-line bg-card px-3 py-2" placeholder="City" aria-label="City" />
                    <input v-model="f.pin" inputmode="numeric" maxlength="6" class="rounded-lg border border-line bg-card px-3 py-2" placeholder="PIN" aria-label="PIN" />
                </div>
                <span v-if="err('hospital')" class="text-bad">{{ err('hospital') }}</span> <span v-if="err('city')" class="text-bad">{{ err('city') }}</span>
            </template>
        </div>
        <label class="grid gap-1">Interested in
            <select v-model="f.product_interest" class="rounded-lg border border-line bg-card px-3 py-2"><option value="">Choose…</option><option v-for="o in options.products" :key="o.code" :value="o.code">{{ o.label }}</option></select>
            <span v-if="err('product_interest')" class="text-bad">{{ err('product_interest') }}</span>
        </label>
        <label class="grid gap-1">Source
            <select v-model="f.source" class="rounded-lg border border-line bg-card px-3 py-2"><option value="">Choose…</option><option v-for="o in options.sources" :key="o.code" :value="o.code">{{ o.label }}</option></select>
            <span v-if="err('source')" class="text-bad">{{ err('source') }}</span>
        </label>
        <label class="grid gap-1">Requirement (optional) <textarea v-model="f.requirement" rows="2" maxlength="2000" class="rounded-lg border border-line bg-card px-3 py-2" /></label>
        <p class="text-xs text-muted">It is checked for duplicates when it syncs; if it looks like a record already there, Sync asks you.</p>
        <div class="flex gap-2">
            <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink">Save lead</button>
            <button type="button" class="rounded-lg border border-line px-4 py-2" @click="emit('cancel')">Cancel</button>
        </div>
    </form>
</template>

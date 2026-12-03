<script setup>
/**
 * A hospital's market profile in the Universe (docs/SPEC.md section 23.2): what the fit rules look
 * at, kept up to date in the field, and its fit for each principal with the reasons.
 */
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Field from '../../Components/Field.vue';

const props = defineProps({
    account: { type: Object, required: true },
    fits: { type: Array, required: true },
    options: { type: Object, required: true },
    canProfile: { type: Boolean, required: true },
});

const page = usePage();
const status = computed(() => page.props.flash?.status);
const a = computed(() => props.account);
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
const bandTone = { Prospect: 'bg-brand text-brand-ink', 'Watch list': 'bg-warn-soft text-warn', 'Low fit': 'bg-chip text-muted' };

const proc = useForm({ procedure: '', per_month: '' });
function saveProcedure() {
    proc.post(`/universe/${a.value.id}/procedures`, { preserveScroll: true, onSuccess: () => proc.reset() });
}
function editProcedure(p) {
    proc.procedure = p.code;
    proc.per_month = p.perMonth;
}

const adding = ref(false);
const whose = ref('competitor');
const inst = useForm({ category: '', principal_id: '', competitor: '', model: '', year: '' });
function addInstall() {
    inst.transform((d) => ({ ...d, principal_id: whose.value === 'ours' ? d.principal_id || null : null, competitor: whose.value === 'competitor' ? d.competitor || null : null, year: d.year || null, model: d.model || null }))
        .post(`/universe/${a.value.id}/installs`, { preserveScroll: true, onSuccess: () => { inst.reset(); adding.value = false; } });
}
function removeInstall(i) {
    if (confirm(`Remove ${i.brand} ${i.category}?`)) router.delete(`/universe/${a.value.id}/installs/${i.id}`, { preserveScroll: true });
}
function verify() {
    router.post(`/universe/${a.value.id}/verify`, {}, { preserveScroll: true });
}
</script>

<template>
    <Head :title="a.name" />
    <Link href="/universe" class="text-sm text-muted underline">‹ Universe</Link>
    <h1 class="mt-2 text-2xl font-semibold">{{ a.name }}</h1>
    <p class="mt-1 text-muted">{{ a.classification }} · {{ a.address }}<template v-if="a.region"> · {{ a.region }}</template></p>
    <p class="mt-1 text-sm">
        <span :class="a.verified ? 'text-muted' : 'text-warn'">{{ a.source }}</span>
        <template v-if="a.verifiedAt"> · verified by {{ a.verifiedBy }} on {{ a.verifiedAt }}</template>
        <span v-if="a.customer" class="ml-2 rounded-full border border-brand px-2 py-0.5 text-xs text-brand">Customer · {{ a.customer }}</span>
    </p>
    <div class="mt-3 flex flex-wrap gap-2 text-sm">
        <Link :href="`/accounts/${a.id}`" class="rounded-lg border border-line bg-card px-3 py-1.5">Open the account</Link>
        <Link v-if="canProfile" :href="`/leads/new?account_id=${a.id}`" class="rounded-lg border border-brand px-3 py-1.5 font-medium text-brand">+ Lead</Link>
        <button v-if="canProfile" type="button" class="rounded-lg border border-line bg-card px-3 py-1.5" @click="verify">{{ a.verifiedAt ? 'Verify again' : 'Mark verified (field profiling)' }}</button>
    </div>
    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <section class="mt-6 rounded-xl border border-line bg-card">
        <h2 class="border-b border-line px-4 py-3 font-semibold">Fit by principal</h2>
        <ul class="divide-y divide-line text-sm">
            <li v-for="f in fits" :key="f.principal" class="px-4 py-3">
                <p class="flex flex-wrap items-center gap-2">
                    <span class="font-medium">{{ f.principal }}</span>
                    <template v-if="f.score !== null"><b>{{ f.score }}</b><span class="rounded-full px-2 py-0.5 text-xs" :class="bandTone[f.band]">{{ f.band }}</span></template>
                    <span v-else class="text-muted">{{ f.hasRule ? 'not scored yet' : 'no fit rule yet' }}</span>
                </p>
                <p v-if="f.reasons.length" class="mt-1 flex flex-wrap gap-1">
                    <span v-for="r in f.reasons" :key="r.label" class="rounded-full px-2 py-0.5 text-xs" :class="r.earned ? 'bg-chip' : 'border border-line text-muted line-through'">{{ r.label }} · {{ r.weight }}</span>
                </p>
            </li>
        </ul>
    </section>

    <div class="mt-4 grid gap-4 md:grid-cols-2">
        <section class="rounded-xl border border-line bg-card p-4 text-sm">
            <h2 class="font-semibold">Departments</h2>
            <p class="mt-1 text-muted">{{ a.meta }}</p>
            <p v-if="!a.departments.length" class="mt-2 text-muted">None recorded. Add them on the account.</p>
            <p v-for="d in a.departments" :key="d.specialty" class="mt-1">{{ d.specialty }}<span class="text-muted"><template v-if="d.beds"> · {{ d.beds }} beds</template><template v-if="d.ots"> · {{ d.ots }} OTs</template><template v-if="d.cases"> · {{ d.cases }}</template></span></p>
        </section>

        <section class="rounded-xl border border-line bg-card p-4 text-sm">
            <h2 class="font-semibold">Procedures per month</h2>
            <p v-if="!a.procedures.length" class="mt-2 text-muted">None recorded.</p>
            <p v-for="p in a.procedures" :key="p.code" class="mt-1 flex justify-between gap-2">
                <span>{{ p.label }}</span>
                <span>{{ p.perMonth }} / mo <button v-if="canProfile" type="button" class="ml-2 text-xs text-brand underline" @click="editProcedure(p)">Change</button></span>
            </p>
            <form v-if="canProfile" class="mt-3 grid grid-cols-[minmax(0,1fr)_6rem_auto] items-end gap-2" novalidate @submit.prevent="saveProcedure">
                <Field id="proc" label="Procedure" :error="proc.errors.procedure">
                    <select id="proc" v-model="proc.procedure" :class="input">
                        <option value="" disabled>Choose</option>
                        <option v-for="o in options.procedures" :key="o.code" :value="o.code">{{ o.label }}</option>
                    </select>
                </Field>
                <Field id="per-month" label="A month" :error="proc.errors.per_month">
                    <input id="per-month" v-model="proc.per_month" type="number" min="0" :class="input" />
                </Field>
                <button type="submit" class="rounded-lg bg-brand px-3 py-2 font-semibold text-brand-ink" :disabled="proc.processing">Save</button>
            </form>
            <p v-if="canProfile" class="mt-1 text-xs text-muted">0 removes a procedure.</p>
        </section>
    </div>

    <section class="mt-4 rounded-xl border border-line bg-card p-4 text-sm">
        <div class="flex items-center justify-between gap-2">
            <h2 class="font-semibold">Installed equipment</h2>
            <button v-if="canProfile && !adding" type="button" class="text-brand underline" @click="adding = true">Add</button>
        </div>
        <p v-if="!a.installs.length" class="mt-2 text-muted">None recorded.</p>
        <p v-for="i in a.installs" :key="i.id" class="mt-1 flex flex-wrap justify-between gap-2">
            <span>{{ i.category }} · <span :class="i.ours ? 'text-brand' : ''">{{ i.brand }}</span><template v-if="i.model"> · {{ i.model }}</template><template v-if="i.year"> ({{ i.year }})</template></span>
            <button v-if="canProfile" type="button" class="text-xs text-muted underline" @click="removeInstall(i)">Remove</button>
        </p>
        <form v-if="adding" class="mt-3 grid gap-3 sm:grid-cols-2" novalidate @submit.prevent="addInstall">
            <Field id="cat" label="Equipment" :error="inst.errors.category" required>
                <select id="cat" v-model="inst.category" :class="input">
                    <option value="" disabled>Choose</option>
                    <option v-for="o in options.equipment" :key="o.code" :value="o.code">{{ o.label }}</option>
                </select>
            </Field>
            <fieldset>
                <legend class="text-sm font-medium">Whose</legend>
                <div class="mt-2 flex gap-4">
                    <label class="flex items-center gap-2"><input v-model="whose" type="radio" value="competitor" /> A competitor's</label>
                    <label class="flex items-center gap-2"><input v-model="whose" type="radio" value="ours" /> One of ours</label>
                </div>
            </fieldset>
            <Field v-if="whose === 'competitor'" id="comp" label="Competitor" :error="inst.errors.competitor" required>
                <select id="comp" v-model="inst.competitor" :class="input">
                    <option value="" disabled>Choose</option>
                    <option v-for="o in options.competitors" :key="o.code" :value="o.code">{{ o.label }}</option>
                </select>
            </Field>
            <Field v-else id="ours" label="Principal" :error="inst.errors.principal_id" required>
                <select id="ours" v-model="inst.principal_id" :class="input">
                    <option value="" disabled>Choose</option>
                    <option v-for="p in options.principals" :key="p.id" :value="p.id">{{ p.name }}</option>
                </select>
            </Field>
            <Field id="model" label="Model" :error="inst.errors.model">
                <input id="model" v-model="inst.model" :class="input" maxlength="80" />
            </Field>
            <Field id="year" label="Year installed" :error="inst.errors.year">
                <input id="year" v-model="inst.year" type="number" min="1980" :class="input" />
            </Field>
            <div class="flex gap-2 sm:col-span-2">
                <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink" :disabled="inst.processing">Add</button>
                <button type="button" class="rounded-lg border border-line px-4 py-2" @click="adding = false">Cancel</button>
            </div>
        </form>
    </section>
</template>

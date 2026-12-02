<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Field from '../../Components/Field.vue';

const props = defineProps({
    account: { type: Object, required: true },
    specialties: { type: Array, required: true },
    canEdit: { type: Boolean, required: true },
});

const page = usePage();
const status = computed(() => page.props.flash?.status);
const tabs = [
    ['overview', 'Overview'],
    ['doctors', 'Doctors'],
    ['installed', 'Installed'],
    ['opportunities', 'Opportunities'],
    ['activity', 'Activity'],
    ['financials', 'Financials'],
    ['service', 'Service'],
];
const comesWith = {
    doctors: 'the Doctors module',
    installed: 'the installed-base module (equipment cards from SAP)',
    opportunities: 'the Opportunities module',
    activity: 'the Activities module',
    financials: 'the SAP connection (orders, invoices, receivables and ageing, read-only)',
    service: 'the service integration',
};
const tab = ref('overview');

const editing = ref(null); // department id, 'new', or null
const input = 'w-full rounded-lg border border-line bg-card px-3 py-2';
const dept = useForm({ specialty: '', beds: '', ots: '', cases: '', equipment: '' });
const used = computed(() => new Set(props.account.departments.map((d) => d.specialty)));

function startNew() {
    dept.reset();
    dept.clearErrors();
    editing.value = 'new';
}

function startEdit(d) {
    dept.clearErrors();
    Object.assign(dept, { specialty: d.specialty, beds: d.beds ?? '', ots: d.ots ?? '', cases: d.cases ?? '', equipment: d.equipment ?? '' });
    editing.value = d.id;
}

function save() {
    const opts = { preserveScroll: true, onSuccess: () => (editing.value = null) };
    const data = (d) => ({ ...d, beds: d.beds === '' ? null : d.beds, ots: d.ots === '' ? null : d.ots });
    if (editing.value === 'new') {
        dept.transform(data).post(`/accounts/${props.account.id}/departments`, opts);
    } else {
        dept.transform(data).put(`/accounts/${props.account.id}/departments/${editing.value}`, opts);
    }
}

function remove(d) {
    if (confirm(`Remove ${d.specialtyLabel} from this account?`)) {
        router.delete(`/accounts/${props.account.id}/departments/${d.id}`, { preserveScroll: true });
    }
}

const facts = computed(() => [
    ['Beds', props.account.beds],
    ['OTs', props.account.ots],
    ['Departments', props.account.departments.length],
]);
</script>

<template>
    <Head :title="account.name" />
    <Link href="/accounts" class="text-sm text-muted underline">‹ Accounts</Link>

    <div class="mt-2 flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold">
                {{ account.name }}
                <span v-if="account.tag" class="ml-1 align-middle rounded-full bg-chip px-2 py-0.5 text-sm font-normal">{{ account.tag }}</span>
            </h1>
            <p class="mt-1 text-muted">
                {{ account.classification }} · {{ account.region }} · {{ account.cluster }} · Owner {{ account.owner ?? 'none' }} ·
                {{ account.sapCode ? `SAP ${account.sapCode}` : 'no SAP code yet' }}
            </p>
        </div>
        <Link v-if="canEdit" :href="`/accounts/${account.id}/edit`" class="rounded-lg border border-line bg-card px-4 py-2 font-medium">Edit</Link>
    </div>

    <p v-if="status" class="mt-4 rounded-lg bg-chip px-3 py-2 text-sm" role="status">{{ status }}</p>

    <nav class="mt-5 flex gap-1 overflow-x-auto border-b border-line" aria-label="Account sections">
        <button
            v-for="[key, label] in tabs"
            :key="key"
            type="button"
            class="-mb-px border-b-2 px-3 py-2 text-sm whitespace-nowrap"
            :class="tab === key ? 'border-brand font-semibold text-brand' : 'border-transparent text-muted'"
            :aria-current="tab === key ? 'page' : undefined"
            @click="tab = key"
        >
            {{ label }}
        </button>
    </nav>

    <div v-if="tab !== 'overview'" class="mt-6 rounded-xl border border-line bg-card p-6 text-muted">
        This section arrives with {{ comesWith[tab] }}.
    </div>

    <div v-else class="mt-6 grid gap-6 lg:grid-cols-3">
        <section class="space-y-6 lg:col-span-2">
            <div class="grid grid-cols-3 gap-3">
                <div v-for="[label, value] in facts" :key="label" class="rounded-xl border border-line bg-card p-4">
                    <p class="text-2xl font-semibold">{{ value ?? '—' }}</p>
                    <p class="text-sm text-muted">{{ label }}</p>
                </div>
            </div>

            <div class="rounded-xl border border-line bg-card">
                <div class="flex items-center justify-between border-b border-line px-4 py-3">
                    <h2 class="font-semibold">Departments</h2>
                    <button v-if="canEdit && editing === null" type="button" class="text-sm font-medium text-brand underline" @click="startNew">+ Add department</button>
                </div>

                <form v-if="editing !== null" class="grid gap-3 border-b border-line p-4 sm:grid-cols-2" novalidate @submit.prevent="save">
                    <Field id="specialty" label="Department" :error="dept.errors.specialty" required class="sm:col-span-2">
                        <select id="specialty" v-model="dept.specialty" :class="input">
                            <option value="" disabled>Choose</option>
                            <option
                                v-for="s in specialties"
                                :key="s.code"
                                :value="s.code"
                                :disabled="used.has(s.code) && (editing === 'new' || account.departments.find((d) => d.id === editing)?.specialty !== s.code)"
                            >
                                {{ s.label }}
                            </option>
                        </select>
                    </Field>
                    <Field id="dept-beds" label="Beds" :error="dept.errors.beds">
                        <input id="dept-beds" v-model="dept.beds" type="number" min="0" :class="input" />
                    </Field>
                    <Field id="dept-ots" label="OTs" :error="dept.errors.ots">
                        <input id="dept-ots" v-model="dept.ots" type="number" min="0" :class="input" />
                    </Field>
                    <Field id="cases" label="Cases" :error="dept.errors.cases" hint="For example: ~120 PCNL / URS per month" class="sm:col-span-2">
                        <input id="cases" v-model="dept.cases" maxlength="250" :class="input" />
                    </Field>
                    <Field id="equipment" label="Equipment" :error="dept.errors.equipment" class="sm:col-span-2">
                        <input id="equipment" v-model="dept.equipment" maxlength="250" :class="input" />
                    </Field>
                    <div class="flex gap-3 sm:col-span-2">
                        <button type="submit" class="rounded-lg bg-brand px-4 py-2 font-semibold text-brand-ink disabled:opacity-60" :disabled="dept.processing">Save</button>
                        <button type="button" class="px-3 py-2 text-muted underline" @click="editing = null">Cancel</button>
                    </div>
                </form>

                <p v-if="account.departments.length === 0 && editing === null" class="p-4 text-muted">No departments yet.</p>
                <ul v-else class="divide-y divide-line">
                    <li v-for="d in account.departments" :key="d.id" class="flex flex-wrap items-start justify-between gap-2 p-4">
                        <div>
                            <p class="font-medium">{{ d.specialtyLabel }}</p>
                            <p class="text-sm text-muted">
                                {{ d.beds ?? '—' }} beds · {{ d.ots ?? '—' }} OTs<template v-if="d.cases"> · {{ d.cases }}</template>
                            </p>
                            <p v-if="d.equipment" class="text-sm text-muted">{{ d.equipment }}</p>
                        </div>
                        <div v-if="canEdit && editing === null" class="flex gap-3 text-sm">
                            <button type="button" class="text-brand underline" @click="startEdit(d)">Edit</button>
                            <button type="button" class="text-muted underline" @click="remove(d)">Remove</button>
                        </div>
                    </li>
                </ul>
            </div>
        </section>

        <aside class="h-fit space-y-2 rounded-xl border border-line bg-card p-4 text-sm">
            <h2 class="mb-2 font-semibold">Details</h2>
            <p>{{ [account.address, account.area].filter(Boolean).join(', ') }}</p>
            <p>{{ [account.city, [account.state, account.pin].filter(Boolean).join(' ')].filter(Boolean).join(', ') }}</p>
            <p v-if="account.phone">Phone {{ account.phone }}</p>
            <p v-if="account.email">{{ account.email }}</p>
            <p v-if="account.website">{{ account.website }}</p>
            <p v-if="account.gstin">GSTIN {{ account.gstin }}</p>
            <p v-if="account.remarks" class="border-t border-line pt-2 text-muted">{{ account.remarks }}</p>
        </aside>
    </div>
</template>
